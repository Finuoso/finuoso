<?php

namespace App\BankSync;

use App\BankSync\Contracts\BankDataProvider;
use App\Enums\BankConnectionStatus;
use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The one writer of `users.bank_sync_provider`, the provider a user's new
 * connections are made through when it is not the instance's (the
 * offered-and-served rule in docs/bank-sync-rules.md). `finuoso:bank-provider`
 * and the card's Move button both come here, so a write is always checked and
 * always logged.
 *
 * Like the rest of bank sync it never reads CurrentUser: the user is handed in.
 */
class ProviderAssignment
{
    public function __construct(private ProviderRegistry $providers) {}

    /**
     * Put $user on $key, or back on the instance's provider with null.
     * Refuses a provider that is not served: an assignment to one falls back
     * to the instance's without a word, so writing it would only look done.
     *
     * @throws InvalidArgumentException
     */
    public function assign(User $user, ?string $key): void
    {
        if ($key !== null) {
            $this->ensureServed($key);
        }

        $from = $user->bank_sync_provider;
        $user->forceFill(['bank_sync_provider' => $key])->save();

        Log::info('Bank sync provider assigned', ['user_id' => $user->id, 'from' => $from, 'to' => $key]);
    }

    /**
     * The provider a user kept on another may move to: the instance's, while
     * it is served and is not already what they are offered. Null for
     * everyone else, so the card draws no Move button for them.
     *
     * One-way: moving writes the instance's key, and nothing a user can reach
     * writes the old one back (only `finuoso:bank-provider`).
     */
    public function moveTarget(User $user): ?BankDataProvider
    {
        if ($user->bank_sync_provider === null) {
            return null;
        }

        $key = (string) config('finuoso.bank_sync.provider');
        $target = $this->providers->served()[$key] ?? null;

        return $target !== null && $this->providers->offered($user)?->key() !== $key ? $target : null;
    }

    /**
     * Move $user to moveTarget(). The key is written rather than cleared, so
     * a later `--keep-live` (which writes only unassigned users) cannot pull
     * them back while their old connections drain.
     *
     * @return BankDataProvider|null what they moved to, or null when there was nothing to move to
     */
    public function move(User $user): ?BankDataProvider
    {
        $target = $this->moveTarget($user);
        if ($target !== null) {
            $this->assign($user, $target->key());
        }

        return $target;
    }

    /**
     * Keep on $key every user still using it: anyone holding a live (not
     * disconnected) connection there and no assignment yet. Run just before
     * the instance's provider is changed, so everyone else — old accounts
     * that never connected a bank included — gets the new one.
     *
     * Only unassigned users are written, so a second run never undoes an
     * assignment made since, such as someone who moved to the new provider and
     * still has a draining connection on the old one.
     *
     * @return int how many users were (or, with $dryRun, would be) kept
     *
     * @throws InvalidArgumentException
     */
    public function keepLive(string $key, bool $dryRun = false): int
    {
        $this->ensureServed($key);

        $users = User::query()
            ->whereNull('bank_sync_provider')
            ->whereIn('id', BankConnection::query()
                ->where('provider', $key)
                ->where('status', '!=', BankConnectionStatus::Disconnected)
                ->select('user_id'));

        if ($dryRun) {
            return $users->count();
        }

        $kept = $users->update(['bank_sync_provider' => $key]);
        Log::info('Bank sync provider kept for its live users', ['provider' => $key, 'users' => $kept]);

        return $kept;
    }

    private function ensureServed(string $key): void
    {
        if (! array_key_exists($key, $this->providers->served())) {
            throw new InvalidArgumentException($this->providers->has($key)
                ? "{$this->providers->get($key)->label()} is not served on this server: bank sync, its own switch or its credentials are off."
                : "No bank sync provider has the key [{$key}].");
        }
    }
}
