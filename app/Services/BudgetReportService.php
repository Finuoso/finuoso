<?php

namespace App\Services;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Enums\PayrollPart;
use App\Enums\ReportCashGaugeView;
use App\Enums\ReportGaugeView;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Assembles the budget report's multi-year page: every figure the per-year
 * table, the stacked group chart, the per-category chart and the summary
 * gauges render. All amounts leave here already scaled to the requested
 * display unit, so the views and chart payloads are unit-agnostic.
 *
 * The scaling rule, stated once: Monthly = value ÷ the months it covers —
 * ÷ 12 for every budget figure, and for actuals ÷ the months that year holds an
 * entry in, past or current. One divisor per year, so subtotals and Net still
 * add up. Savings *rates* are ratios and never scale.
 */
class BudgetReportService
{
    /** Stacked chart color slots: 1..MAX_SLOTS; past that, groups fold into "Other". */
    private const MAX_SLOTS = 8;

    /** Same fold, one level down: an expanded group's own categories. */
    private const CATEGORY_MAX_SLOTS = 7;

    public function __construct(
        private BudgetSummaryService $summary,
        private YearNavigationService $years,
        private BudgetByMonth $byMonth,
    ) {}

    /**
     * The multi-year page, read from $year's vantage point: past columns stop
     * below it, the budget/actual pair speaks for it, and the movers compare it
     * with the year before. Two sections make no comparison — Totals by Year and
     * the savings-rate trend simply list every tracked year — so those stay
     * anchored to the calendar, which is why both anchors live here. Tracked
     * years after the calendar year are still ignored throughout: a stray future
     * entry would otherwise grow every chart's axis.
     */
    public function multiYear(int $year, BudgetAmountDisplay $display, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $calendarYear = $today->year;
        // 12 for a past year, 0 for a future one — so a past vantage's "YTD"
        // figures are that year's whole total with no extra proration here.
        $monthsElapsed = $this->summary->monthsElapsed($year, $today);
        $monthsTracked = count($this->summary->trackedMonths($year, $today));
        $monthCounts = $this->monthCounts($calendarYear);

        $trackedYears = array_values(array_filter(
            $this->years->yearsWithTracking(),
            fn (int $tracked) => $tracked <= $calendarYear,
        ));
        $pastYears = array_values(array_filter($trackedYears, fn (int $tracked) => $tracked < $year));

        $actuals = $this->actualsByCategoryYear();
        $budgets = $this->budgetsByCategoryYear($year);
        $nextBudgetYear = $this->nextBudgetYear($year);

        // Every past column divides by its own tracked months, whether it is a
        // half-tracked 2024 or, from a future vantage, the year in progress.
        // Identity in Annual display.
        $scalePast = fn (float $value, int $py): float => $this->scaleWindow($value, $monthCounts[$py] ?? 0, $display);

        $rows = $this->summary->ytdComparison($year, $today)
            ->map(function ($row) use ($display, $actuals, $budgets, $nextBudgetYear, $pastYears, $monthsTracked, $scalePast) {
                $byYear = [];
                foreach ($pastYears as $py) {
                    if (isset($actuals[$row->category_id][$py])) {
                        $byYear[$py] = $scalePast($actuals[$row->category_id][$py], $py);
                    }
                }

                $row->actuals = $byYear;
                $row->current_budget = $this->scaleFullYear($row->annual_budget, $display);
                $row->current_actual = $this->scaleWindow($row->actual_ytd, $monthsTracked, $display);
                $row->next_budget = $nextBudgetYear !== null && isset($budgets[$row->category_id][$nextBudgetYear])
                    ? $this->scaleFullYear($budgets[$row->category_id][$nextBudgetYear], $display)
                    : null;

                return $row;
            });

        $sections = $rows->groupBy(fn ($row) => $row->cash_flow->value)
            ->map(fn ($byFlow) => $byFlow->groupBy('group_name'));

        return [
            'pastYears' => $pastYears,
            'calendarYear' => $calendarYear,
            'monthsElapsed' => $monthsElapsed,
            'monthsTracked' => $monthsTracked,
            'monthCounts' => $monthCounts,
            // The month in progress, once it holds an entry: it counts as a full
            // month in every average above, so the page has to be able to say so.
            'openMonth' => in_array($today->month, $this->summary->trackedMonths($calendarYear, $today), true)
                ? $today->format('F Y')
                : null,
            'nextBudgetYear' => $nextBudgetYear,
            'sections' => $sections,
            'net' => $this->net($rows, $pastYears, $nextBudgetYear !== null),
            'stacked' => $this->stacked($trackedYears, $monthCounts, $display),
            'categoryChart' => [
                'categories' => $rows->mapWithKeys(fn ($row) => [$row->category_id => [
                    'name' => $row->name,
                    'actuals' => $row->actuals,
                    'currentBudget' => $row->current_budget,
                    'currentActual' => $row->current_actual,
                    'nextBudget' => $row->next_budget,
                ]])->all(),
            ],
            'topMovers' => $this->topMovers($year, $monthsElapsed, $display),
            'moverMonths' => count($this->monthsTrackedInBoth($year, $monthsElapsed)),
            'savingsRate' => $this->savingsRate($trackedYears),
        ];
    }

