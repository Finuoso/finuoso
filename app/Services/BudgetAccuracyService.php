<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\BudgetRemaining;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Plan Accuracy budget report: how well each past budget predicted the
 * year it was written for, by year, group and category.
 *
 * Every year is measured over the **months it tracked**, against that many
 * twelfths of its budget — Where to Focus's proration rule, applied to each
 * year on its own. A year tracked through June is then six months of spending
 * against six months of budget rather than half a year reading as a budget
 * that was twice too large, and the year in progress needs no special case.
 *
 * Two different questions are answered and kept apart. *How far off was the
 * year* is a net figure: lines over and lines under cancel. *How far off were
 * the lines* is the typical miss — the sum of every spending line's distance
 * from its budget, either way, over the sum of those budgets — and does not
 * cancel. A year can land on its total with every line wrong, and only the
 * second figure says so.
 *
 * A line is "on plan" within TOLERANCE of its budget. A line with spending and
 * no budget is not a miss of any size; it is counted apart, as it is on Where
 * to Focus.
 *
 * **An estimated figure is left out, both halves.** Fill from budget writes a
 * month at its share of the budget, so measuring it against that budget grades
 * the plan against itself and reads as on plan by construction. A line's
 * estimated months come off its actual and off its months of budget alike, and
 * a month holding nothing but estimates is not a tracked month at all. The year
 * is still marked, so the reader knows some months were set aside.
 */
class BudgetAccuracyService
{
    /** How many years the report sets side by side. */
    public const YEARS = 5;

    /** A line within this share of its budget counts as on plan. */
    public const TOLERANCE = 0.10;

    /** A tendency needs this many budgeted years behind it. */
    private const MIN_YEARS_FOR_TENDENCY = 2;

    /** How many lines each "every year" list names. */
    private const REPEATS = 6;

    public function __construct(private BudgetSummaryService $summary) {}

