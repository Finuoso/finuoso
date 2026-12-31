<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\ChargeCadence;
use App\Enums\ChargeStat;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\DayRange;
use App\Support\MerchantNormalizer;
use App\Support\RecurringCharge;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Which repeating charges a budget line is made of, read from the ledger.
 *
 * A budget line is a lump sum, and a lump sum cannot say that $600 of it was a
 * gym that stopped charging in August. The Next-Year Planner reads tracked
 * totals only, so to it a cancelled membership and a once-a-year December bill
 * are the same quiet line. The ledger knows the difference, one merchant at a
 * time, and this is the one place that asks it.
 *
 * **It reads; it never decides.** Nothing here calls a charge cancelled,
 * rewrites a budget or feeds a projection. It answers "what repeats in this
 * line, and when was each last seen" and the reader does the rest — the
 * recurring-charge rule in docs/budget-planner-rules.md.
 *
 * Four decisions worth not rediscovering:
 *
 * **Grouped by MerchantNormalizer::key(), on the payee alone** — the same
 * grouping TransactionClassifier's history tier uses, so `PLANET FITNESS #1234`
 * and `PLANET FITNESS #0871` are one merchant. The fingerprint's normalization
 * is far too weak for this; it exists to identify a row, not a merchant.
 *
 * **Grouped in PHP, not SQL**, for CardChargeObserver's reason: date arithmetic
 * is dialect-specific and this app runs SQLite and MySQL both.
 *
 * **The current month counts.** CardChargeObserver excludes it because it sums
 * months and a partial month understates the sum. This counts occurrences and
 * reports the date of the last one, and a charge that landed on the 3rd is as
 * real as any other.
 *
 * **Cadence comes from the gaps first.** A utility bill moves every month and is
 * still a monthly bill, so its amount is reported as a typical figure with its
 * spread. Only the short cadences and twice a year ask the amount to hold too.
 */
class RecurringChargeObserver
{
    /**
     * The repeating charges in each of these lines, largest yearly cost first.
     * A line with none is absent from the answer rather than present and empty.
     *
     * Self-gating: with Accounts off `Account::visible()` matches nothing, so
     * this answers `[]` exactly as it does for a user with no ledger at all.
     *
     * @param  list<int>  $categoryIds
     * @return array<int, list<RecurringCharge>>
     */
    public function forCategories(array $categoryIds, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? UserClock::today())->copy()->startOfDay();

        // Spending lines only. Income repeats too, but "your paycheck is a
        // recurring charge" is not something a budget item is for. Scoping
        // through forUser() also means a foreign id simply matches nothing.
        $ids = Category::forUser()
            ->whereIn('id', $categoryIds)
            ->where('cash_flow', '!=', CashFlow::Income->value)
            ->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $start = $asOf->copy()
            ->subMonthsNoOverflow((int) config('finuoso.recurring_charges.window_months'));
        $window = [$start, $asOf];
        $accounts = Account::visible()->select('id');

        // [category id][merchant key][date] => amount charged that day
        $charges = [];

        // The same two-query shape as TransactionSummaryService::totalsForYear():
        // a split transaction contributes through its split rows and never
        // under its own (dormant) category_id.
        $rows = Transaction::forUser()
            ->whereIn('account_id', $accounts)
            ->whereNull('transfer_id')
            ->whereIn('category_id', $ids)
            ->whereDoesntHave('splits')
            ->where('amount', '<', 0)
            ->where(DayRange::between('date', ...$window))
            ->get(['category_id', 'date', 'payee', 'amount']);

        foreach ($rows as $row) {
            $this->add($charges, (int) $row->category_id, (string) $row->payee,
                $row->date->toDateString(), abs((float) $row->amount));
        }

        $splitRows = TransactionSplit::query()
            ->whereHas('transaction', fn ($q) => $q->forUser())
            ->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id')
            ->whereIn('transactions.account_id', $accounts)
            ->whereNull('transactions.transfer_id')
            ->whereIn('transaction_splits.category_id', $ids)
            ->where('transactions.amount', '<', 0)
            ->where(DayRange::between('transactions.date', ...$window))
            ->get([
                'transaction_splits.category_id',
                'transactions.date',
                'transactions.payee',
                'transaction_splits.amount',
            ]);

        foreach ($splitRows as $row) {
            // A raw joined select, so `date` is not cast — take the Y-m-d part.
            $this->add($charges, (int) $row->category_id, (string) $row->payee,
                substr((string) $row->date, 0, 10), (float) $row->amount);
        }

        $found = [];
        foreach ($charges as $categoryId => $merchants) {
            $list = [];
            foreach ($merchants as $key => $byDate) {
                if ($charge = $this->read((string) $key, $byDate, $asOf)) {
                    $list[] = $charge;
                }
            }

            if ($list !== []) {
                usort($list, fn (RecurringCharge $a, RecurringCharge $b) => $b->annual() <=> $a->annual());
                $found[$categoryId] = array_slice($list, 0, (int) config('finuoso.recurring_charges.max_per_line'));
            }
        }

        return $found;
    }

    /** @return list<RecurringCharge> */
    public function forCategory(Category $category, ?Carbon $asOf = null): array
    {
        return $this->forCategories([$category->id], $asOf)[$category->id] ?? [];
    }

    /**
     * The day a line's ledger is read as of: today, or the last day of the
     * year being looked at when that year is already over — the report-vantage
     * rule, so 2025 is described from what 2025 knew.
     */
    public static function asOfFor(int $year, ?Carbon $today = null): Carbon
    {
        $today = ($today ?? UserClock::today())->copy()->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->startOfDay();

        return $yearEnd->lessThan($today) ? $yearEnd : $today;
    }

    /**
     * @param  array<int, array<string, array<string, float>>>  $charges
     */
    private function add(array &$charges, int $categoryId, string $payee, string $date, float $amount): void
    {
        $key = MerchantNormalizer::key($payee);

        // An empty key is the normalizer saying it has no opinion; grouping
        // every such row together would invent a merchant called nothing.
        if ($key === '' || $amount <= 0) {
            return;
        }

        // Two charges from one merchant on one day are one occurrence: the
        // cadence is read from the gaps, and a zero-day gap is not a cadence.
        $charges[$categoryId][$key][$date] = ($charges[$categoryId][$key][$date] ?? 0.0) + $amount;
    }

    /**
     * One merchant's charges read as a repeating one, or null. Also asked by
     * App\Bills\BillFinder about a merchant across the whole ledger, so a bill
     * and a budget line can never disagree about what repeats.
     *
     * @param  array<string, float>  $byDate  date => amount
     */
    public function read(string $key, array $byDate, Carbon $asOf, bool $pay = false): ?RecurringCharge
    {
        ksort($byDate);
        $dates = array_map(fn (string $date) => Carbon::parse($date), array_keys($byDate));

        $cadence = ChargeCadence::read($dates, array_values($byDate), $pay);
        if ($cadence === null) {
            return null;
        }

        $amounts = array_values($byDate);
        $last = end($dates);

        return new RecurringCharge(
            name: Str::limit(Str::title($key), 60, ''),
            cadence: $cadence,
            typical: ChargeStat::Median->of($amounts),
            low: round(min($amounts), 2),
            high: round(max($amounts), 2),
            count: count($dates),
            firstOn: $dates[0],
            lastOn: $last,
            lapsed: $last->diffInDays($asOf) > $cadence->graceDays(),
        );
    }
}
