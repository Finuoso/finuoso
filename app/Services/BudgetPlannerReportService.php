<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\TrackingEntry;
use App\Support\BudgetRemaining;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Next-Year Planner budget report: for the year after the one being read,
 * what each line's own history says it should be, and why.
 *
 * The suggestion is deliberately a **level, not a forecast**. It is the most
 * recent full picture of the line — this year's projected year end, or the
 * latest tracked year — unless that year stands apart from the others, in
 * which case it is their average. It never extrapolates growth: a line that
 * rose 12% is shown as rising and suggested at where it now is, because
 * compounding a trend into a budget is a guess the reader should make on
 * purpose rather than inherit. Every suggestion carries the sentence that
 * says which of those it was.
 *
 * Year-end figures come from BudgetProjectionService and nowhere else. A year
 * with fewer than MIN_MONTHS tracked is too thin to plan from and is skipped
 * in favour of the year before.
 *
 * Amounts are annual throughout; the view prints the monthly figure beside a
 * suggestion, since that is how most budgets are typed.
 */
class BudgetPlannerReportService
{
    /** Tracked months this year needs before its projection is trusted as a basis. */
    public const MIN_MONTHS = 3;

    /** How many earlier tracked years the average looks back over. */
    public const HISTORY_YEARS = 3;

    /** The recent year is an outlier past this multiple of (or below its inverse of) the others' average… */
    private const OUTLIER_RATIO = 1.5;

    /** …and only when the difference is worth a sentence. */
    private const OUTLIER_FLOOR = 100.0;

    /** Past this share over or under its budget, a year counts toward a run. */
    private const RUN_TOLERANCE = 0.05;

    /** Year-on-year change under this reads as flat. */
    private const FLAT_BAND = 0.05;

    /**
     * The flags that make a line "worth a second look" (attentionCount). The
     * estimated-history flag is a caveat on the figure, not a question about
     * the line, so it is not one. Public for the budget review walk-through,
     * which lists the lines this counts.
     */
    public const ATTENTION_FLAGS = ['run-over', 'run-under', 'unbudgeted', 'unused', 'outlier'];

