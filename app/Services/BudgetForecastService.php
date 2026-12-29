<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Support\BudgetRemaining;
use App\Support\EstimatedLines;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Year-End Forecast budget report: where the year lands, and how much is
 * left over when it does.
 *
 * "Left over" is the planner's own Budget Remaining arithmetic — in, less out,
 * less transfers (App\Support\BudgetRemaining) — applied to projected figures
 * instead of budgeted ones. Transfers are subtracted because money already
 * sent to savings is not spare; what this report calls the extra is what the
 * year ends with that no line has claimed.
 *
 * Every per-line figure is BudgetProjectionService's. This service only adds
 * them up, and it adds them up **once per method**: the range it prints is the
 * spread between "the rest of the year goes to budget", "…goes at this pace"
 * and "…goes like the same months last year", each summed over every line.
 * Summing each line's own low and high instead would assume every line misses
 * in the same direction at once, and print a range nobody's year lands in.
 *
 * The closing card names where spare money could go — savings goals, debts,
 * retirement — as separate facts with a link each. It ranks none of them and
 * computes nothing from one about another: which is *best* is the instruction
 * the debt–savings contact rule (docs/debt-rules.md) declines to issue, and a
 * budget report is not the place to start issuing it.
 */
class BudgetForecastService
{
    /** How many earlier years the same-point comparison lists. */
    private const COMPARE_YEARS = 3;

    /** How many lines the "furthest from plan" list names. */
    private const DRIVERS = 6;

    private const METHODS = [
        'budget' => 'The rest of the year goes to budget',
        'pace' => 'It continues at this year\'s pace',
        'seasonal' => 'It goes like the same months last year',
    ];

    public function __construct(
        private BudgetSummaryService $summary,
        private BudgetProjectionService $projection,
    ) {}

    public function report(int $year, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $elapsed = $this->summary->monthsElapsed($year, $today);
        $projection = $this->projection->yearEnd($year, $today);
        $tracked = $projection['trackedMonths'];
        $complete = $projection['complete'];

        $rows = $this->summary->ytdComparison($year, $today)->map(function (object $row) use ($projection) {
            $figure = $projection['categories'][$row->category_id] ?? null;

            $row->actual = $figure->actual ?? 0.0;
            $row->expected = $figure->expected ?? null;
            $row->low = $figure->low ?? null;
            $row->high = $figure->high ?? null;
            $row->pace = $figure->pace ?? null;
            $row->seasonal = $figure->seasonal ?? null;
            $row->budget_way = $figure->budget ?? null;
            // What this line does to the money left over, against the plan:
            // more coming in is welcome, more going out is not.
            $row->effect = $row->expected === null ? null : round(
                ($row->expected - $row->annual_budget) * ($row->cash_flow === CashFlow::Income ? 1 : -1), 2,
            );

            return $row;
        });

        $state = match (true) {
            $rows->isEmpty() => 'empty',
            $elapsed === 0 => 'not-started',
            $tracked === 0 => 'untracked',
            default => 'ready',
        };

        $sum = fn (callable $pick): array => collect(CashFlow::cases())->mapWithKeys(fn (CashFlow $flow) => [
            $flow->value => round((float) $rows->where('cash_flow', $flow)->sum($pick), 2),
        ])->all();

        $planned = $sum(fn ($row) => $row->annual_budget);
        $soFar = $sum(fn ($row) => $row->actual);
        $expected = $sum(fn ($row) => $row->expected ?? 0);

        $leftPlanned = BudgetRemaining::of($planned);
        $leftExpected = BudgetRemaining::of($expected);

        // One left-over figure per method, each over every line. A line the
        // method cannot speak for (no budget, say) falls back to its expected
        // figure, so a method is never a partial sum.
        $methods = [];
        if ($state === 'ready' && ! $complete) {
            foreach (['budget' => 'budget_way', 'pace' => 'pace', 'seasonal' => 'seasonal'] as $key => $column) {
                if ($rows->every(fn ($row) => $row->{$column} === null)) {
                    continue;
                }

                $flows = $sum(fn ($row) => $row->{$column} ?? $row->expected ?? 0);
                $methods[] = [
                    'key' => $key,
                    'label' => self::METHODS[$key],
                    'flows' => $flows,
                    'left' => BudgetRemaining::of($flows),
                ];
            }
        }

        $lefts = array_column($methods, 'left') ?: [$leftExpected];

        return [
            'state' => $state,
            'year' => $year,
            'trackedMonths' => $tracked,
            'complete' => $complete,
            'open' => $projection['open'],
            'estimated' => EstimatedLines::names($year, $elapsed),
            'budgeted' => BudgetRemaining::budgeted($planned),
            'sections' => $rows->groupBy(fn ($row) => $row->cash_flow->value)
                ->map(fn ($byFlow) => $byFlow->groupBy('group_name')),
            'totals' => ['planned' => $planned, 'soFar' => $soFar, 'expected' => $expected],
            'left' => [
                'planned' => $leftPlanned,
                'soFar' => BudgetRemaining::of($soFar),
                'expected' => $leftExpected,
                'low' => round(min($lefts), 2),
                'high' => round(max($lefts), 2),
                // The extra: what the year is projected to end with beyond
                // what the budget already said would be left.
                'versusPlan' => round($leftExpected - $leftPlanned, 2),
            ],
            'methods' => $methods,
            'drivers' => $state === 'ready' ? $this->drivers($rows) : collect(),
            'samePoint' => $state === 'ready' ? $this->samePoint($year, $elapsed, $soFar) : [],
            'destinations' => $state === 'ready' && $leftExpected > 0 ? $this->destinations() : [],
        ];
    }