    public function report(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        $categories = Category::forUser()
            ->orderBy('cash_flow')->orderBy('group_name')->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'group_name', 'cash_flow']);

        $base = ['year' => $year, 'years' => [], 'summaries' => [], 'sections' => [], 'over' => collect(), 'under' => collect()];

        if ($categories->isEmpty()) {
            return ['state' => 'empty'] + $base;
        }

        // year => category => amount, and year => [month => true], counting only
        // months that have happened: a figure typed ahead is not a result yet.
        // year => category => [month, …] for estimated cells, kept apart:
        // an estimate is neither spending nor a month of budget to measure.
        $actuals = [];
        $months = [];
        $estimates = [];
        TrackingEntry::forUser()->where('year', '<=', $year)
            ->get(['category_id', 'year', 'month', 'amount', 'source'])
            ->each(function (TrackingEntry $entry) use (&$actuals, &$months, &$estimates, $today) {
                if ($entry->month > $this->summary->monthsElapsed($entry->year, $today)) {
                    return;
                }

                if ($entry->source === TrackingSource::Estimate) {
                    $estimates[$entry->year][$entry->category_id][] = $entry->month;

                    return;
                }

                $actuals[$entry->year][$entry->category_id] = ($actuals[$entry->year][$entry->category_id] ?? 0) + (float) $entry->amount;
                $months[$entry->year][$entry->month] = true;
            });

        // year => category => estimated months that fall in a tracked month,
        // the months to take off that line's share of its budget. An estimate
        // in a month nothing real was entered for is already outside the count.
        $estimatedMonths = [];
        $estimated = [];
        foreach ($estimates as $y => $byCategory) {
            $estimated[$y] = true;

            foreach ($byCategory as $categoryId => $list) {
                $estimatedMonths[$y][$categoryId] = count(array_intersect_key(array_flip($list), $months[$y] ?? []));
            }
        }

        $budgets = [];
        Budget::forUser()->where('year', '<=', $year)->where('amount', '>', 0)
            ->get(['category_id', 'year', 'amount'])
            ->each(function (Budget $budget) use (&$budgets) {
                $budgets[$budget->year][$budget->category_id] = (float) $budget->amount;
            });

        // A year is comparable when it has both halves: a budget and tracking.
        $years = collect(array_keys($months))
            ->filter(fn (int $candidate) => isset($budgets[$candidate]))
            ->sortDesc()->take(self::YEARS)->sort()->values()->all();

        if ($years === []) {
            return ['state' => 'no-history'] + $base;
        }

        $rows = $categories->map(function (Category $category) use ($years, $months, $actuals, $budgets, $estimatedMonths) {
            $cells = [];

            foreach ($years as $y) {
                $share = (count($months[$y]) - ($estimatedMonths[$y][$category->id] ?? 0)) / 12;
                $budget = round(($budgets[$y][$category->id] ?? 0) * $share, 2);
                $actual = round($actuals[$y][$category->id] ?? 0, 2);
                $cells[$y] = $this->cell($budget, $actual);
            }

            $budgeted = array_filter($cells, fn (?object $cell) => $cell !== null && $cell->budget > 0);
            $verdicts = array_unique(array_map(fn (object $cell) => $cell->verdict, $budgeted));

            return (object) [
                'category_id' => $category->id,
                'name' => $category->name,
                'group_name' => $category->group_name,
                'cash_flow' => $category->cash_flow,
                'cells' => $cells,
                'budgeted_years' => count($budgeted),
                // One word for the line's record, once there is a record to speak of.
                'tendency' => count($budgeted) < self::MIN_YEARS_FOR_TENDENCY
                    ? null
                    : (count($verdicts) === 1 ? reset($verdicts) : 'mixed'),
                'average_miss' => $budgeted === [] ? null
                    : round(array_sum(array_map(fn (object $cell) => $cell->diff, $budgeted)) / count($budgeted), 2),
            ];
        });

        $sections = $rows->groupBy(fn (object $row) => $row->cash_flow->value)->map(
            fn (Collection $byFlow) => $byFlow->groupBy('group_name')->map(fn (Collection $group) => [
                'rows' => $group,
                // A group is judged whole, unbudgeted lines included: the group
                // was given a total and this is what it came to.
                'cells' => collect($years)->mapWithKeys(fn (int $y) => [$y => $this->cell(
                    round((float) $group->sum(fn (object $row) => $row->cells[$y]->budget ?? 0), 2),
                    round((float) $group->sum(fn (object $row) => $row->cells[$y]->actual ?? 0), 2),
                )])->all(),
            ])
        );

        $repeats = fn (string $tendency) => $rows
            ->where('tendency', $tendency)
            ->sortByDesc(fn (object $row) => abs($row->average_miss))
            ->take(self::REPEATS)->values();

        return [
            'state' => 'ready',
            'years' => $years,
            'summaries' => collect($years)->mapWithKeys(fn (int $y) => [
                $y => $this->yearSummary($y, $rows, count($months[$y]), isset($estimated[$y])),
            ])->all(),
            'sections' => $sections,
            'over' => $repeats('over'),
            'under' => $repeats('under'),
        ] + $base;
    }

    /** One budget-against-actual comparison; null where there is neither. */
    private function cell(float $budget, float $actual): ?object
    {
        if ($budget <= 0 && $actual == 0.0) {
            return null;
        }

        if ($budget <= 0) {
            return (object) ['budget' => 0.0, 'actual' => $actual, 'diff' => $actual, 'pct' => null, 'verdict' => 'unbudgeted'];
        }

        $diff = round($actual - $budget, 2);
        $pct = $diff / $budget;

        return (object) [
            'budget' => $budget,
            'actual' => $actual,
            'diff' => $diff,
            'pct' => (int) round($pct * 100),
            'verdict' => abs($pct) <= self::TOLERANCE ? 'on' : ($diff > 0 ? 'over' : 'under'),
        ];
    }

    private function yearSummary(int $year, Collection $rows, int $tracked, bool $estimated): array
    {
        $budget = [];
        $actual = [];

        foreach (CashFlow::cases() as $flow) {
            $cells = $rows->where('cash_flow', $flow)->map(fn (object $row) => $row->cells[$year])->filter();
            $budget[$flow->value] = round((float) $cells->sum('budget'), 2);
            $actual[$flow->value] = round((float) $cells->sum('actual'), 2);
        }

        $spending = $rows->where('cash_flow', CashFlow::Expense)->map(fn (object $row) => $row->cells[$year])->filter();
        $lines = $spending->filter(fn (object $cell) => $cell->budget > 0);
        $lineBudget = (float) $lines->sum('budget');

        return [
            'year' => $year,
            'trackedMonths' => $tracked,
            'estimated' => $estimated,
            'budget' => $budget,
            'actual' => $actual,
            'leftPlanned' => BudgetRemaining::of($budget),
            'leftActual' => BudgetRemaining::of($actual),
            'lines' => $lines->count(),
            'onPlan' => $lines->where('verdict', 'on')->count(),
            // Does not cancel: a line over and a line under are two misses.
            'typicalMiss' => $lineBudget > 0
                ? (int) round($lines->sum(fn (object $cell) => abs($cell->diff)) / $lineBudget * 100)
                : null,
            'unbudgeted' => round((float) $spending->where('verdict', 'unbudgeted')->sum('actual'), 2),
        ];
    }
}
