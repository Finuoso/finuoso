<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\Money;

/**
 * Rolls the transaction ledger up to the tracking worksheet's grain:
 * per-category monthly totals, expressed the way the worksheet stores them.
 * The worksheet remains the source of truth — these totals are only offered as
 * drafts (ghost values) and variance hints.
 */
class TransactionSummaryService
{
    /**
     * Totals keyed like the worksheet's entries: "{category_id}_{month}" =>
     * "123.45". Only categorized transactions count (transfer inflow legs are
     * never categorized, so a transfer is represented once, by its outflow
     * leg's optional category). Signed ledger amounts map to worksheet
     * amounts by the category's direction: income keeps inflows, everything
     * else keeps outflows. A month that nets the "wrong" way is a credit and
     * comes back negative; only an exact-zero net is omitted.
     *
     * @return array<string, string>
     */
    public function totalsForYear(int $year): array
    {
        // A split transaction never contributes under its own category_id —
        // that's what whereDoesntHave('splits') excludes here — because each
        // split row below contributes its own slice to its own category
        // instead. Contributing both would double-count the same dollars.
        $rows = Transaction::forUser()
            ->whereNotNull('category_id')
            ->whereDoesntHave('splits')
            ->whereBetween('date', [$year.'-01-01', $year.'-12-31'])
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->get(['transactions.category_id', 'transactions.date', 'transactions.amount', 'categories.cash_flow']);

        // Split rows store an unsigned magnitude in the parent transaction's
        // own direction, so `transactions.amount`'s sign converts each split
        // row's amount back into the signed figure the rest of this method
        // already works in.
        $splitRows = TransactionSplit::query()
            ->whereHas('transaction', fn ($q) => $q->forUser())
            ->whereNotNull('transaction_splits.category_id')
            ->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id')
            ->join('categories', 'categories.id', '=', 'transaction_splits.category_id')
            ->whereBetween('transactions.date', [$year.'-01-01', $year.'-12-31'])
            ->get([
                'transaction_splits.category_id',
                'transactions.date',
                'transaction_splits.amount',
                'transactions.amount as transaction_amount',
                'categories.cash_flow',
            ]);

        $sums = [];
        $flows = [];
        foreach ($rows as $row) {
            $key = $row->category_id.'_'.$row->date->month;
            $sums[$key] = ($sums[$key] ?? 0.0) + (float) $row->amount;
            $flows[$key] = CashFlow::from((int) $row->cash_flow);
        }
        foreach ($splitRows as $row) {
            // Unlike $rows above, this is a raw joined select on
            // TransactionSplit, so the aliased `date` column is not cast to
            // Carbon — read the month directly out of the "Y-m-d" string.
            $month = (int) substr((string) $row->date, 5, 2);
            $key = $row->category_id.'_'.$month;
            $signed = (float) $row->transaction_amount < 0 ? -(float) $row->amount : (float) $row->amount;
            $sums[$key] = ($sums[$key] ?? 0.0) + $signed;
            $flows[$key] = CashFlow::from((int) $row->cash_flow);
        }

        $totals = [];
        foreach ($sums as $key => $raw) {
            // Signed by the category's direction: income keeps its inflows,
            // everything else keeps its outflows as positives. What is no longer
            // here is the max(0, …) clamp — a month that netted the "wrong" way
            // came out as 0 and was then dropped from the array entirely, so a
            // net-refund month rendered as no ghost, no variance flag and a
            // literal em dash in single-month mode's Transactions column:
            // indistinguishable from "no ledger activity at all". A refund is a
            // fact about the month, and the worksheet can store it now.
            $amount = round($flows[$key] === CashFlow::Income ? $raw : -$raw, 2);

            // An exact-zero net is still omitted. A ghost is a *suggestion*, and
            // "your ledger nets to precisely $0.00 here" is not one worth making
            // — the tracking rule's "an explicit 0 is a stored amount" is about a
            // user's deliberate act, not a derived draft. It also keeps
            // BackfillController::adoptLedger() honest, since that create()s rows
            // straight from these strings: a wall of $0.00 rows over every
            // category-month that happened to net flat would fabricate tracked
            // state and inflate TrackingCoverage on nothing.
            if ($amount !== 0.0) {
                $totals[$key] = Money::plain($amount);
            }
        }

        return $totals;
    }
}
