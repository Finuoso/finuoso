<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\PayrollPart;
use App\Models\TrackingEntry;
use App\Support\EstimatedLines;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The "Where to Focus" budget report: which few spending lines account for the
 * overage, and what kind of problem each one is.
 *
 * Three decisions shape every figure here.
 *
 * Lines are ranked by **dollars over**, never by percent. A $40 line at 200% of
 * budget is not where a tight year is going wrong, and a percent ranking puts it
 * first.
 *
 * The budget-to-date is prorated by **months that carry tracking**, not months
 * elapsed — the spend gauge's rule on the Summary report. A year tracked through
 * June and read in August must not weigh six months of spending against eight
 * months of budget, which would hide every overage behind two empty months.
 *
 * A budget is one annual amount, so a "month over" is a month above annual ÷ 12.
 * That makes a lumpy line (an insurance premium paid twice a year) read as over
 * in its paying months and under in the rest; the pattern column exists so the
 * reader can tell that apart from a line that is over every month.
 *
 * Tax marked as coming out of a paycheck is left out and named: it is nobody's
 * habit, and a raise puts it over budget without anything having gone wrong.
 *
 * Amounts are always the tracked dollars for the window. Nothing here takes the
 * Summary report's `report.amount_display` unit: an overage divided by twelve is
 * not a figure anybody acts on.
 */
class BudgetFocusService
{
    /** How many leading lines the concentration sentence speaks for. */
    public const TOP = 3;

    /** Fewer tracked months than this and a pattern is a guess, so none is given. */
    private const MIN_MONTHS_FOR_PATTERN = 3;

