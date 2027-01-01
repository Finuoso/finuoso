<?php

namespace App\Services;

use App\Enums\PaymentTier;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Support\PaymentCapacity;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "What would paying $X a month actually buy?", sampled as a real projection at
 * every point on the axis.
 *
 * This was the inside of OfferAnalyzer for a release, and everything here was
 * already generic: the grid is a numeric axis builder, the bands need only a
 * PaymentCapacity and a months-per-point shape, and the projection underneath
 * builds a *transient* DebtPlan whose only real input is the pool. Two lines
 * tied it to a single debt — `collect([clone $debt])` and one grid anchor — and
 * both are now arguments. So the offer analyzer keeps asking about one debt
 * against one offer, and the Overview asks the same question of the whole
 * portfolio, over one engine. That shared engine is the transfer-analyzer
 * rule's "the quick answer cannot drift from the saved one", made literal.
 *
 * Four things here are load-bearing, and three are inherited unchanged.
 *
 * **The payment is driven by the plan's pool, not by overwriting minimums.**
 * DebtPayoffCalculator's $pool is an absolute monthly figure floored at the
 * committed total, which is exactly the invariant this needs: every course is
 * paid the same each month. Overwriting each debt's minimum satisfied that only
 * while a course could hold one debt.
 *
 * **The pool is the only field the axis overrides; a course brings its own
 * behaviour.** `rollover` and `min_cascade_apr` used to be forced on here for
 * every course, which meant a plan's own switches changed its comparison-table
 * row and not its line on the same page — and the *baseline* course ignored the
 * reader's own course settings, so the impact row and the current-course card
 * quoted different month counts for one payment. Those are what a plan *is*;
 * only the payment belongs to the axis.
 *
 * **Every point is a real simulation.** The grid is sampled server side and the
 * slider is quantized to it, so nothing printed is interpolated between two
 * projections. Payments whose figures actually get printed are inserted as
 * exact samples rather than rounded onto a neighboring step.
 *
 * **A course can be unavailable without never paying off.** A loan has a
 * contractual payment; below it the course does not exist, which is a different
 * statement from "the balance never clears". Both render as a null value, and
 * `available_from` is what tells them apart.
 *
 * **The floor is the calculator's own committed figure**, discovered by probing
 * each course at $0.01 and reading `monthly_total` back, then taking the lowest
 * across courses. It used to be the debt's `minimum_payment` column, which
 * ignores a pay-by date — so a debt carrying one was drawn from a payment the
 * calculator silently raises, and the leftmost points on its curve were
 * unreachable in practice. Asking the engine removes the second definition
 * rather than teaching it the same rule twice.
 */
class PaymentAxis
{
    /**
     * Sampling budget. simulate() does no queries, so the sweep is pure float
     * work — but the payload is embedded in the page, and past ~64 points the
     * curve stops gaining shape and starts costing kilobytes.
     */
    public const MAX_POINTS = 64;

    /**
     * The axis step ladder. Deliberately *not* viz.js's niceScale (1/2/2.5/5 ×
     * 10^k): $25 and $250 read as monthly payments and $2.50 does not. niceScale
     * still owns the y axis in the browser; do not harmonize the two.
     */
    private const STEPS = [1, 2, 5, 10, 25, 50, 100, 250, 500, 1000];

    public function __construct(private DebtPlanProjector $projector) {}