    /**
     * Year-selector-scoped summary: the two gauges and the monthly over/under
     * deltas. Members are null when they would otherwise claim knowledge the
     * data does not hold — a future year, an untracked year, a gauge with no
     * budget to reference (the em-dash convention, applied to cards).
     *
     * Nothing here takes the page-wide `report.amount_display` unit, which is why
     * this method does not receive it. Each gauge carries *all* of its views
     * (App\Enums\ReportGaugeView, App\Enums\ReportCashGaugeView) so the card's own
     * header select swaps between them in the browser without a reload, and the
     * monthly deltas are per-month whatever anything else on the page says. See
     * the report's card-select rule in docs/budget-planner-rules.md.
     */
    public function summary(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $monthsElapsed = $this->summary->monthsElapsed($year, $today);
        $rows = $this->summary->ytdComparison($year, $today);

        $tracked = $rows->sum(fn ($row) => abs($row->actual_ytd)) > 0
            || TrackingEntry::forUser()->where('year', $year)->where('month', '<=', $monthsElapsed)->exists();
        $usable = $monthsElapsed > 0 && $tracked;

        $expense = $rows->where('cash_flow', CashFlow::Expense);
        $income = $rows->where('cash_flow', CashFlow::Income);
        $variance = config('finuoso.budget_variance');

        $expenseByMonth = $this->expenseTotalsByMonth($year, $monthsElapsed);
        $expenseActual = (float) $expense->sum('actual_ytd');
        $expenseBudget = (float) $expense->sum('annual_budget');
        $monthsWithData = $expenseByMonth->count();

        $budgetMonths = $this->byMonth->forYear($year, $rows->pluck('annual_budget', 'category_id'));
        // What the spending lines were given for the months that hold spending.
        $dataMonths = $expenseByMonth->keys()->map(fn ($month) => (int) $month)->all();
        $budgetWithData = (float) $expense->sum(fn ($row) => $budgetMonths->over($row->category_id, $dataMonths));

        // Finished months with no spending tracked. The whole-year dial reads
        // "left for 2026" as money not spent, which is only true when every
        // month behind the reader is in it: three tracked months in December
        // said $30,354 was left. With one missing, the budget it is measured
        // against covers the tracked months alone. The month under way is
        // never missing, only unfinished.
        $finished = $year < $today->year ? 12 : max(0, $monthsElapsed - 1);
        $missing = $finished - $expenseByMonth->keys()->filter(fn ($month) => (int) $month <= $finished)->count();

        // Months with data, not months elapsed: a year tracked through June and
        // read in August must not weigh six months of spending against eight
        // months of budget. The gate follows the same measure, which also drops
        // the needle-pinned-at-zero gauge an income-only year used to draw.
        $spendGauge = $monthsWithData > 0 && $expenseBudget > 0 ? [
            'views' => [
                ReportGaugeView::AnnualTotal->value => [
                    'value' => round($expenseActual, 2),
                    'reference' => round($missing > 0 ? $budgetWithData : $expenseBudget, 2),
                ],
                ReportGaugeView::MonthlyAverage->value => [
                    'value' => round($expenseActual / $monthsWithData, 2),
                    'reference' => round($budgetWithData / $monthsWithData, 2),
                ],
            ],
            'monthsWithData' => $monthsWithData,
            'missingMonths' => $missing,
            'annualBudget' => round($expenseBudget, 2),
            'warnPct' => (int) $variance['warn_pct'],
            'alertPct' => (int) $variance['alert_pct'],
        ] : null;

        // The plan covers the months that hold an entry, like the dashboard's.
        // Weighed by *elapsed* months, three tracked months of a finished year
        // were set against a plan for all twelve. Both sides of each view divide
        // by the same number, so the needle lands in the same place either way
        // and only its unit changes.
        $netActual = (float) $income->sum('actual_ytd') - (float) $expense->sum('actual_ytd');
        $trackedMonths = $this->summary->trackedMonths($year, $today);
        $monthsTracked = count($trackedMonths);
        $trackedRows = $this->summary->overMonths($rows, $budgetMonths, $trackedMonths);
        $netExpected = (float) $trackedRows->where('cash_flow', CashFlow::Income)->sum('expected_ytd')
            - (float) $trackedRows->where('cash_flow', CashFlow::Expense)->sum('expected_ytd');

        $cashGauge = $usable ? [
            // $usable means an entry exists, so $monthsTracked is never 0 here.
            'trackedViews' => [
                ReportCashGaugeView::YearToDate->value => [
                    'value' => round($netActual, 2),
                    'reference' => round($netExpected, 2),
                ],
                ReportCashGaugeView::MonthlyAverage->value => [
                    'value' => round($netActual / $monthsTracked, 2),
                    'reference' => round($netExpected / $monthsTracked, 2),
                ],
            ],
            'monthsTracked' => $monthsTracked,
        ] : null;

        return [
            'year' => $year,
            'monthsElapsed' => $monthsElapsed,
            'monthsTracked' => $monthsTracked,
            'spendGauge' => $spendGauge,
            'cashGauge' => $cashGauge,
            'monthly' => $this->monthlyDeltas($expenseByMonth, $monthsElapsed, $budgetMonths->total($expense->pluck('category_id'))),
        ];
    }

