<?php

namespace App\Jobs;

use App\BankSync\BankSyncer;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\Models\BankConnection;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One connection's sync, on the queue — the app's first job of its own.
 *
 * Unique per connection, so a schedule that fires while a slow sync is still
 * running does not start a second one fighting over the same rows. Only a
 * provider being unreachable is retried: BankSyncer turns every expected
 * failure (a dead credential, a rate limit, the row quota) into the
 * connection's own state and returns, so AlertOnFailedJob hears only about
 * a provider that stayed down through every retry.
 */
class SyncBankConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Twelve runs: three failures at most ($maxExceptions), the rest for a
     * connection whose history is still arriving, which releases the job
     * rather than failing it.
     */
    public int $tries = 12;

    public int $maxExceptions = 3;

    /**
     * Stated rather than left to the worker's 60-second default: a first sync
     * is several provider requests in a row, and a worker that kills the job
     * mid-walk fails it for a provider that was only slow. Under the database
     * queue's 90-second retry_after, or a second worker would start the same
     * job while this one still runs.
     */
    public int $timeout = 75;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    /** Long enough to cover every retry, so the lock outlives the job it guards. */
    public int $uniqueFor = 3600;

    /** A connection deleted while the job waited has nothing left to sync. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public BankConnection $bankConnection) {}

    public function uniqueId(): string
    {
        return (string) $this->bankConnection->id;
    }

    public function handle(BankSyncer $syncer): void
    {
        $report = $syncer->sync($this->bankConnection);

        Log::info('Bank sync', ['connection' => $this->bankConnection->id, 'result' => $report->summary()]);

        // The engine's own retry is dropped while this job holds the unique
        // lock, so the job comes back itself. Out of runs, it ends cleanly:
        // the connection is still due, and the schedule asks again.
        if ($report->historyPending && $this->attempts() < $this->tries) {
            $this->release(BankSyncer::HISTORY_RETRY_SECONDS);
        }
    }

    /**
     * Out of retries. A provider that stayed down already wrote its own
     * sentence onto the connection; anything else reached here having told the
     * owner nothing, so the card still read Active.
     */
    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof ProviderUnavailable) {
            return;
        }

        app(BankSyncer::class)->recordUnexpectedFailure($this->bankConnection);
    }
}
