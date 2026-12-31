<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

/**
 * The Seasonality budget report: which months each line lands in, averaged
 * over the years that have been tracked.
 *
 * It exists because a budget is one annual amount and every month is measured
 * against a twelfth of it. An insurance premium paid twice a year is then
 * "over" twice and "under" ten times, every year, without anything being
 * wrong — and this is the page that says which lines those are.
 *
 * A month's figure for a line is its average over the years **in which that
 * month was tracked at all**. A year tracked through June says nothing about
 * July, so it is left out of July's average rather than counted as a zero;
 * within a tracked month, a line with no entry did spend nothing and is one.
 *
 * A line "has a season" when its heaviest month is at least PEAK_RATIO times
 * its own average month. The comparison is with the line itself, never with
 * other lines: the question is the shape of the year, not the size of it.
 */
class BudgetSeasonalityService
{
    /** How many years the averages reach back over. */
    public const YEARS = 5;

    /** Heaviest month ÷ average month at which a line counts as seasonal. */
    public const PEAK_RATIO = 2.0;

    /** Fewer covered months than this and a shape is a guess, so none is called. */
    private const MIN_MONTHS = 6;

    /** Below this monthly average a line is too small for its shape to matter. */
    private const MIN_AVERAGE = 10.0;

    /** How many seasonal lines the list names. */
    private const LISTED = 8;

    public function __construct(private BudgetSummaryService $summary, private BudgetByMonth $byMonth) {}

    public function report(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        $categories = Category::forUser()
            ->orderBy('cash_flow')->orderBy('group_name')->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'group_name', 'cash_flow']);

        $base = [
            'year' => $year, 'years' => [], 'coverage' => [], 'sections' => collect(), 'totals' => [],
            'seasonal' => collect(), 'heaviest' => null, 'lightest' => null, 'typicalMonth' => null,
        ];

        if ($categories->isEmpty()) {
            return ['state' => 'empty'] + $base;
        }

        // The most recent tracked years at or before the one being read.
        $years = TrackingEntry::forUser()->where('year', '<=', $year)
            ->distinct()->orderByDesc('year')->limit(self::YEARS)->pluck('year')->all();

        // category => month => summed amount, and month => [year => true].
        $sums = [];
        $coverage = [];
        TrackingEntry::forUser()->whereIn('year', $years)
            ->get(['category_id', 'year', 'month', 'amount'])
            ->each(function (TrackingEntry $entry) use (&$sums, &$coverage, $today) {
                if ($entry->month > $this->summary->monthsElapsed($entry->year, $today)) {
                    return;
                }

                $sums[$entry->category_id][$entry->month] = ($sums[$entry->category_id][$entry->month] ?? 0) + (float) $entry->amount;
                $coverage[$entry->month][$entry->year] = true;
            });

        if ($coverage === []) {
            return ['state' => 'untracked'] + $base;
        }

        ksort($coverage);
        $covered = array_map('count', $coverage);
        $budgets = Budget::forUser()->where('year', $year)->pluck('amount', 'category_id');

        $rows = $categories->map(function (Category $category) use ($sums, $covered, $budgets) {
            $months = [];
            foreach ($covered as $month => $yearCount) {
                $months[$month] = round(($sums[$category->id][$month] ?? 0) / $yearCount, 2);
            }

            return (object) ([
                'category_id' => $category->id,
                'name' => $category->name,
                'group_name' => $category->group_name,
                'cash_flow' => $category->cash_flow,
                'monthly_budget' => round((float) ($budgets[$category->id] ?? 0) / 12, 2),
            ] + $this->shape($months));
        })->filter(fn (object $row) => $row->peak > 0)->values();

        $totals = [];
        foreach (CashFlow::cases() as $flow) {
            $months = [];
            foreach (array_keys($covered) as $month) {
                $months[$month] = round((float) $rows->where('cash_flow', $flow)->sum(fn (object $row) => $row->months[$month]), 2);
            }
            $totals[$flow->value] = (object) $this->shape($months);
        }

        // Months over their own budget: what the worksheet will tint.
        $budgetMonths = $this->byMonth->forYear($year, $budgets);
        $rows->each(function (object $row) use ($budgetMonths) {
            $row->months_over_budget = $row->monthly_budget > 0
                ? count(array_filter($row->months, fn (float $amount, int $month) => $amount > $budgetMonths->month($row->category_id, $month) + 0.005, ARRAY_FILTER_USE_BOTH))
                : null;
        });

        $spending = $totals[CashFlow::Expense->value];
        $ranked = $spending->months;
        arsort($ranked);

        return [
            'state' => 'ready',
            'years' => array_reverse($years),
            'coverage' => $covered,
            'sections' => $rows->groupBy(fn (object $row) => $row->cash_flow->value),
            'totals' => $totals,
            'seasonal' => $rows->where('seasonal', true)
                ->sortByDesc(fn (object $row) => $row->peak - $row->average)
                ->take(self::LISTED)->values(),
            'seasonalCount' => $rows->where('seasonal', true)->count(),
            'heaviest' => $spending->peak > 0 ? ['month' => array_key_first($ranked), 'amount' => reset($ranked)] : null,
            'lightest' => $spending->peak > 0 && count($ranked) > 1
                ? ['month' => array_key_last($ranked), 'amount' => end($ranked)] : null,
            'typicalMonth' => $spending->average,
        ] + $base;
    }

    /**
     * The shape of one row of monthly averages.
     *
     * @param  array<int, float>  $months  month => average, covered months only
     * @return array{months: array<int, float>, average: float, annual: float, peak: float, peak_months: list<int>, seasonal: bool}
     */
    private function shape(array $months): array
    {
        $average = $months === [] ? 0.0 : array_sum($months) / count($months);
        $peak = $months === [] ? 0.0 : max($months);
        $callable = count($months) >= self::MIN_MONTHS && $average >= self::MIN_AVERAGE;

        return [
            'months' => $months,
            'average' => round($average, 2),
            // A year at these averages; uncovered months are not guessed at.
            'annual' => round(array_sum($months), 2),
            'peak' => $peak,
            'peak_months' => $callable
                ? array_keys(array_filter($months, fn (float $amount) => $amount >= $average * self::PEAK_RATIO))
                : [],
            'seasonal' => $callable && $peak >= $average * self::PEAK_RATIO,
        ];
    }
}