    /** @return array<int, array<int, float>> categoryId => [year => tracked total] */
    public function actualsByCategoryYear(): array
    {
        $matrix = [];

        TrackingEntry::forUser()
            ->groupBy('category_id', 'year')
            ->selectRaw('category_id, year, SUM(amount) as total')
            ->get()
            ->each(function ($row) use (&$matrix) {
                $matrix[$row->category_id][$row->year] = (float) $row->total;
            });

        return $matrix;
    }

    /** @return array<int, array<int, float>> categoryId => [year => budget amount], years >= $fromYear */
    public function budgetsByCategoryYear(int $fromYear): array
    {
        $matrix = [];

        Budget::forUser()->where('year', '>=', $fromYear)
            ->get(['category_id', 'year', 'amount'])
            ->each(function (Budget $budget) use (&$matrix) {
                $matrix[$budget->category_id][$budget->year] = (float) $budget->amount;
            });

        return $matrix;
    }

    /** Earliest budget year strictly after $year, or null when none exists. */
    public function nextBudgetYear(int $year): ?int
    {
        return Budget::forUser()->where('year', '>', $year)->min('year');
    }

    /**
     * How many months each year up to $throughYear holds an entry in. Not capped
     * at today, because the totals it divides are not either: an average has to
     * cover the months its own total does.
     *
     * @return array<int, int> year => months
     */
    private function monthCounts(int $throughYear): array
    {
        return TrackingEntry::forUser()->where('year', '<=', $throughYear)
            ->groupBy('year')
            ->selectRaw('year, COUNT(DISTINCT month) as months')
            ->pluck('months', 'year')
            ->map(fn ($months) => (int) $months)->all();
    }

    /**
     * The months, up to $monthsElapsed, that hold an entry in $year and in the
     * year before it.
     *
     * @return list<int>
     */
    private function monthsTrackedInBoth(int $year, int $monthsElapsed): array
    {
        $months = TrackingEntry::forUser()->whereIn('year', [$year, $year - 1])
            ->where('month', '<=', $monthsElapsed)
            ->distinct()->get(['year', 'month'])
            ->groupBy('year')
            ->map(fn (Collection $entries) => $entries->pluck('month')->map(fn ($month) => (int) $month)->all());

        return array_values(array_intersect($months->get($year, []), $months->get($year - 1, [])));
    }