    /**
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<int, array{key: string, label: string, slot: int, actions: array<int, array<string, mixed>>, settings?: array{rollover?: bool, min_cascade_apr?: float, high_interest_apr?: float}}>  $courses
     * @param  array{
     *     anchors?: array<int, float>,
     *     reach?: array<int, float>,
     *     current_payment?: float|null,
     *     markers?: array<int, array<string, mixed>>,
     *     crossover_label?: string|null,
     *     copy?: array{clears?: string, never_clears?: string},
     *     band_series?: array<int, int>,
     * }  $options
     * @return array<string, mixed>
     */
    public function build(
        Collection $debts,
        array $courses,
        PaymentCapacity $capacity,
        float $cap,
        array $options = [],
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();

        // Each course's own entry point, asked of the engine rather than
        // computed here — see the floor note in the class docblock.
        $availableFrom = [];
        foreach ($courses as $i => $course) {
            $availableFrom[$i] = round(
                // Rollover cannot move this figure — monthly_total at a $0.01
                // pool is the committed total, summed before the first month
                // runs — but the course's own settings ride along anyway, so
                // the probe and the sweep stay one expression rather than two
                // that can drift.
                (float) $this->project(
                    $debts,
                    $course['actions'],
                    0.01,
                    $today,
                    $course['settings'] ?? [],
                )['monthly_total'],
                2,
            );
        }

        $floor = $availableFrom === [] ? 0.01 : min($availableFrom);
        $currentPayment = $options['current_payment'] ?? $floor;

        $anchors = array_merge(
            $options['anchors'] ?? [],
            [
                // Today's payment, because it is also drawn as the "What you pay
                // now" marker at its exact, unsnapped position — without this it
                // is the one printed figure the grid has no reason to land on,
                // and `current_index` (the slider's and crosshair's starting
                // point) then snaps to whatever sampled point is nearest, which
                // can sit a full step away from the marker beside it.
                $currentPayment,
                // Both ceilings, because both are drawn as a band edge and a band
                // edge landing on a neighboring step misstates what the budget
                // covers by up to a whole step.
                $capacity->budgetCeiling(),
                $capacity->fundedCeiling(),
            ],
        );

        $top = $this->reach($floor, $currentPayment, $capacity, $options['reach'] ?? [], $cap);

        ['points' => $grid, 'step' => $step] = $this->grid($floor, $anchors, $top);

        $series = [];

        foreach ($courses as $i => $course) {
            $values = [];

            foreach ($grid as $payment) {
                if ($payment < $availableFrom[$i] - 0.005) {
                    $values[] = null;

                    continue;
                }

                $result = $this->project(
                    $debts,
                    $course['actions'],
                    $payment,
                    $today,
                    $course['settings'] ?? [],
                );

                $values[] = $result['never_pays_off'] ? null : [
                    'total_cost' => $result['total_cost'],
                    'total_interest' => round((float) $result['total_interest'], 2),
                    'months' => $result['months'],
                    'debt_free_date' => $result['debt_free_date'],
                    'held_balance' => $result['held_balance'],
                    'fees' => round((float) $result['fees'], 2),
                    'deferred_at_risk' => round((float) $result['deferred_at_risk'], 2),
                ];
            }

            $series[] = [
                'key' => $course['key'],
                'label' => $course['label'],
                'slot' => $course['slot'],
                'available_from' => $availableFrom[$i],
                'values' => $values,
            ];
        }

        [$zones, $tiers, $draw] = $this->zones($grid, $series, $capacity, $options['band_series'] ?? null);

        return [
            'floor' => $grid[0],
            'top' => $grid[count($grid) - 1],
            'step' => $step,
            'points' => $grid,
            'series' => $series,
            'draw' => $draw,
            'zones' => $zones,
            'tiers' => array_map(fn (PaymentTier $t) => $t->value, $tiers),
            'markers' => $this->markers(
                $grid,
                $series,
                $capacity,
                (float) $currentPayment,
                $options['markers'] ?? [],
                $options['crossover_label'] ?? null,
            ),
            'capacity' => $capacity->toArray(),
            // Where today's payment lands on the grid. Every figure the card
            // prints is a difference *from this point*, and it has to be an
            // index into the sampled grid rather than the raw payment: the
            // comparison is then between two simulations the server actually
            // ran, which is the same rule the slider follows.
            'current_index' => $this->selectedIndex($grid, $currentPayment === null ? null : (float) $currentPayment),
            // The readout is one sentence about what a payment draws, and it
            // has to name its subject: one debt clears, a portfolio's debts
            // clear. Two whole phrases rather than a noun the browser
            // conjugates, and the defaults are the analyzer's existing wording
            // so that page's copy is unchanged by this becoming an option.
            'copy' => [
                'clears' => $options['copy']['clears'] ?? 'the balance clears',
                'never_clears' => $options['copy']['never_clears'] ?? 'the balance never clears',
            ],
            'selected' => 0,
        ];
    }