    /** Month-to-month spread (standard deviation ÷ mean) under which a line counts as steady. */
    private const STEADY_SPREAD = 0.10;

    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetProjectionService $projection,
        private BudgetByMonth $byMonth,
    ) {}

    /**
     * @return array{
     *   year:int, state:string, trackedMonths:int, inProgress:bool,
     *   over:Collection<int, object>, totalOver:float, totalUnder:float,
     *   concentration:?array{count:int, pct:int},
     *   unbudgeted:Collection<int, object>, unbudgetedTotal:float,
     *   estimated:list<string>, paycheckTax:list<string>
     * }
     */
    public function report(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $monthsElapsed = $this->summary->monthsElapsed($year, $today);

        $categories = $this->summary->ytdComparison($year, $today)
            ->where('cash_flow', CashFlow::Expense);
        [$tax, $categories] = $categories->partition(fn (object $row) => $row->payroll_part === PayrollPart::Tax);

        // categoryId => [month => amount], the selected year's elapsed months only.
        $byCategory = [];
        $monthsSeen = [];
        TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->where('tracking_entries.year', $year)
            ->where('tracking_entries.month', '<=', $monthsElapsed)
            ->get(['tracking_entries.category_id', 'tracking_entries.month', 'tracking_entries.amount'])
            ->each(function ($entry) use (&$byCategory, &$monthsSeen) {
                $byCategory[$entry->category_id][$entry->month] = (float) $entry->amount;
                $monthsSeen[$entry->month] = true;
            });

        $months = array_keys($monthsSeen);
        $tracked = count($months);
        $remaining = 12 - $tracked;
        $inProgress = $year === $today->year && $remaining > 0;

        $base = [
            'year' => $year,
            'trackedMonths' => $tracked,
            'inProgress' => $inProgress,
            'over' => collect(),
            'totalOver' => 0.0,
            'totalUnder' => 0.0,
            'concentration' => null,
            'unbudgeted' => collect(),
            'unbudgetedTotal' => 0.0,
            'estimated' => array_values(array_diff(
                EstimatedLines::names($year, $monthsElapsed, CashFlow::Expense),
                $tax->pluck('name')->all(),
            )),
            // Only the ones that hold a figure this year: naming an empty line
            // would explain an absence nobody noticed.
            'paycheckTax' => $tax->filter(fn (object $row) => $row->annual_budget > 0 || $row->actual_ytd != 0)
                ->pluck('name')->values()->all(),
        ];

        if ($categories->sum('annual_budget') <= 0) {
            return ['state' => 'no-budget'] + $base;
        }

        if ($tracked === 0) {
            return ['state' => 'untracked'] + $base;
        }

        // The year-end figure is BudgetProjectionService's, never worked out
        // here, so this report and the Next-Year Planner cannot disagree.
        $yearEnd = $inProgress ? $this->projection->yearEnd($year, $today)['categories'] : [];

        $budgetMonths = $this->byMonth->forYear($year, $categories->pluck('annual_budget', 'category_id'));

        $over = collect();
        $unbudgeted = collect();
        $totalUnder = 0.0;

        foreach ($categories as $category) {
            $amounts = array_map(fn (int $month) => $byCategory[$category->category_id][$month] ?? 0.0, $months);
            $actual = round(array_sum($amounts), 2);
            $budget = $category->annual_budget;

            if ($budget <= 0) {
                if ($actual > 0) {
                    $unbudgeted->push((object) [
                        'category_id' => $category->category_id,
                        'name' => $category->name,
                        'group_name' => $category->group_name,
                        'actual' => $actual,
                        'months' => count(array_filter($amounts, fn (float $amount) => $amount > 0)),
                    ]);
                }

                continue;
            }

            $expected = round($budgetMonths->over($category->category_id, $months), 2);
            $difference = round($actual - $expected, 2);

            if ($difference <= 0) {
                $totalUnder += -$difference;

                continue;
            }

            $monthsOver = count(array_filter(array_combine($months, $amounts), fn (float $amount, int $month) => $amount > $budgetMonths->month($category->category_id, $month) + 0.005, ARRAY_FILTER_USE_BOTH));
            $leftForYear = round($budget - $actual, 2);

            $over->push((object) [
                'category_id' => $category->category_id,
                'name' => $category->name,
                'group_name' => $category->group_name,
                'annual_budget' => $budget,
                'expected' => $expected,
                'actual' => $actual,
                'over' => $difference,
                'months_over' => $monthsOver,
                'pattern' => $this->pattern($monthsOver, $tracked),
                'steady' => $this->steady($amounts),
                'projected' => $yearEnd[$category->category_id]->expected ?? null,
                // What the remaining months can each carry and still land on the
                // year's budget. Null once the year's whole budget is spent —
                // there is no monthly figure that gets back from there.
                'to_land' => $inProgress && $leftForYear > 0 ? round($leftForYear / $remaining, 2) : null,
                'budget_spent' => $leftForYear <= 0,
            ]);
        }

        $over = $over->sortByDesc('over')->values();
        $totalOver = round((float) $over->sum('over'), 2);
        $over->each(function (object $row) use ($totalOver) {
            $row->share_pct = $totalOver > 0 ? (int) round($row->over / $totalOver * 100) : 0;
        });

        $top = $over->take(self::TOP);

        return [
            'state' => 'ready',
            'over' => $over,
            'totalOver' => $totalOver,
            'totalUnder' => round($totalUnder, 2),
            'concentration' => $totalOver > 0 ? [
                'count' => $top->count(),
                'pct' => (int) round($top->sum('over') / $totalOver * 100),
            ] : null,
            'unbudgeted' => $unbudgeted->sortByDesc('actual')->values(),
            'unbudgetedTotal' => round((float) $unbudgeted->sum('actual'), 2),
        ] + $base;
    }

    /**
     * 'most' — over in more than half the tracked months, a line whose budget
     * and whose spending disagree. 'once' — a single month did it. 'some' — in
     * between. Null while there are too few months to call it.
     */
    private function pattern(int $monthsOver, int $tracked): ?string
    {
        if ($tracked < self::MIN_MONTHS_FOR_PATTERN) {
            return null;
        }

        if ($monthsOver * 2 > $tracked) {
            return 'most';
        }

        return $monthsOver <= 1 ? 'once' : 'some';
    }

    /**
     * Whether the line comes in at about the same figure every month — a bill,
     * where the fix is the budget or the contract rather than a habit. Null
     * under the same too-few-months rule as the pattern.
     *
     * @param  list<float>  $amounts  one per tracked month, zero where nothing was tracked
     */
    private function steady(array $amounts): ?bool
    {
        $count = count($amounts);

        if ($count < self::MIN_MONTHS_FOR_PATTERN) {
            return null;
        }

        $mean = array_sum($amounts) / $count;

        if ($mean <= 0) {
            return null;
        }

        $variance = array_sum(array_map(fn (float $amount) => ($amount - $mean) ** 2, $amounts)) / $count;

        return sqrt($variance) / $mean < self::STEADY_SPREAD;
    }
}
