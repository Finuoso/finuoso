<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Services\LedgerExportOptions;
use App\Services\LedgerExportService;
use App\Support\Csv\CsvWriter;
use App\Support\CurrentUser;
use App\Support\LedgerFilter;
use App\Support\Qif\QifWriter;
use App\Support\UserClock;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The ledger's Export modal, both formats.
 *
 * Its own controller rather than a method on LedgerController, matching
 * ImportController and TrackingCsvController: a download is a different kind of
 * response from a page, and the page controller stays about the page.
 *
 * The timeframe options need no translation — "current filter" is literally the
 * ledger's own query string forwarded, so LedgerFilter reads it here exactly as
 * it read it there, and "date range" is the same two parameters with different
 * values. "Everything" is the absence of all five.
 */
class LedgerExportController extends Controller
{
    public function export(
        Request $request,
        LedgerExportService $service,
        Account $account,
    ): StreamedResponse {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        $request->validate(['format' => ['nullable', 'in:csv,qif']]);

        $filter = LedgerFilter::fromRequest($request);
        $stamp = UserClock::today()->format('Y-m-d');
        $slug = str($account->name)->slug()->value() ?: 'account';

        if ($request->input('format') === 'qif') {
            return QifWriter::download(
                "finuoso-{$slug}-{$stamp}.qif",
                $account->type->qifType(),
                $service->qifRecords($account, $filter),
            );
        }

        return CsvWriter::downloadRows(
            "finuoso-{$slug}-{$stamp}.csv",
            // downloadRows, not download: the service yields its own header row
            // so the split-rows and Debit/Credit toggles decide the columns in
            // one place rather than the controller restating them.
            $service->csvRows($account, $filter, LedgerExportOptions::fromRequest($request, $filter)),
        );
    }
}
