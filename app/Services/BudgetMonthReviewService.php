<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\BudgetRemaining;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Month in Review budget report: one month, set beside three things it can
 * be measured against — a twelfth of the year's budget, the months just before
 * it, and the same month last year.
 *
 * Three yardsticks because each is wrong in a way the others are not. A
 * twelfth of the budget is what the worksheet tints against and is wrong for
 * any bill that does not come monthly. The recent average knows the line's
 * current level and nothing about the calendar. The same month last year knows
 * the calendar and nothing about what has changed since. A month that is far
 * from all three is unusual; a month far from one is usually that yardstick's
 * blind spot, which is why the page shows them together and grades none.
 *
 * A line is called unlike recent months only when it is both well away from
 * their average and outside their span. The second half is what keeps one
 * holiday in July from making August, September and October each "unusual"
 * for not containing a holiday.
 *
 * The recent average is over the TRAILING **tracked** months before this one,
 * reaching back into last year if it has to and never further than a year. An
 * untracked month is skipped rather than averaged in as a zero.
 *
 * A line with no entry in the month counts as zero in the totals, since there
 * is nothing else to count, but it is not a zero the reader entered: it has no
 * difference, is never "unusual", and is named in `missing`. A line marked as
 * paid a few times a year is not named, because most of its months are blank.
 */
class BudgetMonthReviewService
{
    /** How many earlier tracked months the recent average spans. */
    public const TRAILING = 3;

    /** How many lines each list names. */
    private const LISTED = 5;

    /** A line is "unusual" this far from its recent average, in share and in dollars. */
    private const UNUSUAL_SHARE = 0.25;

    private const UNUSUAL_DOLLARS = 25.0;

    public function __construct(private BudgetSummaryService $summary, private BudgetByMonth $byMonth) {}

    public function report(int $year, ?int $month = null, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $categories = $this->summary->ytdComparison($year, $today);

        // year => month => category => amount, for this year and the one before.
        $entries = [];
        TrackingEntry::forUser()->whereIn('year', [$year, $year - 1])
            ->get(['category_id', 'year', 'month', 'amount'])
            ->each(function (TrackingEntry $entry) use (&$entries, $today) {
                if ($entry->month <= $this->summary->monthsElapsed($entry->year, $today)) {
                    $entries[$entry->year][$entry->month][$entry->category_id] = (float) $entry->amount;
                }
            });

        $tracked = array_keys($entries[$year] ?? []);
        sort($tracked);

        $base = [
            'year' => $year, 'month' => null, 'trackedMonths' => $tracked, 'trailing' => [], 'hasLastYear' => false,
            'sections' => collect(), 'totals' => [], 'left' => [], 'budgeted' => false,
            'overBudget' => collect(), 'unusual' => collect(), 'missing' => [], 'underWay' => false,
        ];

        if ($categories->isEmpty()) {
            return ['state' => 'empty'] + $base;
        }

        if ($tracked === []) {
            return ['state' => 'untracked'] + $base;
        }

        // An untracked or absent choice is the latest month there is to review.
        $month = in_array($month, $tracked, true) ? $month : end($tracked);
        $trailing = $this->trailingMonths($entries, $year, $month);
        $hasLastYear = isset($entries[$year - 1][$month]);
        $irregular = Category::forUser()->pluck('irregular', 'id');
        $budgetMonths = $this->byMonth->forYear($year, $categories->pluck('annual_budget', 'category_id'));

        $rows = $categories->map(function (object $row) use ($entries, $year, $month, $trailing, $hasLastYear, $irregular, $budgetMonths) {
            $id = $row->category_id;
            $entered = isset($entries[$year][$month][$id]);
            $actual = $entries[$year][$month][$id] ?? 0.0;
            $budget = round($budgetMonths->month($id, $month), 2);
            $before = array_map(fn (array $at) => $entries[$at[0]][$at[1]][$id] ?? 0.0, $trailing);
            $recent = $before === [] ? null : round(array_sum($before) / count($before), 2);

            return (object) [
                'category_id' => $id,
                'name' => $row->name,
                'group_name' => $row->group_name,
                'cash_flow' => $row->cash_flow,
                'entered' => $entered,
                // Its bills know which months it is silent in; the irregular
                // mark speaks only for a line that has none.
                'missing' => ! $entered && ($budgetMonths->isUneven($id) ? $budget > 0 : ! $irregular[$id]),
                'actual' => round($actual, 2),
                'budget' => $budget,
                'vs_budget' => $entered && $row->annual_budget > 0 ? round($actual - $budget, 2) : null,
                'recent' => $recent,
                'vs_recent' => ! $entered || $recent === null ? null : round($actual - $recent, 2),
                // Inside the span of those months is a level the line has just
                // been at, however far it sits from their average.
                'within_recent' => $before !== [] && $actual >= min($before) && $actual <= max($before),
                'last_year' => $hasLastYear ? round($entries[$year - 1][$month][$id] ?? 0.0, 2) : null,
            ];
        })->filter(fn (object $row) => $row->actual != 0.0 || $row->budget > 0 || $row->recent > 0 || $row->last_year > 0)->values();

        $totals = [];
        foreach (['actual', 'budget', 'recent', 'last_year'] as $column) {
            foreach (CashFlow::cases() as $flow) {
                $totals[$column][$flow->value] = round((float) $rows->where('cash_flow', $flow)->sum($column), 2);
            }
        }

        $spending = $rows->where('cash_flow', CashFlow::Expense);

        return [
            'state' => 'ready',
            'month' => $month,
            'trailing' => $trailing,
            'hasLastYear' => $hasLastYear,
            'missing' => $rows->where('missing', true)->pluck('name')->values()->all(),
            // The reader's current month, whose blanks are mostly bills not due yet.
            'underWay' => $year === $today->year && $month === $today->month,
            'sections' => $rows->groupBy(fn (object $row) => $row->cash_flow->value),
            'totals' => $totals,
            'left' => [
                'actual' => BudgetRemaining::of($totals['actual']),
                'budget' => BudgetRemaining::of($totals['budget']),
                'recent' => $trailing === [] ? null : BudgetRemaining::of($totals['recent']),
                'last_year' => $hasLastYear ? BudgetRemaining::of($totals['last_year']) : null,
            ],
            'budgeted' => BudgetRemaining::budgeted($totals['budget']),
            'overBudget' => $spending->filter(fn (object $row) => $row->vs_budget !== null && $row->vs_budget >= 1)
                ->sortByDesc('vs_budget')->take(self::LISTED)->values(),
            'unusual' => $this->unusual($spending),
        ] + $base;
    }

    /**
     * The tracked months just before this one, newest first, as [year, month].
     *
     * @return list<array{0:int, 1:int}>
     */
    private function trailingMonths(array $entries, int $year, int $month): array
    {
        $found = [];

        for ($back = 1; $back <= 12 && count($found) < self::TRAILING; $back++) {
            $at = Carbon::create($year, $month, 1)->subMonthsNoOverflow($back);

            if (isset($entries[$at->year][$at->month])) {
                $found[] = [$at->year, $at->month];
            }
        }

        return $found;
    }

    /** Spending lines well away from their own recent level, either way. */
    private function unusual(Collection $spending): Collection
    {
        return $spending
            ->filter(fn (object $row) => $row->vs_recent !== null && ! $row->within_recent
                && abs($row->vs_recent) >= max(self::UNUSUAL_DOLLARS, $row->recent * self::UNUSUAL_SHARE))
            ->sortByDesc(fn (object $row) => abs($row->vs_recent))
            ->take(self::LISTED)->values();
    }
}
