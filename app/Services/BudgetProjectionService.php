<?php

namespace App\Services;

use App\Bills\BillMonths;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\BudgetMonths;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where each category's year is heading — the **one** place a year-end figure
 * is worked out, so the budget reports that print one (Where to Focus, the
 * Next-Year Planner, and the Year-End Forecast on ROADMAP) can never show two
 * different answers for the same line.
 *
 * Three methods, because each is wrong in a different way and the spread
 * between them is itself information:
 *
 * - **pace** — tracked so far ÷ months tracked × 12. Needs nothing but this
 *   year, and overstates any line whose big month has already happened.
 * - **seasonal** — tracked so far, plus what the *same remaining months* held
 *   last year. The only one that knows December is expensive; available only
 *   when last year tracked every one of those months.
 * - **budget** — tracked so far, plus the remaining months at budget. What the
 *   year comes to if the plan holds from here.
 *
 * A line marked **irregular** (paid a few times a year) runs no `pace`: one
 * annual premium over three tracked months is not a quarter of four premiums.
 * Its `budget` figure is the budget itself, or what is paid when that is more,
 * since its budget is a year of payments rather than a monthly rate, and its
 * `expected` is seasonal, then that, then what is tracked so far. It has no
 * seasonal once last year's total is as good as paid: a premium that moved from
 * October to March was counted twice, once as paid and once from last year.
 *
 * A line whose **bills** give some months more than others runs neither `pace`
 * nor `seasonal`, irregular or not. Its `expected` is what is tracked, plus the
 * dates still to come, plus the line's usual month beside its bills
 * (`besideBills()`), so a premium is expected on the day its bill says.
 *
 * `expected` is seasonal where it exists and pace otherwise. Before anything
 * is tracked it is last year's total, then the budget. A year that is over
 * needs no method at all, and neither does one with an entry in all twelve
 * months once the month under way is not among them: every figure is simply
 * what was tracked.
 *
 * "Months tracked" is counted across the whole year, every cash flow — the
 * months the reader has entered anything for. A category with no entry in one
 * of those months spent nothing in it; a month nobody has entered is unknown.
 *
 * `complete` is the calendar's answer and never the count's: a year is over
 * once it has ended on the reader's clock. One entry in December makes twelve
 * tracked months, and with bills still to come that year is not how it ended.
 * While it is open, `open` says what the figures cover: the day they run
 * through, and the lines in use with no entry in the latest tracked month,
 * which the arithmetic above reads as $0.
 *
 * **The month under way is not a month.** When the reader's current month
 * holds entries it is still filling, so it is neither divided as a whole month
 * (which read half of December's groceries as all of them and pulled every
 * pace down) nor prorated by the day (which read rent paid on the 2nd as a
 * fifteenth of a month and pushed it up). Each method takes the month as **at
 * least** what that method expects of it: the line's rate over the finished
 * months for `pace`, the month's own budget for `budget`, last year's same
 * month for `seasonal`, or what is entered already when that is more. A line
 * with nothing entered yet this month is then projected to reach its usual
 * month rather than $0. An entry of $0 is an entry: that line is finished for
 * the month. With no finished month to take a rate from, `pace` reads the
 * month as before.
 */