    /**
     * Expense categories with the biggest tracked change against the same
     * months of the year before $year, over the months **both** years tracked:
     * three tracked months against twelve is a drop nobody made. An empty
     * collection when no month is in both — a first year has nothing to move
     * from — and when $year is still ahead of the calendar, which arrives here
     * as no months.
     *
     * @return Collection<int, object{category_id:int, name:string, current:float, prior:float, change:float}>
     */
    public function topMovers(int $year, int $monthsElapsed, BudgetAmountDisplay $display, int $limit = 5): Collection
    {
        $months = $this->monthsTrackedInBoth($year, $monthsElapsed);

        if ($months === []) {
            return collect();
        }

        $rows = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->whereIn('tracking_entries.year', [$year, $year - 1])
            ->whereIn('tracking_entries.month', $months)
            ->groupBy('tracking_entries.category_id', 'tracking_entries.year', 'categories.name')
            ->selectRaw('tracking_entries.category_id, tracking_entries.year, categories.name, SUM(tracking_entries.amount) as total')
            ->get();

        $prior = $rows->where('year', $year - 1);

        if ($prior->isEmpty()) {
            return collect();
        }

        return $rows->groupBy('category_id')
            ->map(function (Collection $byYear) use ($year, $months, $display) {
                $first = $byYear->first();
                $current = (float) ($byYear->firstWhere('year', $year)->total ?? 0);
                $priorTotal = (float) ($byYear->firstWhere('year', $year - 1)->total ?? 0);

                return (object) [
                    'category_id' => $first->category_id,
                    'name' => $first->name,
                    'current' => $this->scaleWindow($current, count($months), $display),
                    'prior' => $this->scaleWindow($priorTotal, count($months), $display),
                    'change' => $this->scaleWindow($current - $priorTotal, count($months), $display),
                ];
            })
            ->sortByDesc(fn ($mover) => abs($mover->change))
            ->take($limit)
            ->values();
    }

    /**
     * Per-year (income − expense) ÷ income across the tracked years. Null for
     * a year whose income is zero or negative — a rate against no income is
     * not a number. Ratios never scale with the display unit.
     *
     * `afterTax` is the same money saved as a share of income once the lines
     * marked as paycheck tax are taken off it (App\Enums\SavingsRateBasis).
     * Null when no tracked year holds one, since the two would be the same.
     *
     * @param  list<int>  $trackedYears
     * @return array{years: list<int>, rates: list<float|null>, afterTax: list<float|null>|null}
     */
    public function savingsRate(array $trackedYears): array
    {
        $totals = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->groupBy('tracking_entries.year', 'categories.cash_flow')
            ->selectRaw('tracking_entries.year, categories.cash_flow, SUM(tracking_entries.amount) as total')
            ->get()
            ->groupBy('year');

        $taxes = TrackingEntry::forUser()
            ->whereIn('year', $trackedYears)
            ->whereIn('category_id', Category::forUser()->where('payroll_part', PayrollPart::Tax)->select('id'))
            ->groupBy('year')
            ->selectRaw('year, SUM(amount) as total')
            ->pluck('total', 'year')
            ->map(fn ($total) => round((float) $total, 2))
            ->filter();

        $rates = [];
        $afterTax = [];
        foreach ($trackedYears as $year) {
            // Joined rows come back through TrackingEntry, which carries no
            // cash_flow cast — compare the enum's backing value, loosely.
            $byFlow = $totals->get($year, collect());
            $income = (float) ($byFlow->firstWhere('cash_flow', CashFlow::Income->value)->total ?? 0);
            $expense = (float) ($byFlow->firstWhere('cash_flow', CashFlow::Expense->value)->total ?? 0);
            $rates[] = $income > 0 ? round(($income - $expense) / $income, 4) : null;
            $kept = $income - (float) ($taxes[$year] ?? 0);
            $afterTax[] = $kept > 0 ? round(($income - $expense) / $kept, 4) : null;
        }

        return ['years' => $trackedYears, 'rates' => $rates, 'afterTax' => $taxes->isEmpty() ? null : $afterTax];
    }