    /** The flags that ask whether a line is still what it was — see attachMakeup(). */
    private const MAKEUP_FLAGS = ['unused', 'outlier'];

    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetReportService $report,
        private BudgetProjectionService $projection,
        private YearNavigationService $years,
        private CategoryMakeup $makeup,
    ) {}

    public function report(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $planYear = $year + 1;

        $projection = $this->projection->yearEnd($year, $today);
        $tracked = $projection['trackedMonths'];
        $complete = $projection['complete'];
        // Whether this year's own figure is solid enough to plan from.
        $currentUsable = $tracked > 0 && ($complete || $tracked >= self::MIN_MONTHS);

        $actuals = $this->report->actualsByCategoryYear();
        $budgets = $this->report->budgetsByCategoryYear(0);
        $pastYears = array_values(array_filter(
            $this->years->yearsWithTracking(),
            fn (int $past) => $past < $year && $past <= $today->year,
        ));
        $historyYears = array_slice(array_reverse($pastYears), 0, self::HISTORY_YEARS);
        $lastYearTracked = in_array($year - 1, $pastYears, true);
        $hasNextBudget = collect($budgets)->contains(fn (array $byYear) => isset($byYear[$planYear]));
        $estimated = $this->estimatedYears();

        $rows = $this->summary->ytdComparison($year, $today)->map(function (object $row) use (
            $year, $planYear, $projection, $complete, $currentUsable, $actuals, $budgets,
            $historyYears, $lastYearTracked, $hasNextBudget, $estimated,
        ) {
            $id = $row->category_id;
            $current = $projection['categories'][$id]->expected ?? null;

            // Most recent first: [year => figure]. This year leads when usable.
            $points = [];
            if ($currentUsable && $current !== null) {
                $points[$year] = $current;
            }
            foreach ($historyYears as $past) {
                if (isset($actuals[$id][$past])) {
                    $points[$past] = $actuals[$id][$past];
                }
            }

            $history = array_intersect_key($points, array_flip($historyYears));
            $last = $lastYearTracked ? ($actuals[$id][$year - 1] ?? null) : null;

            [$suggested, $reason, $outlier] = $this->suggest($points, $row->annual_budget, $year, $complete);

            $flags = [];
            if ($run = $this->run($points, $budgets[$id] ?? [], $year, $row->annual_budget)) {
                $flags[] = $run;
            }
            if ($row->annual_budget <= 0 && $currentUsable && ($current ?? 0) > 0) {
                $flags[] = ['key' => 'unbudgeted', 'label' => "No {$year} budget"];
            }
            // Read off what was tracked, not the projection: last year's
            // remaining months can project a figure onto a line that has in
            // fact gone quiet, and that is the line this flag is for.
            if ($row->annual_budget > 0 && $currentUsable && ($projection['categories'][$id]->actual ?? 0.0) == 0.0) {
                $flags[] = ['key' => 'unused', 'label' => "Budgeted, nothing tracked in {$year}"];
            }
            if ($outlier) {
                $flags[] = ['key' => 'outlier', 'label' => 'Unusual year'];
            }
            if (array_intersect(array_keys($points), $estimated[$id] ?? []) !== []) {
                $flags[] = ['key' => 'estimated', 'label' => 'Includes estimated history'];
            }

            $nextBudget = $hasNextBudget ? ($budgets[$id][$planYear] ?? 0.0) : null;

            $row->current = $current;
            $row->current_low = $projection['categories'][$id]->low ?? null;
            $row->current_high = $projection['categories'][$id]->high ?? null;
            $row->last = $last;
            $row->average = count($history) >= 2 ? round(array_sum($history) / count($history), 2) : null;
            $row->average_years = count($history);
            $row->trend = $this->trend($current, $last, $currentUsable);
            $row->suggested = $suggested;
            $row->reason = $reason;
            $row->flags = $flags;
            $row->next_budget = $nextBudget;
            $row->gap = $nextBudget !== null && $suggested !== null ? round($nextBudget - $suggested, 2) : null;

            return $row;
        });

        $this->attachMakeup($rows, $year, $today);

        $totals = [];
        foreach (CashFlow::cases() as $flow) {
            $side = $rows->where('cash_flow', $flow);
            $totals[$flow->value] = [
                'budget' => round((float) $side->sum('annual_budget'), 2),
                'current' => round((float) $side->sum(fn ($row) => $row->current ?? 0), 2),
                'suggested' => round((float) $side->sum(fn ($row) => $row->suggested ?? 0), 2),
                'next_budget' => round((float) $side->sum(fn ($row) => $row->next_budget ?? 0), 2),
            ];
        }

        $remaining = function (string $column) use ($totals): array {
            $flows = array_map(fn (array $total) => $total[$column], $totals);

            return [
                'amount' => BudgetRemaining::of($flows),
                'tint' => BudgetRemaining::tint(BudgetRemaining::of($flows), BudgetRemaining::budgeted($flows)),
            ];
        };

        return [
            'state' => $rows->isEmpty() ? 'empty' : 'ready',
            'year' => $year,
            'planYear' => $planYear,
            'trackedMonths' => $tracked,
            'complete' => $complete,
            'currentUsable' => $currentUsable,
            'hasHistory' => $currentUsable || $historyYears !== [],
            'historyYears' => $historyYears,
            'lastYearTracked' => $lastYearTracked,
            'hasNextBudget' => $hasNextBudget,
            'sections' => $rows->groupBy(fn ($row) => $row->cash_flow->value)
                ->map(fn ($byFlow) => $byFlow->groupBy('group_name')),
            'totals' => $totals,
            'remaining' => [
                'budget' => $remaining('budget'),
                'suggested' => $remaining('suggested'),
                'next_budget' => $hasNextBudget ? $remaining('next_budget') : null,
            ],
            'attentionCount' => $rows->filter(
                fn ($row) => array_intersect(array_column($row->flags, 'key'), self::ATTENTION_FLAGS) !== []
            )->count(),
        ];
    }

    /**
     * What a questioned line is made of: the items its budget already lists,
     * and the repeating charges its ledger shows.
     *
     * The answer to the limit the projection rule states — tracked totals
     * cannot tell a cancelled gym from a once-a-year December bill. This does
     * not tell them apart either. It puts the merchants and the date each was
     * last charged beside the flag, and the reader, who knows which it is,
     * does the telling. It changes no suggestion and raises no flag. The
     * reading itself is CategoryMakeup, shared with the Category Detail report.
     *
     * Only on the two flags that ask "is this line still what it was": a line
     * running to plan gains nothing from a list of its own bills, and the
     * table is wide enough already. With Accounts off the observer answers
     * nothing and every row carries an empty list, the same as a user with no
     * ledger at all.
     *
     * @param  Collection<int, object>  $rows
     */
    private function attachMakeup($rows, int $year, Carbon $today): void
    {
        $ids = $rows->filter(
            fn ($row) => array_intersect(array_column($row->flags, 'key'), self::MAKEUP_FLAGS) !== []
        )->pluck('category_id')->all();

        $makeup = $this->makeup->forCategories($ids, $year, $today);

        foreach ($rows as $row) {
            $row->recurring = $makeup[$row->category_id]['recurring'] ?? [];
            $row->items = $makeup[$row->category_id]['items'] ?? [];
        }
    }

    /**
     * @param  array<int, float>  $points  most recent first, year => figure
     * @return array{0: ?float, 1: ?string, 2: bool} the figure, its sentence, and whether the recent year was set aside
     */
    private function suggest(array $points, float $budget, int $year, bool $complete): array
    {
        if ($points === []) {
            return $budget > 0
                ? [round($budget), "No tracked history, so carried from the {$year} budget", false]
                : [null, null, false];
        }

        $recentYear = array_key_first($points);
        $recent = $points[$recentYear];
        $others = array_slice($points, 1, null, true);

        if (count($others) >= 2) {
            $mean = array_sum($others) / count($others);
            $apart = abs($recent - $mean) >= self::OUTLIER_FLOOR
                && ($recent > $mean * self::OUTLIER_RATIO || $recent < $mean / self::OUTLIER_RATIO);

            if ($apart && $mean > 0) {
                $span = $this->span(array_keys($others));
                $direction = $recent > $mean ? 'high' : 'low';

                return [round($mean), "{$recentYear} was unusually {$direction}, so the {$span} average", true];
            }
        }

        $reason = match (true) {
            $recentYear !== $year => "{$recentYear} actual, the latest year tracked",
            $complete => "{$year} actual",
            default => "{$year} projected year end",
        };

        return [round($recent), $reason, false];
    }

    /**
     * How many years in a row, counting back from the most recent, the line ran
     * past its budget on the same side. Two or more is a budget that does not
     * describe the line; one is a year.
     *
     * @param  array<int, float>  $points
     * @param  array<int, float>  $budgets  year => budget
     * @return ?array{key: string, label: string}
     */
    private function run(array $points, array $budgets, int $year, float $currentBudget): ?array
    {
        $budgets[$year] = $currentBudget;
        $side = null;
        $count = 0;

        foreach ($points as $pointYear => $actual) {
            $budget = (float) ($budgets[$pointYear] ?? 0);

            if ($budget <= 0) {
                break;
            }

            $this_side = match (true) {
                $actual > $budget * (1 + self::RUN_TOLERANCE) => 'over',
                $actual < $budget * (1 - self::RUN_TOLERANCE) => 'under',
                default => null,
            };

            if ($this_side === null || ($side !== null && $this_side !== $side)) {
                break;
            }

            $side = $this_side;
            $count++;
        }

        return $count >= 2
            ? ['key' => "run-{$side}", 'label' => ucfirst($side)." budget {$count} years running"]
            : null;
    }

    /** @return ?array{direction: string, pct: int} this year against last, when both are known */
    private function trend(?float $current, ?float $last, bool $usable): ?array
    {
        if (! $usable || $current === null || $last === null || $last <= 0) {
            return null;
        }

        $change = ($current - $last) / $last;

        return [
            'direction' => abs($change) < self::FLAT_BAND ? 'flat' : ($change > 0 ? 'up' : 'down'),
            'pct' => (int) round($change * 100),
        ];
    }

    /** @param  list<int>  $years */
    private function span(array $years): string
    {
        return min($years) === max($years) ? (string) min($years) : min($years).'–'.max($years);
    }

    /** @return array<int, list<int>> categoryId => years holding estimated rows */
    private function estimatedYears(): array
    {
        $map = [];

        TrackingEntry::forUser()->where('source', TrackingSource::Estimate)
            ->distinct()->get(['category_id', 'year'])
            ->each(function (TrackingEntry $entry) use (&$map) {
                $map[$entry->category_id][] = $entry->year;
            });

        return $map;
    }
}