class BudgetProjectionService
{
    /** The share of last year's total at which an irregular line's year counts as paid. */
    private const YEAR_PAID = 0.9;

    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetByMonth $byMonth,
        private BillMonths $bills,
    ) {}

    /**
     * @return array{
     *   trackedMonths:int, complete:bool,
     *   open: ?array{through:Carbon, month:string, missing:list<string>, partial:bool},
     *   categories: array<int, object{actual:float, pace:?float, seasonal:?float,
     *     budget:?float, expected:?float, low:?float, high:?float, basis:?string}>
     * }
     */
    public function yearEnd(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $elapsed = $this->summary->monthsElapsed($year, $today);

        [$current, $months] = $this->byCategoryMonth($year, $elapsed);
        $tracked = count($months);
        $complete = $year < $today->year;
        $untracked = array_values(array_diff(range(1, 12), $months));
        // The reader's current month, when it holds entries: still filling.
        $partial = ! $complete && $year === $today->year && in_array($today->month, $months, true)
            ? $today->month : null;
        // The tracked months that are over, the ones a rate can be read from.
        $finished = $partial === null ? $tracked : $tracked - 1;
        // Nothing left to project, whether or not the year is over yet.
        $settled = $complete || ($untracked === [] && $partial === null);

        $budgets = Budget::forUser()->where('year', $year)->pluck('amount', 'category_id');

        // Last year is only consulted while there are months to project.
        $last = [];
        $lastMonths = [];
        if (! $settled && $elapsed > 0) {
            [$last, $lastMonths] = $this->byCategoryMonth($year - 1, 12);
        }
        $toCome = $partial === null ? $untracked : [...$untracked, $partial];
        $seasonalKnown = $lastMonths !== [] && array_diff($toCome, $lastMonths) === [];

        $categories = [];

        $irregular = Category::forUser()->pluck('irregular', 'id');
        $budgetMonths = $this->byMonth->forYear($year, $budgets);
        // Lines whose bills give some months more than others, at what is still
        // going to be paid: a skipped date makes its month a quiet one, and
        // does not send the line back to last year's calendar.
        $billed = [];
        if (! $settled) {
            $none = array_fill(1, 12, 0.0);
            $payable = $this->bills->payable($year);
            foreach ($this->bills->due($year) as $id => $due) {
                if (! BudgetMonths::isEven(array_replace($none, $due))) {
                    $billed[$id] = array_replace($none, $payable[$id] ?? []);
                }
            }
        }
        $finishedMonths = array_values(array_diff($months, [$partial]));

        foreach ($irregular->keys() as $id) {
            $actual = round(array_sum($current[$id] ?? []), 2);
            $budget = (float) ($budgets[$id] ?? 0);

            if ($settled) {
                $categories[$id] = $this->figure($actual, null, null, null, $tracked > 0 ? $actual : null, 'actual');

                continue;
            }

            // A year that has not started: the plan is all there is to go on.
            if ($elapsed === 0) {
                $categories[$id] = $this->figure(0.0, null, null, $budget > 0 ? $budget : null, $budget > 0 ? $budget : null, 'budget');

                continue;
            }

            // The month under way, entered so far, and everything before it.
            $now = $partial === null ? 0.0 : (float) ($current[$id][$partial] ?? 0);
            $done = $actual - $now;
            // The month under way comes to at least what a method expects of it,
            // unless the reader entered $0 for it: that is an answer, and a card
            // paid off in August owes nothing more in December.
            $answeredZero = $partial !== null && isset($current[$id][$partial]) && $now === 0.0;
            $rest = fn (float $expected): float => $partial === null || $answeredZero ? 0.0 : max($now, $expected);

            $budgetWay = $budget > 0
                ? round($done + $rest($partial === null ? 0.0 : $budgetMonths->month($id, $partial)) + $budgetMonths->over($id, $untracked), 2)
                : null;

            // The bills say when the big months are, so neither this year's pace
            // nor last year's calendar is asked. They outrank the irregular mark.
            if (isset($billed[$id])) {
                $rate = $this->besideBills($billed[$id], $current[$id] ?? [], $finishedMonths);
                $expected = round(
                    $done + $rest($partial === null ? 0.0 : $billed[$id][$partial] + $rate)
                        + array_sum(array_intersect_key($billed[$id], array_flip($untracked))) + $rate * count($untracked),
                    2,
                );
                $categories[$id] = $this->figure($actual, null, null, $budgetWay, $expected, 'bills');

                continue;
            }

            if ($tracked === 0) {
                $lastTotal = $lastMonths !== [] ? round(array_sum($last[$id] ?? []), 2) : null;
                $categories[$id] = $this->figure(
                    0.0, null, $lastTotal, $budgetWay,
                    $lastTotal ?? $budgetWay, $lastTotal !== null ? 'seasonal' : 'budget',
                );

                continue;
            }

            if ($partial !== null && $finished > 0) {
                $rate = $done / $finished;
                $pace = round($done + $rate * (11 - $finished) + $rest($rate), 2);
            } else {
                $pace = round($actual / $tracked * 12, 2);
            }

            $seasonal = $seasonalKnown
                ? round(
                    $done + $rest((float) ($last[$id][$partial] ?? 0))
                        + array_sum(array_intersect_key($last[$id] ?? [], array_flip($untracked))),
                    2,
                )
                : null;

            // An irregular line's budget is a year's payments, not a monthly
            // rate: the year comes to it, or to what is paid when that is more.
            if ($irregular[$id]) {
                // Last year's remaining months are not still to come when their
                // payment has been made already, in another month.
                $lastTotal = count($lastMonths) === 12 ? round(array_sum($last[$id] ?? []), 2) : 0.0;
                if ($lastTotal > 0 && $seasonal > $actual && $actual >= round($lastTotal * self::YEAR_PAID, 2)) {
                    $seasonal = null;
                }

                $plan = $budget > 0 ? round(max($actual, $budget), 2) : null;
                $categories[$id] = $this->figure(
                    $actual, null, $seasonal, $plan,
                    $seasonal ?? $plan ?? $actual,
                    $seasonal !== null ? 'seasonal' : ($plan !== null ? 'budget' : 'actual'),
                );

                continue;
            }

            $categories[$id] = $this->figure(
                $actual, $pace, $seasonal, $budgetWay,
                $seasonal ?? $pace, $seasonal !== null ? 'seasonal' : 'pace',
            );
        }

        return [
            'trackedMonths' => $tracked,
            'complete' => $complete,
            'open' => $complete || $months === [] ? null : $this->coverage($year, max($months), $today, $current, $budgets) + [
                'partial' => $partial !== null,
            ],
            'categories' => $categories,
        ];
    }

    /**
     * What a line with bills comes to in a month besides them: its finished
     * months with nothing due, which hold nothing else, or where a bill falls in
     * every one, what each ran past its bills by.
     *
     * @param  array<int, float>  $due  1..12 => what its bills put there
     * @param  array<int, float>  $entered  month => amount
     * @param  list<int>  $finished
     */
    private function besideBills(array $due, array $entered, array $finished): float
    {
        $clear = array_filter($finished, fn (int $month) => $due[$month] <= 0);
        $read = $clear ?: $finished;

        if ($read === []) {
            return 0.0;
        }

        return array_sum(array_map(
            fn (int $month) => max(0.0, ($entered[$month] ?? 0.0) - $due[$month]), $read,
        )) / count($read);
    }

    /**
     * What an open year's figures cover. They run to the end of the latest
     * tracked month, or to today inside it. A line in use (budgeted, or tracked
     * earlier in the year) with no entry in that month is named, because a bill
     * not entered yet and a month with no spending look the same in the totals.
     * An entry of $0 is an entry.
     *
     * @param  array<int, array<int, float>>  $current  categoryId => [month => amount]
     * @param  Collection<int, mixed>  $budgets  categoryId => annual amount
     * @return array{through:Carbon, month:string, missing:list<string>}
     */
    private function coverage(int $year, int $month, Carbon $today, array $current, Collection $budgets): array
    {
        $monthEnd = Carbon::create($year, $month)->endOfMonth()->startOfDay();

        return [
            'through' => $monthEnd->lt($today) ? $monthEnd : $today->copy(),
            'month' => $monthEnd->format('F'),
            // The reports' own row order, as ytdComparison() lists them.
            'missing' => Category::forUser()
                ->orderBy('cash_flow')->orderBy('group_name')->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name'])
                ->filter(fn (Category $category) => ! isset($current[$category->id][$month])
                    && (isset($current[$category->id]) || (float) ($budgets[$category->id] ?? 0) > 0))
                ->pluck('name')->values()->all(),
        ];
    }

    /**
     * @return array{0: array<int, array<int, float>>, 1: list<int>} categoryId => [month => amount], and the months that hold anything
     */
    private function byCategoryMonth(int $year, int $throughMonth): array
    {
        $byCategory = [];
        $months = [];

        TrackingEntry::forUser()
            ->where('year', $year)->where('month', '<=', $throughMonth)
            ->get(['category_id', 'month', 'amount'])
            ->each(function (TrackingEntry $entry) use (&$byCategory, &$months) {
                $byCategory[$entry->category_id][$entry->month] = (float) $entry->amount;
                $months[$entry->month] = true;
            });

        $months = array_keys($months);
        sort($months);

        return [$byCategory, $months];
    }

    private function figure(float $actual, ?float $pace, ?float $seasonal, ?float $budget, ?float $expected, string $basis): object
    {
        // Its bills are a method of their own, with no column.
        $known = array_filter([$pace, $seasonal, $budget, $basis === 'bills' ? $expected : null], fn (?float $value) => $value !== null);

        return (object) [
            'actual' => $actual,
            'pace' => $pace,
            'seasonal' => $seasonal,
            'budget' => $budget,
            'expected' => $expected,
            'low' => $known === [] ? $expected : min($known),
            'high' => $known === [] ? $expected : max($known),
            'basis' => $expected === null ? null : $basis,
        ];
    }
}
