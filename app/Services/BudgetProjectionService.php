<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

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
 * `expected` is seasonal where it exists and pace otherwise. Before anything
 * is tracked it is last year's total, then the budget. A year that is over
 * needs no method at all: every figure is simply what was tracked.
 *
 * "Months tracked" is counted across the whole year, every cash flow — the
 * months the reader has entered anything for. A category with no entry in one
 * of those months spent nothing in it; a month nobody has entered is unknown.
 */
class BudgetProjectionService
{
    public function __construct(private BudgetSummaryService $summary) {}

    /**
     * @return array{
     *   trackedMonths:int, complete:bool,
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
        $complete = $year < $today->year || $tracked === 12;
        $untracked = array_values(array_diff(range(1, 12), $months));

        $budgets = Budget::forUser()->where('year', $year)->pluck('amount', 'category_id');

        // Last year is only consulted for a year still in progress.
        $last = [];
        $lastMonths = [];
        if (! $complete && $elapsed > 0) {
            [$last, $lastMonths] = $this->byCategoryMonth($year - 1, 12);
        }
        $seasonalKnown = $lastMonths !== [] && array_diff($untracked, $lastMonths) === [];

        $categories = [];

        foreach (Category::forUser()->pluck('id') as $id) {
            $actual = round(array_sum($current[$id] ?? []), 2);
            $budget = (float) ($budgets[$id] ?? 0);

            if ($complete) {
                $categories[$id] = $this->figure($actual, null, null, null, $tracked > 0 ? $actual : null, 'actual');

                continue;
            }

            // A year that has not started: the plan is all there is to go on.
            if ($elapsed === 0) {
                $categories[$id] = $this->figure(0.0, null, null, $budget > 0 ? $budget : null, $budget > 0 ? $budget : null, 'budget');

                continue;
            }

            $budgetWay = $budget > 0 ? round($actual + $budget / 12 * count($untracked), 2) : null;

            if ($tracked === 0) {
                $lastTotal = $lastMonths !== [] ? round(array_sum($last[$id] ?? []), 2) : null;
                $categories[$id] = $this->figure(
                    0.0, null, $lastTotal, $budgetWay,
                    $lastTotal ?? $budgetWay, $lastTotal !== null ? 'seasonal' : 'budget',
                );

                continue;
            }

            $pace = round($actual / $tracked * 12, 2);
            $seasonal = $seasonalKnown
                ? round($actual + array_sum(array_intersect_key($last[$id] ?? [], array_flip($untracked))), 2)
                : null;

            $categories[$id] = $this->figure(
                $actual, $pace, $seasonal, $budgetWay,
                $seasonal ?? $pace, $seasonal !== null ? 'seasonal' : 'pace',
            );
        }

        return ['trackedMonths' => $tracked, 'complete' => $complete, 'categories' => $categories];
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
        $known = array_filter([$pace, $seasonal, $budget], fn (?float $value) => $value !== null);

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
