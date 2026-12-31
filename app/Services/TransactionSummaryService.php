<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\DayRange;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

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
     * "123.45". Only categorized transactions count (a transfer has one category
     * at most, on the side TransferService put it, so it is counted once).
     * Signed ledger amounts map to worksheet
     * amounts by the category's direction: income keeps inflows, everything
     * else keeps outflows. A month that nets the "wrong" way is a credit and
     * comes back negative; only an exact-zero net is omitted.
     *
     * @return array<string, string>
     */
    public function totalsForYear(int $year): array
    {
        $from = $year.'-01-01';
        $to = $year.'-12-31';

        $rows = $this->unsplit($from, $to)
            ->get(['transactions.category_id', 'transactions.date', 'transactions.amount', 'categories.cash_flow']);

        $splitRows = $this->split($from, $to)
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

    /**
     * The transactions behind one worksheet cell — what the tracking grid's
     * ledger popover lists. Built from the very queries totalsForYear() sums,
     * so `total` is that method's figure for the cell by construction, not by
     * a second copy of its rules: the list and the ghost cannot drift.
     *
     * Each row is signed the worksheet's way (an outflow on an expense is
     * positive, a refund negative), newest first, at most $limit of them;
     * `more` counts the rest. `total` is over every row, listed or not.
     *
     * @return array{total: ?string, rows: list<array{id: int, date: string, payee: ?string,
     *     memo: ?string, account: string, amount: string, split: bool, url: string}>, more: int}
     */
    public function cellBreakdown(Category $category, int $year, int $month, int $limit = 25): array
    {
        $start = Carbon::create($year, $month, 1);
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();
        $income = $category->cash_flow === CashFlow::Income;

        $unsplit = $this->unsplit($from, $to)
            ->where('transactions.category_id', $category->id)
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->get([
                'transactions.id', 'transactions.account_id', 'transactions.date', 'transactions.payee',
                'transactions.memo', 'transactions.amount', 'accounts.name as account_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'account_id' => (int) $row->account_id,
                'date' => substr((string) $row->getRawOriginal('date'), 0, 10),
                'payee' => $row->payee,
                'memo' => $row->memo,
                'account' => (string) $row->account_name,
                'signed' => (float) $row->amount,
                'split' => false,
            ]);

        $split = $this->split($from, $to)
            ->where('transaction_splits.category_id', $category->id)
            ->join('accounts', 'accounts.id', '=', 'transactions.account_id')
            ->get([
                'transactions.id as transaction_id', 'transactions.account_id', 'transactions.date',
                'transactions.payee', 'transactions.memo as transaction_memo', 'transaction_splits.memo',
                'transaction_splits.amount', 'transactions.amount as transaction_amount',
                'accounts.name as account_name',
            ])
            ->map(fn ($row) => [
                'id' => (int) $row->transaction_id,
                'account_id' => (int) $row->account_id,
                'date' => substr((string) $row->date, 0, 10),
                'payee' => $row->payee,
                'memo' => $row->memo ?? $row->transaction_memo,
                'account' => (string) $row->account_name,
                // totalsForYear()'s conversion: a split is stored in its
                // parent's direction, a paycheck's deduction negative.
                'signed' => (float) $row->transaction_amount < 0 ? -(float) $row->amount : (float) $row->amount,
                'split' => true,
            ]);

        $all = $unsplit->concat($split)
            ->sortBy([['date', 'desc'], ['id', 'desc']])
            ->values();

        $total = round($all->sum(fn (array $row) => $income ? $row['signed'] : -$row['signed']), 2);

        return [
            'total' => $total !== 0.0 ? Money::plain($total) : null,
            'rows' => $all->take($limit)->map(fn (array $row) => [
                'id' => $row['id'],
                'date' => $row['date'],
                'payee' => $row['payee'],
                'memo' => $row['memo'],
                'account' => $row['account'],
                'amount' => Money::plain(round($income ? $row['signed'] : -$row['signed'], 2)),
                'split' => $row['split'],
                'url' => route('ledger.index', ['account' => $row['account_id'], 'highlight' => $row['id']]).'#txn-'.$row['id'],
            ])->all(),
            'more' => max(0, $all->count() - $limit),
        ];
    }

    /**
     * Categorized, unsplit transactions in a date range, joined to their
     * category. A split transaction never contributes under its own
     * category_id — that is what whereDoesntHave('splits') excludes — because
     * each split row contributes its own slice to its own category instead.
     * Contributing both would double-count the same dollars.
     */
    private function unsplit(string $from, string $to): Builder
    {
        return Transaction::forUser()
            ->whereNotNull('transactions.category_id')
            ->whereDoesntHave('splits')
            ->where(DayRange::between('transactions.date', $from, $to))
            ->join('categories', 'categories.id', '=', 'transactions.category_id');
    }

    /**
     * Categorized split rows whose parent falls in the range, joined to the
     * parent and the split's category. Split rows are stored in the parent's
     * direction (a paycheck's deductions negative), so callers convert with the
     * parent's sign.
     */
    private function split(string $from, string $to): Builder
    {
        return TransactionSplit::query()
            ->whereHas('transaction', fn ($q) => $q->forUser())
            ->whereNotNull('transaction_splits.category_id')
            ->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id')
            ->join('categories', 'categories.id', '=', 'transaction_splits.category_id')
            ->where(DayRange::between('transactions.date', $from, $to));
    }
}