    /**
     * One projection: these debts, at this monthly outlay, with the course's
     * actions applied. A transient plan rather than a stored one — the projector
     * cannot tell the difference, which is the point.
     *
     * $settings carries the course's own behaviour — its rollover switch and
     * cascade gate. Defaulted to the calculator's own defaults so a caller with
     * one hypothetical world to describe (the offer analyzer's two courses)
     * says nothing and gets what it always got. `strategy` is absent on purpose:
     * DebtPlanProjector forces avalanche for every projection in the app, so a
     * course naming one here would be a second answer nothing reads.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<int, array<string, mixed>>  $actionSpecs
     * @param  array{rollover?: bool, min_cascade_apr?: float, high_interest_apr?: float}  $settings
     * @return array<string, mixed>
     */
    public function project(
        Collection $debts,
        array $actionSpecs,
        float $payment,
        Carbon $today,
        array $settings = [],
    ): array {
        $plan = new DebtPlan([
            'name' => 'Axis',
            'strategy' => 'avalanche',
            'monthly_pool' => $payment,
            // Inert while a pool is given — the calculator ignores $extra
            // whenever $pool is non-null, and this always passes one — so a
            // course has nothing to say about it.
            'extra_payment' => 0,
            'rollover' => $settings['rollover'] ?? true,
            // No `$rollover ? … : 0` guard here: DebtPlanProjector::project()
            // already zeroes the gate when the cascade it rides on is off.
            'min_cascade_apr' => $settings['min_cascade_apr'] ?? 0,
        ]);

        $plan->setRelation('actions', new Collection(array_map(
            fn (array $spec) => new DebtPlanAction($spec),
            $actionSpecs,
        )));

        return $this->projector->project(
            $plan,
            $debts->map(fn ($d) => clone $d)->values(),
            // A required argument the projector never consults here: every one
            // of its plan-or-settings ternaries takes the plan branch, and
            // effectivePool()'s fallback cannot fire because the plan's pool is
            // the grid point and so is never null. Deliberately *not* the
            // reader's own settings row — the course above is where its
            // behaviour enters, and passing it twice would be a second place
            // for the same answer to come from.
            // Its rate is the exception: it is the reader's, not the course's,
            // so it can only come from here.
            new DebtPlanSetting([
                'extra_payment' => 0, 'rollover' => true, 'min_cascade_apr' => 0,
                'high_interest_apr' => $settings['high_interest_apr'] ?? null,
            ]),
            $today,
        );
    }

    /**
     * The nearest sampled point to a requested payment. Nothing between two
     * samples was ever simulated, so a requested payment snaps rather than
     * interpolating.
     *
     * @param  array<int, float>  $points
     */
    public function selectedIndex(array $points, ?float $payment): int
    {
        if ($payment === null || $points === []) {
            return 0;
        }

        $best = 0;
        $bestGap = abs($points[0] - $payment);

        foreach ($points as $i => $point) {
            $gap = abs($point - $payment);
            if ($gap < $bestGap) {
                $best = $i;
                $bestGap = $gap;
            }
        }

        return $best;
    }

    /**
     * How far up the axis is worth drawing — which is **not** the cap.
     *
     * The cap is arithmetic: paying more than the balance in one month buys
     * nothing. That makes it a fine backstop and a terrible ceiling. A
     * portfolio carrying a mortgage caps at six figures a month, and the axis
     * used to reach for it, because the top was derived from whatever anchor
     * happened to be largest and one of those anchors was "clear every balance
     * within a year". On real data that drew $3,145 → $29,500 against a funded
     * ceiling of $2,455: every payment the reader could conceivably make sat in
     * the leftmost tenth of the chart, and the other nine tenths asked what
     * $20,000 a month would buy.
     *
     * So the reach is the *readable* ceiling, and it is set by what the reader
     * could plausibly pay rather than by what the debts could absorb: a little
     * past the most income can fund, past what they pay today, and past
     * anything the caller must be able to point at (the analyzer's clearing
     * payment). Floored at a doubling of the entry payment so that a budget
     * with no headroom still gets a curve with somewhere to go — the bands are
     * what say that region is unfunded, and "you cannot fund this" is a
     * different statement from "this is not worth drawing".
     *
     * The reach also **guarantees a taste of "can't cover"**, not just a graze
     * past fundedCeiling(): the plausible-candidates term above multiplies
     * whichever candidate is largest by 1.15, and when that candidate is a
     * small figure — a modest committed payment, a thin budget — 15% of it can
     * round away to nothing past the funded ceiling once the grid quantizes,
     * leaving a chart that looks like there is no limit. So once a budget can
     * speak to affordability at all, the reach pushes at least a third of the
     * committed-to-funded span past the ceiling, win or lose against the
     * candidates term. This is deliberately **not** the cap: it stretches
     * toward red, never assumes it is affordable to get there.
     *
     * The one thing that still overrides it is the debt actually clearing
     * first. `$cap` — paying more than the balance in one month buys nothing —
     * remains the hard backstop past the candidates term, and it binds here
     * too: a debt small enough to pay off before the reach into red would even
     * start it should never be dragged out past its own payoff just to
     * manufacture a red band. "Can't cover" and "already paid off" are
     * different statements, and only one of them is worth drawing.
     *
     * Anchors are exact samples, deliberately no longer a second way to set the
     * top; conflating the two is what made a sampling detail resize the chart.
     *
     * A log axis was the alternative — it keeps the reach and spends the width
     * on the busy end. Rejected because once the top is honest the busy end
     * already fills the chart, and a log axis costs the two things this chart
     * reads by: round money ticks, and funding bands whose width is the size of
     * the range they fund.
     *
     * @param  array<int, float>  $extra
     */
    private function reach(
        float $floor,
        ?float $currentPayment,
        PaymentCapacity $capacity,
        array $extra,
        float $cap,
    ): float {
        $candidates = array_filter(
            array_merge($extra, [$capacity->fundedCeiling(), (float) ($currentPayment ?? 0)]),
            fn ($value) => is_finite((float) $value) && $value > 0,
        );

        $plausible = max($floor * 2, ($candidates === [] ? 0.0 : max($candidates)) * 1.15);

        if (! $capacity->blind()) {
            $ceiling = $capacity->fundedCeiling();
            $plausible = max($plausible, $ceiling + max($ceiling - $floor, $floor) / 3);
        }

        return min($plausible, max($cap, $floor * 1.5));
    }

