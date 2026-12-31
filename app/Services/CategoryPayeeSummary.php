<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\DayRange;
use App\Support\MerchantNormalizer;
use App\Support\Money;

/**
 * Who a budget line's money went to (or came from) over a year, read from the
 * ledger: the Category Detail report's "Top payees".
 *
 * Counted exactly as TransactionSummaryService::totalsForYear() counts the
 * same line, so the payees here add up to the figure the worksheet offers as
 * that line's ghost: every categorized row (a transfer's one categorized side
 * included), a split transaction through its split
 * rows and never under its own dormant category_id, and the sign taken from the
 * category's direction — income keeps inflows, everything else keeps outflows.
 * A refund therefore nets against its merchant rather than appearing as one.
 *
 * Payees are grouped by MerchantNormalizer::key(), the key the recurring-charge
 * reader uses, so "AMZN Mktp US*2K4" and "AMZN Mktp US*7Q1" are one merchant. A
 * row the normalizer has no opinion on keeps its own trimmed payee, since
 * dropping it would leave the list short of the line's total for no reason
 * the reader could see.
 *
 * Self-gating through Account::visible(): with Accounts off this answers null,
 * which the page reads as "omit the section", not "nobody was paid".
 */
class CategoryPayeeSummary
{
    /**
     * @return ?array{rows: list<object{name:string, total:float, count:int, last_on:string, share_pct:int}>, total:float, others:int}
     */
    public function forYear(Category $category, int $year, int $limit = 8): ?array
    {
        if (! Account::visible()->exists()) {
            return null;
        }

        $accounts = Account::visible()->select('id');
        $window = [$year.'-01-01', $year.'-12-31'];

        $rows = Transaction::forUser()
            ->whereIn('account_id', $accounts)
            ->where('category_id', $category->id)
            ->whereDoesntHave('splits')
            ->where(DayRange::between('date', ...$window))
            ->get(['account_id', 'date', 'payee', 'amount']);

        $splitRows = TransactionSplit::query()
            ->whereHas('transaction', fn ($q) => $q->forUser())
            ->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id')
            ->whereIn('transactions.account_id', $accounts)
            ->where('transaction_splits.category_id', $category->id)
            ->where(DayRange::between('transactions.date', ...$window))
            ->get([
                'transactions.account_id',
                'transactions.date',
                'transactions.payee',
                'transaction_splits.amount',
                'transactions.amount as transaction_amount',
            ]);

        // One signed list in the ledger's own direction (inflow +), then
        // flipped by the category's direction below — TransactionSummaryService's
        // order of operations.
        $signed = [];
        foreach ($rows as $row) {
            $signed[] = [(string) $row->payee, $row->date->toDateString(), (float) $row->amount, (int) $row->account_id];
        }
        foreach ($splitRows as $row) {
            // Split rows are stored in the parent's direction; a paycheck's
            // deductions are negative, and so come out as money leaving.
            $amount = (float) $row->transaction_amount < 0 ? -(float) $row->amount : (float) $row->amount;
            $signed[] = [(string) $row->payee, substr((string) $row->date, 0, 10), $amount, (int) $row->account_id];
        }

        $keepsInflows = $category->cash_flow === CashFlow::Income;
        $groups = [];
        foreach ($signed as [$payee, $date, $amount, $accountId]) {
            $key = MerchantNormalizer::key($payee);
            if ($key === '') {
                $key = '~'.mb_strtolower(trim($payee));
            }

            $group = $groups[$key] ?? ['names' => [], 'accounts' => [], 'total' => 0.0, 'count' => 0, 'last_on' => $date];
            $group['accounts'][$accountId] = true;
            $group['names'][$payee] = ($group['names'][$payee] ?? 0) + 1;
            $group['total'] += $keepsInflows ? $amount : -$amount;
            $group['count']++;
            $group['last_on'] = max($group['last_on'], $date);
            $groups[$key] = $group;
        }

        $total = round(array_sum(array_column($groups, 'total')), 2);

        $list = collect($groups)
            ->map(function (array $group, string $key) use ($total) {
                // The payee as the bank spelled it most often, which is the
                // spelling the reader will recognise from the ledger.
                arsort($group['names']);
                $name = trim((string) array_key_first($group['names']));
                $amount = round($group['total'], 2);

                return (object) [
                    'name' => $name === '' ? '(no payee)' : $name,
                    'total' => (float) Money::plain($amount),
                    'count' => $group['count'],
                    'last_on' => $group['last_on'],
                    'share_pct' => $total > 0 ? (int) round(max(0, $amount) / $total * 100) : 0,
                    // The one account all its rows sit in, for a link to that
                    // ledger filtered to it; null when they span several, since a
                    // ledger is one account and a link to one would show part of
                    // the total as if it were all of it.
                    'account_id' => count($group['accounts']) === 1 ? array_key_first($group['accounts']) : null,
                    'ledger_search' => self::ledgerSearch($key, array_keys($group['names'])),
                ];
            })
            // A merchant that netted to nothing or the wrong way (all refunds)
            // is not somewhere the money went.
            ->filter(fn (object $row) => $row->total > 0)
            ->sortByDesc('total')
            ->values();

        return [
            'rows' => $list->take($limit)->all(),
            'total' => (float) Money::plain($total),
            'others' => max(0, $list->count() - $limit),
        ];
    }

    /**
     * What to type into the ledger's search so it finds this payee's rows: the
     * one spelling when there is one, else the merchant key when every spelling
     * contains it ("kroger" in "KROGER #123" and "KROGER #456"), else null and
     * no link. The search is a substring of payee or memo (LedgerFilter), so a
     * key that one spelling lacks would show part of the rows as all of them.
     *
     * @param  list<string>  $spellings
     */
    private static function ledgerSearch(string $key, array $spellings): ?string
    {
        if (count($spellings) === 1) {
            $only = trim((string) $spellings[0]);

            return $only === '' ? null : $only;
        }

        if (str_starts_with($key, '~')) {
            return null;
        }

        foreach ($spellings as $spelling) {
            if (! str_contains(mb_strtolower((string) $spelling), $key)) {
                return null;
            }
        }

        return $key;
    }
}
