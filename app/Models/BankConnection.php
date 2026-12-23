<?php

namespace App\Models;

use App\BankSync\AttentionNotifier;
use App\BankSync\BankSyncer;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Models\Concerns\BelongsToUser;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One credential at one provider. `credentials` is whatever the adapter's
 * claim() returned, encrypted at rest with APP_KEY (rotate with
 * APP_PREVIOUS_KEYS, or every connection needs re-making) and never exported,
 * logged or serialized. See the secrets rule in docs/bank-sync-rules.md.
 */
class BankConnection extends Model
{
    use BelongsToUser;

    protected $fillable = ['provider', 'label', 'status', 'last_synced_at', 'last_error', 'last_error_at'];

    protected $hidden = ['credentials'];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'status' => BankConnectionStatus::class,
            'last_synced_at' => 'datetime',
            'fetched_from' => 'date',
            'last_error_at' => 'datetime',
            'failing_since' => 'datetime',
            'attention_mailed_at' => 'datetime',
        ];
    }

    /**
     * Every change to a connection's health passes the attention mail's rule
     * (App\BankSync\AttentionNotifier), here rather than in each writer — the
     * sync engine, the connector, the controller's failure path — so a writer
     * added later cannot leave an owner unwarned.
     */
    protected static function booted(): void
    {
        static::saved(function (self $connection): void {
            if ($connection->wasChanged(['status', 'last_error', 'last_error_at', 'last_synced_at']) || $connection->wasRecentlyCreated) {
                app(AttentionNotifier::class)->observe($connection);
            }
        });
    }

    /**
     * The oldest day this connection holds data for: what a feed's "Import
     * from" may reach without asking the provider again (see `fetched_from`).
     * Before its first sync, the day that sync will reach back to
     * (BankSyncer's first window), since that is what it is about to hold.
     */
    public function availableFrom(): CarbonImmutable
    {
        $today = UserClock::today()->toImmutable();
        if ($this->fetched_from !== null) {
            return CarbonImmutable::instance($this->fetched_from)->min($today);
        }

        return BankSyncer::historyFrom($this->provider()->capabilities(), CarbonImmutable::now());
    }

    /**
     * The connection cap counts live connections only. A disconnected row is
     * kept for its rows' identities and makes no request — the cost the cap
     * exists to bound (`limits.rows`) — and counting it spent a user's ten
     * connections for good on ordinary disconnects, with only Delete stored
     * data to win them back. Not a way past the cap, because reconnect()
     * refuses a disconnected row.
     */
    public static function quotaQuery(int $userId): Builder
    {
        return static::query()->withoutGlobalScopes()
            ->where('user_id', $userId)
            ->where('status', '!=', BankConnectionStatus::Disconnected);
    }

    public function remoteAccounts(): HasMany
    {
        return $this->hasMany(RemoteAccount::class);
    }

    public function provider(): BankDataProvider
    {
        return app(ProviderRegistry::class)->get($this->provider);
    }

    /**
     * Ask the provider to forget this credential, best-effort: a failure is
     * logged, never thrown, because every caller is deleting the connection
     * anyway and must not be stopped by a provider that is down.
     */
    /**
     * @param  array<string, mixed>|null  $secret  the credential to revoke, when the row's own has already been wiped
     */
    public function revokeAtProvider(?array $secret = null): bool
    {
        $secret ??= $this->credentials ?? [];
        if ($secret === []) {
            return false;
        }

        try {
            return $this->provider()->revoke($secret);
        } catch (Throwable $e) {
            Log::warning('Bank connection revoke failed', ['connection' => $this->id, 'provider' => $this->provider, 'error' => $e::class]);

            return false;
        }
    }
}
