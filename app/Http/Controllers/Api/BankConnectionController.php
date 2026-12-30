<?php

namespace App\Http\Controllers\Api;

use App\BankSync\ConnectionsPanel;
use App\BankSync\ManualSync;
use App\Enums\BankConnectionStatus;
use App\Exceptions\CodedHttpException;
use App\Http\Controllers\Controller;
use App\Models\BankConnection;
use Illuminate\Http\JsonResponse;

/**
 * The bank connections as a phone needs them: enough to say which bank is
 * behind, and Sync now. Connecting, repairing and linking stay on the web,
 * where the provider's own page opens and the agreement is asked. The sync is
 * the Accounts page's own (App\BankSync\ManualSync).
 */
class BankConnectionController extends Controller
{
    public function index(ConnectionsPanel $panel): JsonResponse
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);

        $connections = BankConnection::query()->forUser()
            ->where('status', '!=', BankConnectionStatus::Disconnected)
            ->with('remoteAccounts')
            ->orderBy('id')->get();

        return response()->json(['data' => $connections->map(function (BankConnection $connection) use ($panel) {
            $next = $panel->nextSync($connection);

            return [
                'id' => $connection->id,
                'name' => $connection->label,
                'status' => $connection->status->value,
                'status_label' => $connection->status->label(),
                'problem' => $connection->last_error,
                'can_sync' => $next !== null && ! $next->isFuture(),
                'sync_wait_minutes' => $next === null ? null : max(0, (int) ceil(now()->diffInSeconds($next) / 60)),
                'account_ids' => $connection->remoteAccounts->pluck('account_id')->filter()->values(),
            ];
        })->values()]);
    }

    /**
     * No 429 for "too soon" (the bank-sync-now limiter in AppServiceProvider
     * says why), and no 5xx for a bank that did not answer: neither is the
     * API failing, and an app treats both as a reason to stop asking it anything.
     */
    public function sync(BankConnection $bankConnection, ManualSync $manual): JsonResponse
    {
        abort_unless(config('finuoso.bank_sync.enabled'), 404);

        $result = $manual->run($bankConnection);

        if ($result->tooSoon !== null) {
            throw new CodedHttpException(422, 'sync_too_soon', $result->tooSoon);
        }
        if ($result->problem() !== null) {
            throw new CodedHttpException(422, 'sync_failed', $result->problem());
        }

        return response()->json(['data' => [
            'finished' => ! $result->queued,
            'written' => $result->report?->written ?? 0,
            'held' => $result->report?->held ?? 0,
            'history_pending' => $result->report?->historyPending ?? false,
        ]]);
    }
}