    /**
     * The payment axis. Round numbers for readability, plus the exact payments
     * whose simulated figures get printed — those must be sampled, not rounded
     * onto a neighboring step, or the page quotes a total for a payment it
     * never actually simulated.
     *
     * @param  array<int, float>  $anchors
     * @return array{points: array<int, float>, step: float}
     */
    private function grid(float $floor, array $anchors, float $top): array
    {
        $floor = round(max(0.01, $floor), 2);
        $span = max(0.01, max($top, $floor * 1.5) - $floor);

        $step = null;
        foreach (self::STEPS as $candidate) {
            if (ceil($span / $candidate) <= self::MAX_POINTS - 1) {
                $step = (float) $candidate;
                break;
            }
        }
        $step ??= ceil($span / (self::MAX_POINTS - 1));

        $top = $floor + ceil($span / $step) * $step;

        $points = [$floor];
        for ($value = ceil($floor / $step) * $step; $value <= $top + $step / 2; $value += $step) {
            if ($value > $floor + 0.005) {
                $points[] = round($value, 2);
            }
        }

        foreach ($anchors as $anchor) {
            $anchor = round($anchor, 2);
            if ($anchor > $floor + 0.005 && $anchor < $top - 0.005) {
                $points[] = $anchor;
            }
        }

        $points = array_values(array_unique($points, SORT_NUMERIC));
        sort($points);

        return ['points' => $points, 'step' => $step];
    }

    /**
     * Which pool funds each point, collapsed into contiguous bands.
     *
     * Three rules. The month count fed to tierAt() is the **longest** payoff
     * among the courses that pay off at all, because the bands are one
     * background painted once and the reading that cannot mislead is the
     * conservative one. And once a point has fallen to a tier, no point above it
     * climbs back: draw × months is not monotone in the payment, so an honest
     * per-point scan produces stripes, and a striped band is something no reader
     * can act on.
     *
     * That latch is a **rank** rather than a flag on Unfunded, and it has to be.
     * With savings as one tier the only non-monotone step was the savings test
     * and the only thing below it was Unfunded, so latching Unfunded caught
     * every stripe there was. Split in two, the same non-monotonicity puts
     * past-target money in reach at one point and out of it at the next, which
     * stripes the pair — the identical failure one tier higher. PaymentTier::rank()
     * is the ordering; the two budget tiers are monotone thresholds on the
     * payment anyway, so generalizing costs them nothing.
     *
     * The third is `$only`: which series that "longest" is taken over. It
     * defaults to all of them, which is what the analyzer wants — its two
     * courses are the two answers the reader is choosing between, and the
     * background has to be honest about both. The Overview passes `[0]`,
     * because there its extra series are *opt-in plan lines* behind
     * `debt.axis_plans`: a display toggle that repaints the funding bands is a
     * toggle that appears to change what the reader can afford, and the bands
     * are about the course they are actually on.
     *
     * @param  array<int, float>  $grid
     * @param  array<int, array<string, mixed>>  $series
     * @param  array<int, int>|null  $only  series indices the month count is taken over
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, PaymentTier>, 2: array<int, float>}
     */
    private function zones(array $grid, array $series, PaymentCapacity $capacity, ?array $only = null): array
    {
        $banding = $only === null
            ? $series
            : array_values(array_intersect_key($series, array_flip($only)));

        $tiers = [];
        $draw = [];
        $floor = null;

        foreach ($grid as $i => $payment) {
            $months = [];
            foreach ($banding as $s) {
                if ($s['values'][$i] !== null) {
                    $months[] = $s['values'][$i]['months'];
                }
            }

            $tier = $capacity->tierAt($payment, $months === [] ? null : max($months));

            if ($floor !== null && $tier->rank() < $floor->rank()) {
                $tier = $floor;
            } else {
                $floor = $tier;
            }

            $tiers[$i] = $tier;
            $draw[$i] = $capacity->drawAt($payment);
        }

        if ($capacity->blind()) {
            // Nothing in the budget can speak to affordability, and a band built
            // from the minimums alone would claim the budget covers exactly the
            // minimums — a confident wrong answer from the tool that exists to
            // stop giving those.
            return [[], $tiers, $draw];
        }

        $zones = [];
        foreach ($grid as $i => $payment) {
            $tier = $tiers[$i];
            $last = $zones === [] ? null : $zones[count($zones) - 1];

            if ($last !== null && $last['tier'] === $tier->value) {
                $zones[count($zones) - 1]['to'] = $payment;

                continue;
            }

            $zones[] = [
                'tier' => $tier->value,
                'label' => $tier->label(),
                'from' => $last === null ? $payment : $last['to'],
                'to' => $payment,
            ];
        }

        // A single-point run at the very top has from === to and would draw as a
        // zero-width band; fold it into its neighbor instead.
        return [array_values(array_filter($zones, fn (array $z) => $z['to'] > $z['from'] + 0.005)), $tiers, $draw];
    }