    /**
     * The Net row the table's tfoot renders: income − expense, transfers
     * excluded — the same exclusion the old report's surplus row made.
     *
     * @param  Collection<int, object>  $rows
     * @param  list<int>  $pastYears
     */
    private function net(Collection $rows, array $pastYears, bool $hasNextBudget): array
    {
        $income = $rows->where('cash_flow', CashFlow::Income);
        $expense = $rows->where('cash_flow', CashFlow::Expense);
        $sumYear = function (Collection $side, int $year): float {
            return (float) $side->sum(fn ($row) => $row->actuals[$year] ?? 0);
        };

        $byYear = [];
        foreach ($pastYears as $year) {
            $byYear[$year] = round($sumYear($income, $year) - $sumYear($expense, $year), 2);
        }

        return [
            'byYear' => $byYear,
            'currentBudget' => round((float) $income->sum('current_budget') - (float) $expense->sum('current_budget'), 2),
            'currentActual' => round((float) $income->sum('current_actual') - (float) $expense->sum('current_actual'), 2),
            'nextBudget' => $hasNextBudget
                ? round(
                    (float) $income->sum(fn ($row) => $row->next_budget ?? 0)
                    - (float) $expense->sum(fn ($row) => $row->next_budget ?? 0),
                    2,
                )
                : null,
        ];
    }

    /**
     * The stacked chart's payload: per cash-flow section, each category
     * group's total per tracked year, plus (per group) its member categories'
     * totals so the front end can expand one group into its categories
     * without a round trip. Slots 1..8 are assigned by descending all-years
     * total (name tie-break) so a group keeps its color across renders; with
     * more than 8 groups the tail folds into "Other" on slot 8 — that folded
     * "Other" carries no categories, since it is not a real group and stays
     * un-expandable. The same fold, one level down, caps a single group's own
     * categories at 7 (top 6 + its own "Other").
     *
     * Calendar-anchored whichever year the report is being read from: it lists
     * every tracked year rather than comparing two, each divided by its own
     * tracked months in Monthly display.
     *
     * @param  list<int>  $trackedYears
     * @param  array<int, int>  $monthCounts  from monthCounts()
     */
    private function stacked(array $trackedYears, array $monthCounts, BudgetAmountDisplay $display): array
    {
        $rows = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->whereIn('tracking_entries.year', $trackedYears)
            ->groupBy('tracking_entries.year', 'categories.cash_flow', 'categories.group_name', 'categories.id', 'categories.name')
            ->selectRaw('tracking_entries.year, categories.cash_flow, categories.group_name, categories.id as category_id, categories.name as category_name, SUM(tracking_entries.amount) as total')
            ->get();

        $scale = fn (float $value, int $year): float => $this->scaleWindow($value, $monthCounts[$year] ?? 0, $display);

        $sections = [];
        foreach (CashFlow::cases() as $flow) {
            // Uncast joined rows again — filter on the enum's backing value.
            $groups = $rows->where('cash_flow', $flow->value)
                ->groupBy('group_name')
                ->map(function (Collection $groupRows, string $groupName) use ($scale) {
                    $categories = $this->sortAndFold(
                        $groupRows->groupBy('category_id')->map(function (Collection $byYear) use ($scale) {
                            $values = [];
                            foreach ($byYear as $row) {
                                $values[$row->year] = $scale((float) $row->total, $row->year);
                            }

                            return ['name' => $byYear->first()->category_name, 'values' => $values, 'total' => array_sum($values)];
                        })->values(),
                        self::CATEGORY_MAX_SLOTS,
                    );

                    // The group's own total is the sum of its (already scaled)
                    // categories, so the two never drift apart by construction.
                    $values = [];
                    foreach ($categories as $category) {
                        foreach ($category['values'] as $year => $value) {
                            $values[$year] = round(($values[$year] ?? 0) + $value, 2);
                        }
                    }

                    return [
                        'name' => $groupName,
                        'values' => $values,
                        'total' => array_sum($values),
                        'categories' => $categories->map(fn (array $c) => ['name' => $c['name'], 'values' => $c['values']])->all(),
                    ];
                })
                ->values();

            $groups = $this->sortAndFold($groups, self::MAX_SLOTS);

            $sections[$flow->value] = [
                'heading' => $flow->sectionHeading(),
                'groups' => $groups->values()->map(fn (array $group, int $index) => [
                    'name' => $group['name'],
                    'slot' => $index + 1,
                    'values' => $group['values'],
                    'categories' => $group['categories'] ?? [],
                ])->all(),
            ];
        }

        return ['years' => $trackedYears, 'sections' => $sections];
    }

