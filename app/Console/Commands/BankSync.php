<?php

namespace App\Console\Commands;

use App\BankSync\BankSyncer;
use App\Contracts\AccountAccess;
use App\Enums\BankConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\BankConnection;
use Illuminate\Console\Command;

/**
 * What the scheduler runs: queue a sync for every connection that is due. A
 * connection is due once its provider's minimum interval has passed since its
 * last sync, so the schedule may fire more often than any one provider allows
 * without ever asking one too soon.
 *
 * `--now` runs inline instead of queueing, for the console and for dev, and
 * prints what each sync did.
 */
class BankSync extends Command
{
    protected $signature = 'finuoso:bank-sync
                            {--connection= : Sync only this connection id, due or not}
                            {--now : Run in this process instead of queueing}';

    protected $description = 'Sync bank connections that are due (bank sync must be enabled)';

    /**
     * How far short of the provider's interval still counts as due. The
     * schedule ticks at exactly that interval and `last_synced_at` is stamped
     * when the queued job runs, seconds *after* the tick — so measured to the
     * minute, a connection was always a few seconds short at the next tick and
     * synced on every other one, twelve hours apart rather than six.
     */
    private const GRACE_MINUTES = 30;

    public function handle(BankSyncer $syncer, AccountAccess $access): int
    {
        if (! config('finuoso.bank_sync.enabled')) {
            $this->warn('Bank sync is turned off (BANK_SYNC_ENABLED).');

            return self::SUCCESS;
        }

        $connections = $this->option('connection')
            ? BankConnection::query()->whereKey($this->option('connection'))->get()
            : BankConnection::query()->where('status', BankConnectionStatus::Active)->with('user')->get()
                ->filter($this->isDue(...))
                // A read-only account (docs/access-rules.md) can change nothing,
                // so a sync it cannot act on is a provider call spent for nobody.
                // An operator naming one with --connection still gets it.
                ->reject(fn (BankConnection $connection) => $access->levelFor($connection->user)->isReadOnly());

        foreach ($connections as $connection) {
            if ($this->option('now')) {
                $this->line("#{$connection->id} {$connection->provider}: ".$syncer->sync($connection)->summary());
            } else {
                SyncBankConnection::dispatch($connection);
            }
        }

        if (! $this->option('now')) {
            $this->info("Queued {$connections->count()} connection(s).");
        }

        return self::SUCCESS;
    }

    private function isDue(BankConnection $connection): bool
    {
        if ($connection->last_synced_at === null) {
            return true;
        }

        $interval = $connection->provider()->capabilities()->minIntervalMinutes - self::GRACE_MINUTES;

        return $connection->last_synced_at->addMinutes(max(0, $interval))->isPast();
    }
}
