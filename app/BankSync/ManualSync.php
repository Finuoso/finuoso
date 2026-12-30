<?php

namespace App\BankSync;

use App\BankSync\Exceptions\ProviderException;
use App\BankSync\Exceptions\SyncOutlastedRequest;
use App\Jobs\SyncBankConnection;
use App\Models\BankConnection;

/**
 * One press of Sync now, for the Accounts page and the client API alike: the
 * provider's own spacing, an inline sync, and the queue for a fetch that
 * outlasts the request. Each caller words the outcome for itself.
 */
final class ManualSync
{
    /**
     * How long an inline sync may fetch before the rest is handed to the
     * queue. Read before each chunk after the first, so the worst case is this
     * plus one provider request (SimpleFIN's 30-second ceiling): about 50
     * seconds, inside nginx's 60-second fastcgi_read_timeout. A routine sync is
     * one chunk and never reaches the check.
     */
    public const INLINE_BUDGET_SECONDS = 20;

    public function __construct(private BankSyncer $syncer, private ConnectionsPanel $panel) {}

    public function run(BankConnection $connection): ManualSyncResult
    {
        $next = $this->panel->nextSync($connection);
        if ($next === null) {
            return new ManualSyncResult(refused: "{$connection->label} cannot sync right now.");
        }
        if ($next->isFuture()) {
            return new ManualSyncResult(tooSoon: "{$connection->label} synced recently. It can sync again ".$next->diffForHumans().'.');
        }

        try {
            $report = $this->syncer->sync($connection, budgetSeconds: self::INLINE_BUDGET_SECONDS);
        } catch (SyncOutlastedRequest) {
            SyncBankConnection::dispatch($connection);

            return new ManualSyncResult(queued: true);
        } catch (ProviderException $e) {
            return new ManualSyncResult(failed: $e->getMessage());
        }

        return match (true) {
            $report->skipped !== null => new ManualSyncResult(failed: "Not synced: {$report->skipped}."),
            $report->failed !== null => new ManualSyncResult(failed: $report->failed),
            default => new ManualSyncResult(report: $report),
        };
    }
}