    /** The lines whose projection sits furthest from their budget, either way. */
    private function drivers(Collection $rows): Collection
    {
        return $rows
            ->filter(fn ($row) => $row->effect !== null && abs($row->effect) >= 1)
            ->sortByDesc(fn ($row) => abs($row->effect))
            ->take(self::DRIVERS)
            ->values();
    }

    /**
     * This year so far beside each earlier year **through the same months** —
     * the months this year has tracked, not a calendar cut, so a year tracked
     * through October is never compared with a whole one.
     *
     * An earlier year is listed only when it tracked every one of those months.
     * Filtering its rows to them is not enough: a year begun in December has one
     * month to give, and its total would sit beside twelve-month ones. The years
     * passed over on the way to the ones listed come back as `leftOut`, so the
     * page can say why a year the reader knows they have is not there.
     *
     * @param  array<int, float>  $soFar
     * @return array{months:int, years: list<array{year:int, flows: array<int, float>, left: float}>, leftOut: list<int>}|array{}
     */
    private function samePoint(int $year, int $elapsed, array $soFar): array
    {
        $months = TrackingEntry::forUser()->where('year', $year)->where('month', '<=', $elapsed)
            ->distinct()->pluck('month')->all();

        $listed = [];
        $leftOut = [];

        $coverage = TrackingEntry::forUser()->where('year', '<', $year)->whereIn('month', $months)
            ->distinct()->get(['year', 'month'])->countBy('year')->sortKeysDesc();

        foreach ($coverage as $pastYear => $covered) {
            if (count($listed) === self::COMPARE_YEARS) {
                break;
            }

            if ($covered === count($months)) {
                $listed[] = $pastYear;
            } else {
                $leftOut[] = $pastYear;
            }
        }

        if ($listed === []) {
            return [];
        }

        $past = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->whereIn('tracking_entries.year', $listed)
            ->whereIn('tracking_entries.month', $months)
            ->groupBy('tracking_entries.year', 'categories.cash_flow')
            ->selectRaw('tracking_entries.year, categories.cash_flow, SUM(tracking_entries.amount) as total')
            ->get()
            ->groupBy('year')
            ->sortKeysDesc();

        $years = [['year' => $year, 'flows' => $soFar, 'left' => BudgetRemaining::of($soFar)]];

        foreach ($past as $pastYear => $byFlow) {
            $flows = [];
            foreach (CashFlow::cases() as $flow) {
                // Joined rows carry no cash_flow cast: compare the backing value, loosely.
                $flows[$flow->value] = round((float) ($byFlow->firstWhere('cash_flow', $flow->value)->total ?? 0), 2);
            }
            $years[] = ['year' => (int) $pastYear, 'flows' => $flows, 'left' => BudgetRemaining::of($flows)];
        }

        return ['months' => count($months), 'years' => $years, 'leftOut' => $leftOut];
    }

    /**
     * Places spare money could go, each stated on its own terms. Alphabetical,
     * because any other order is a ranking.
     *
     * @return list<array{label:string, count:?int, amount:?float, detail:string, route:string}>
     */
    private function destinations(): array
    {
        $destinations = [];

        $debts = DebtAccount::forUser()->open()->get(['id', 'balance']);
        if ($debts->isNotEmpty()) {
            $destinations[] = [
                'label' => 'Debts',
                'count' => $debts->count(),
                'amount' => round((float) $debts->sum('balance'), 2),
                'detail' => 'owed across '.$debts->count().' '.str('debt')->plural($debts->count()),
                'route' => 'debt-advisor',
            ];
        }

        $destinations[] = [
            'label' => 'Retirement',
            'count' => null,
            'amount' => null,
            'detail' => 'See what contributing more would buy',
            'route' => 'retirement.index',
        ];

        $goals = SavingsGoal::forUser()->open()->with('accounts')->get()
            ->reject(fn (SavingsGoal $goal) => $goal->isFullyFunded());
        if ($goals->isNotEmpty()) {
            $destinations[] = [
                'label' => 'Savings goals',
                'count' => $goals->count(),
                'amount' => round((float) $goals->sum(
                    fn (SavingsGoal $goal) => max(0, (float) $goal->target_amount - $goal->currentAmount())
                ), 2),
                'detail' => 'still to save across '.$goals->count().' '.str('goal')->plural($goals->count()),
                'route' => 'savings-goals.index',
            ];
        }

        return $destinations;
    }
}