    /**
     * Sorts items (each `['name' => ..., 'values' => year=>amount, 'total' =>
     * ...]`) by descending total (name tie-break) and, past $maxSlots, sums
     * the tail into one synthetic "Other" row — the one fold rule `stacked()`
     * applies twice, once to groups and once to a group's own categories. The
     * synthetic row carries no `categories` key, which is what keeps it
     * un-expandable at either level.
     *
     * @param  Collection<int, array{name: string, values: array<int, float>, total: float}>  $items
     * @return Collection<int, array{name: string, values: array<int, float>, total: float}>
     */
    private function sortAndFold(Collection $items, int $maxSlots): Collection
    {
        $sorted = $items->sortBy([['total', 'desc'], ['name', 'asc']])->values();

        if ($sorted->count() <= $maxSlots) {
            return $sorted;
        }

        $kept = $sorted->take($maxSlots - 1);
        $other = ['name' => 'Other', 'values' => [], 'total' => 0.0];
        foreach ($sorted->slice($maxSlots - 1) as $folded) {
            foreach ($folded['values'] as $year => $value) {
                $other['values'][$year] = round(($other['values'][$year] ?? 0) + $value, 2);
            }
        }
        $other['total'] = array_sum($other['values']);

        return $kept->push($other);
    }

    /**
     * Expense totals for the months that actually carry entries, capped at the
     * year's elapsed months. Two members read it and both need the same measure:
     * the over/under chart draws a bar only for a month in here, and the spend
     * gauge divides by how many there are.
     *
     * @return Collection<int, float> month => total
     */
    private function expenseTotalsByMonth(int $year, int $monthsElapsed): Collection
    {
        if ($monthsElapsed < 1) {
            return collect();
        }

        return TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->where('tracking_entries.year', $year)
            ->where('tracking_entries.month', '<=', $monthsElapsed)
            ->groupBy('tracking_entries.month')
            ->selectRaw('tracking_entries.month, SUM(tracking_entries.amount) as total')
            ->pluck('total', 'month')
            ->map(fn ($total) => (float) $total);
    }

    /**
     * Monthly expense actual-vs-budget deltas for the summary's over/under
     * chart. Always per-month regardless of the display unit — ×12'ing a
     * monthly delta would be dishonest, so this member ignores scaling.
     * A month with no expense entries is null: not tracked, not "spent
     * nothing".
     *
     * @param  Collection<int, float>  $byMonth  from expenseTotalsByMonth()
     * @param  array<int, float>  $budgets  1..12 => the month's spending budget
     */
    private function monthlyDeltas(Collection $byMonth, int $monthsElapsed, array $budgets): ?array
    {
        if ($monthsElapsed < 1 || array_sum($budgets) <= 0) {
            return null;
        }

        // A budget with zero tracked months would draw an empty chart; the
        // card's "needs some tracked months" copy says more.
        if ($byMonth->isEmpty()) {
            return null;
        }

        $actuals = [];
        for ($month = 1; $month <= 12; $month++) {
            $actuals[$month] = $byMonth->has($month) ? (float) $byMonth[$month] : null;
        }

        return [
            'budgets' => array_map(fn (float $amount) => round($amount, 2), $budgets),
            'actuals' => $actuals,
            'monthsElapsed' => $monthsElapsed,
        ];
    }

    private function scaleFullYear(float $value, BudgetAmountDisplay $display): float
    {
        return $display === BudgetAmountDisplay::Monthly ? round($value / 12, 2) : $value;
    }

    private function scaleWindow(float $value, int $months, BudgetAmountDisplay $display): float
    {
        if ($display !== BudgetAmountDisplay::Monthly) {
            return $value;
        }

        return $months > 0 ? round($value / $months, 2) : 0.0;
    }
}