    /**
     * The payments worth a labeled line: what you pay now, what your budget
     * covers, and whatever the caller adds — the offer's asking payment, a
     * plan's own committed payment. A marker may carry a `slot`, which paints
     * its line in that series' own color rather than the neutral dashed
     * default — the payment-axis rule's "a plan is one color on both
     * surfaces", extended to its own marker.
     *
     * @param  array<int, float>  $grid
     * @param  array<int, array<string, mixed>>  $series
     * @param  array<int, array<string, mixed>>  $extra
     * @return array<int, array<string, mixed>>
     */
    private function markers(
        array $grid,
        array $series,
        PaymentCapacity $capacity,
        float $currentPayment,
        array $extra,
        ?string $crossoverLabel,
    ): array {
        $floor = $grid[0];
        $top = $grid[count($grid) - 1];

        $markers = [[
            'key' => 'minimum',
            'payment' => round($currentPayment, 2),
            'label' => 'What you pay now',
        ]];

        foreach ($extra as $marker) {
            if ($marker['payment'] > $floor + 0.005 && $marker['payment'] < $top) {
                $markers[] = $marker;
            }
        }

        $ceiling = $capacity->fundedCeiling();
        if (! $capacity->blind() && $ceiling > $floor + 0.005 && $ceiling < $grid[count($grid) - 1]) {
            $markers[] = [
                'key' => 'funded',
                'payment' => $ceiling,
                'label' => 'What your budget covers',
            ];
        }

        // Only meaningful between exactly two courses, so the caller opts in by
        // supplying the label. With N plan series on one axis there is no single
        // pair to swap.
        if ($crossoverLabel !== null && count($series) === 2) {
            $crossover = $this->crossover($grid, $series, $crossoverLabel);
            if ($crossover !== null) {
                $markers[] = $crossover;
            }
        }

        usort($markers, fn (array $a, array $b) => $a['payment'] <=> $b['payment']);

        return $markers;
    }

    /**
     * Where the first course stops being the more expensive one, or starts being
     * it. Found by scanning for a sign change rather than solved, so it is only
     * ever accurate to one grid step — which is why it is flagged approximate
     * and phrased "near $X" wherever it is printed.
     *
     * @param  array<int, float>  $grid
     * @param  array<int, array<string, mixed>>  $series
     * @return array<string, mixed>|null
     */
    private function crossover(array $grid, array $series, string $label): ?array
    {
        $previous = null;

        foreach ($grid as $i => $payment) {
            $first = $series[0]['values'][$i];
            $second = $series[1]['values'][$i];

            if ($first === null || $second === null) {
                continue;
            }

            $diff = $first['total_cost'] - $second['total_cost'];

            if ($previous !== null && $previous * $diff < 0) {
                return [
                    'key' => 'crossover',
                    'payment' => round($payment, 2),
                    'label' => $label,
                    'approximate' => true,
                ];
            }

            $previous = $diff;
        }

        return null;
    }
}
