<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Category Detail report: one budget line, month by month against its
 * budget, beside its own history, what it is made of and who it was paid to.
 *
 * Every other report reads the whole budget and names lines; this is where a
 * named line is read. That is why it is the over-budget nudge's destination
 * when the nudge names one category, and why Where to Focus links each of its
 * rows here.
 *
 * Nothing is worked out twice. The month tint is BudgetVarianceService's — the
 * same cells the worksheet paints and the nudge counts — and the year end is
 * BudgetProjectionService's. What is computed here follows the Where to Focus
 * rule exactly, so a line reads the same on both pages:
 *
 * - a month's share is annual ÷ 12, and a month is over above it;
 * - the budget-to-date is that share times the **months carrying tracking** —
 *   counted across the line's own cash-flow section, which for spending is
 *   Focus's own count — never months elapsed;
 * - a tracked month with no entry for this line spent nothing in it, and a
 *   month nobody has tracked is unknown and stays blank.
 *
 * Amounts are always the tracked dollars. The report takes no display unit.
 */
class BudgetCategoryReportService
{
    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetReportService $report,
        private BudgetProjectionService $projection,
        private BudgetVarianceService $variance,
        private BudgetByMonth $byMonth,
        private YearNavigationService $years,
        private CategoryMakeup $makeup,
        private CategoryPayeeSummary $payees,
    ) {}

    /**
     * The category a request names when it names one of the reader's own, else
     * the busiest spending line — never a 404, since an id from a deleted
     * category or another account's bookmark should still land on a report.
     *
     * Busiest is the Summary's own measure for its first Category by Year card:
     * every tracked year's total plus this year's to date.
     */
    public function resolveCategory(?int $requested, int $year, ?Carbon $today = null): ?Category
    {
        $categories = Category::forUser()->ordered()->get();

        if ($requested !== null && ($match = $categories->firstWhere('id', $requested))) {
            return $match;
        }

        $ranked = $this->rankedIds($categories, $year, $today);

        return $categories->firstWhere('id', $ranked[0] ?? null) ?? $categories->first();
    }

    /**
     * Spending lines, busiest first.
     *
     * @param  Collection<int, Category>  $categories
     * @return list<int>
     */
    public function rankedIds(Collection $categories, int $year, ?Carbon $today = null): array
    {
        $calendarYear = ($today ?? UserClock::today())->year;
        $actuals = $this->report->actualsByCategoryYear();
        $current = $this->summary->ytdComparison($year, $today)->keyBy('category_id');

        return $categories
            ->filter(fn (Category $category) => $category->cash_flow === CashFlow::Expense)
            ->sortByDesc(function (Category $category) use ($actuals, $current, $year, $calendarYear) {
                $past = collect($actuals[$category->id] ?? [])
                    ->filter(fn (float $total, int $at) => $at < $year && $at <= $calendarYear)
                    ->sum();

                return $past + abs($current->get($category->id)?->actual_ytd ?? 0.0);
            })
            ->pluck('id')->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function report(int $year, Category $category, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $elapsed = $this->summary->monthsElapsed($year, $today);
        $flow = $category->cash_flow;

        $line = $this->summary->ytdComparison($year, $today)->firstWhere('category_id', $category->id);
        $budget = (float) ($line->annual_budget ?? 0.0);
        $budgetMonths = $this->byMonth->forYear($year, [$category->id => $budget]);

        // The months that carry tracking in this line's own section, elapsed
        // months only — the Where to Focus count for a spending line.
        $trackedMonths = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', $flow)
            ->where('tracking_entries.year', $year)
            ->where('tracking_entries.month', '<=', $elapsed)
            ->distinct()->orderBy('tracking_entries.month')
            ->pluck('tracking_entries.month')->map(fn ($month) => (int) $month)->all();

        $entries = TrackingEntry::forUser()
            ->where('category_id', $category->id)->where('year', $year)
            ->get()->keyBy(fn (TrackingEntry $entry) => $entry->category_id.'_'.$entry->month);

        // The tint comes from the service that paints the worksheet and feeds
        // the nudge, so a red month here is a red cell there.
        $states = $this->variance->cellStates(collect([$category]), $entries, $budgetMonths);

        $months = [];
        $cumActual = 0.0;
        $cumBudget = 0.0;
        $monthsOff = 0;
        foreach (range(1, 12) as $month) {
            $share = $budgetMonths->month($category->id, $month);
            $tracked = in_array($month, $trackedMonths, true);
            $entry = $entries->get($category->id.'_'.$month);
            $actual = $tracked ? round((float) ($entry->amount ?? 0), 2) : null;

            if ($tracked) {
                $cumActual += $actual;
                $cumBudget += $share;
            }

            $diff = $actual !== null && $budget > 0 ? round($actual - $share, 2) : null;
            // Off in the direction that costs: spending above its share, income
            // or a transfer to savings below it — CashFlow's one definition,
            // which is also the worksheet's.
            $unfavorable = $diff !== null && abs($diff) >= 0.005
                && ($flow->unfavorableWhenOver() ? $diff > 0 : $diff < 0);
            if ($unfavorable) {
                $monthsOff++;
            }

            $months[] = (object) [
                'month' => $month,
                'tracked' => $tracked,
                'entered' => $entry !== null,
                'budget' => $budget > 0 ? round($share, 2) : null,
                'actual' => $actual,
                'diff' => $diff,
                'unfavorable' => $unfavorable,
                'level' => $states[$category->id.'_'.$month]['level'] ?? null,
                'hint' => $states[$category->id.'_'.$month]['hint'] ?? null,
                'cum_actual' => $tracked ? round($cumActual, 2) : null,
                'cum_budget' => $tracked && $budget > 0 ? round($cumBudget, 2) : null,
            ];
        }

        // Which months carried the line: each month's share of its heaviest,
        // the Seasonality report's shading rule applied to one row. A credit
        // or an empty month carries nothing, and an untracked one is unknown.
        $peak = max([0.0, ...array_map(fn (object $row) => (float) ($row->actual ?? 0), $months)]);
        foreach ($months as $row) {
            $row->weight = $row->actual !== null && $row->actual > 0 && $peak > 0
                ? round($row->actual / $peak, 2) : 0.0;
        }

        $tracked = count($trackedMonths);
        $remaining = 12 - $tracked;
        $inProgress = $year === $today->year && $remaining > 0;
        $actual = round($cumActual, 2);
        $expected = round($budgetMonths->over($category->id, $trackedMonths), 2);
        $difference = $budget > 0 ? round($actual - $expected, 2) : null;
        $leftForYear = round($budget - $actual, 2);

        $projected = $inProgress
            ? ($this->projection->yearEnd($year, $today)['categories'][$category->id] ?? null)
            : null;

        $makeup = $this->makeup->forCategories([$category->id], $year, $today)[$category->id];

        return [
            'year' => $year,
            'state' => $tracked === 0 ? 'untracked' : 'ready',
            'category' => $category,
            'flow' => $flow,
            'budget' => $budget,
            // One figure for every month, or null where its bills make them differ.
            'share' => $budgetMonths->isUneven($category->id) ? null : round($budget / 12, 2),
            'months' => $months,
            'trackedMonths' => $tracked,
            'inProgress' => $inProgress,
            'actual' => $actual,
            'expected' => $expected,
            'difference' => $difference,
            // Whether the year so far is off in the costly direction.
            'unfavorable' => $difference !== null
                && ($flow->unfavorableWhenOver() ? $difference > 0.005 : $difference < -0.005),
            // Months past their share in the costly direction.
            'monthsOff' => $monthsOff,
            'projected' => $projected?->expected,
            'projectedLow' => $projected?->low,
            'projectedHigh' => $projected?->high,
            // What each remaining month can carry and still land on budget —
            // spending only, and null once the year's budget is already spent.
            'toLand' => $inProgress && $budget > 0 && $flow === CashFlow::Expense && $leftForYear > 0
                ? round($leftForYear / $remaining, 2) : null,
            'budgetSpent' => $budget > 0 && $flow === CashFlow::Expense && $leftForYear <= 0,
            'history' => $this->history($year, $category, $budget, (float) ($line->actual_ytd ?? 0.0), $today),
            'items' => $makeup['items'],
            'recurring' => $makeup['recurring'],
            'payees' => $this->payees->forYear($category, $year),
        ];
    }

    /**
     * The line's Category by Year chart entry, in the shape budget-report.js's
     * buildSlots() reads. Built the way BudgetReportService::multiYear() builds
     * each entry of its `categoryChart` in the Annual unit — a test pins that the
     * two agree, since this page has no View menu and the Summary does.
     *
     * @return array<string, mixed>
     */
    private function history(int $year, Category $category, float $budget, float $actualYtd, Carbon $today): array
    {
        $calendarYear = $today->year;
        $pastYears = array_values(array_filter(
            $this->years->yearsWithTracking(),
            fn (int $tracked) => $tracked < $year && $tracked <= $calendarYear,
        ));

        $actuals = $this->report->actualsByCategoryYear()[$category->id] ?? [];
        $nextBudgetYear = $this->report->nextBudgetYear($year);
        $nextBudget = $nextBudgetYear !== null
            ? ($this->report->budgetsByCategoryYear($nextBudgetYear)[$category->id][$nextBudgetYear] ?? null)
            : null;
        $byYear = [];
        foreach ($pastYears as $past) {
            if (isset($actuals[$past])) {
                $byYear[$past] = $actuals[$past];
            }
        }

        return [
            'year' => $year,
            'calendarYear' => $calendarYear,
            'nextBudgetYear' => $nextBudgetYear,
            'pastYears' => $pastYears,
            'categories' => [
                $category->id => [
                    'name' => $category->name,
                    'actuals' => $byYear,
                    'currentBudget' => $budget,
                    'currentActual' => $actualYtd,
                    'nextBudget' => $nextBudget,
                ],
            ],
        ];
    }
}
