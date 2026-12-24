<?php

namespace App\BankSync;

use App\BankSync\Contracts\BankDataProvider;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Every aggregator Finuoso can sync through. Adding one is a class implementing
 * BankDataProvider and a line in TYPES — the bar App\Explain\ExplainRegistry and
 * App\Dashboard\WidgetRegistry already meet.
 *
 * Two questions are asked of configuration, never of membership here (the
 * offered-and-served rule in docs/bank-sync-rules.md):
 *
 * - **served()** — every provider whose switch
 *   (`finuoso.bank_sync.providers.<key>.enabled`, under the master
 *   `finuoso.bank_sync.enabled`) is on and whose adapter isConfigured(). Its
 *   existing connections sync, reconnect and revoke.
 * - **offered($user)** — the *one* served provider that user's new
 *   connections are made through: the one the operator assigned them
 *   (`users.bank_sync_provider`) while it is served, otherwise the instance's,
 *   named by `finuoso.bank_sync.provider`. One per user, never a choice. A
 *   pivot changes a name and leaves the old provider served while its
 *   connections drain.
 *
 * A connection made through a provider later switched off must still resolve
 * its adapter — to revoke, to say what it is — so has()/get() stay complete and
 * only the two questions filter. Never remove a key from TYPES to hide a
 * provider. A provider that no longer exists at all is the one exception, and
 * its removal disconnects its connections in a migration first, since only a
 * disconnected row is never asked for its adapter — Teller's, 2026-12, is the
 * precedent (2026_12_07_000001_disconnect_teller_connections).
 */
class ProviderRegistry
{
    /** @var array<string, class-string<BankDataProvider>> */
    private const TYPES = [
        'simplefin' => Providers\SimpleFin\SimpleFinProvider::class,
        'plaid' => Providers\Plaid\PlaidProvider::class,
    ];

    /** @var array<string, BankDataProvider> */
    private array $resolved = [];

    private bool $warned = false;

    /**
     * @param  array<string, class-string<BankDataProvider>>|null  $types  defaults to TYPES; tests pass a fake
     */
    public function __construct(private Container $container, private ?array $types = null)
    {
        $this->types ??= self::TYPES;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->types);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->types);
    }

    public function get(string $key): BankDataProvider
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Unknown bank sync provider [{$key}].");
        }

        return $this->resolved[$key] ??= $this->container->make($this->types[$key]);
    }

    /** @return array<string, BankDataProvider> the providers whose existing connections may still sync */
    public function served(): array
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return [];
        }

        $served = [];
        foreach ($this->keys() as $key) {
            if (config("finuoso.bank_sync.providers.{$key}.enabled", false) && $this->get($key)->isConfigured()) {
                $served[$key] = $this->get($key);
            }
        }

        return $served;
    }

    /**
     * The one provider $user's new connections are made through, or null when
     * none is. Their own assignment wins while it is served; one that is not
     * (switched off, its credentials gone) falls back to the instance's, so
     * retiring a provider moves its users without touching their rows.
     */
    public function offered(User $user): ?BankDataProvider
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return null;
        }

        $served = $this->served();
        if ($user->bank_sync_provider !== null && isset($served[$user->bank_sync_provider])) {
            return $served[$user->bank_sync_provider];
        }

        $key = (string) config('finuoso.bank_sync.provider');
        $offered = $served[$key] ?? null;

        // Bank sync is on and still nothing can be connected: say why once,
        // where the operator looks, rather than leaving every user's Connect
        // button to fail without a reason.
        if ($offered === null && ! $this->warned) {
            $this->warned = true;
            Log::warning("Bank sync is enabled but [{$key}] is not offered: ".match (true) {
                ! $this->has($key) => 'no provider has that key (BANK_SYNC_PROVIDER).',
                ! config("finuoso.bank_sync.providers.{$key}.enabled", false) => 'its own switch is off.',
                default => 'its application credentials are missing.',
            });
        }

        return $offered;
    }
}
