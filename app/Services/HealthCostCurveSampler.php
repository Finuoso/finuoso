<?php

namespace App\Services;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Services\Concerns\ReadsDecimalsAsFloats;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthComparisonResult;
use App\Support\HealthCostCurve;
use App\Support\HealthCoverageChoice;
use App\Support\HealthCurvePath;
use App\Support\HealthCurveQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The break-even chart: what each plan costs in a year as one thing grows —
 * the household's own care, an extra bill, or one need's count (the
 * HealthCurveQuery's driver).
 *
 * **One engine.** Every point is HealthPlanCostCalculator::estimate() run on a
 * year of needs built for that point, so the premiums, the tax, the HRA, FSA
 * and HSA, the benefits table and the out-of-pocket caps are all the
 * calculator's own. Each driver is reduced to a HealthCurvePath — a parameter
 * t, the needs at t, and where t lands on the axis — and everything else here
 * (the knees, the bisected crossings, the axis top) is shared by all three.
 *
 * **The spreadsheet's chart is one corner of this.** An extra bill on top of
 * no other care, charged on each plan's headline terms, is the generic curve
 * the HIC2023 sheet drew; it survives as the `bill` driver with no base and no
 * service. The default is the household's own care instead, because every
 * claim along it is a real one: a copay is charged per visit, and the three
 * estimates sit on the lines rather than beside them.
 *
 * Care outside the plan (dental, vision) always rides along at the point's
 * level: it costs the same under every plan, and leaving it out would show a
 * limited-purpose FSA as pure forfeiture.
 *
 * See the curve-drivers rule in docs/health-insurance-rules.md.
 */
class HealthCostCurveSampler
{
    use ReadsDecimalsAsFloats;

    /** Evenly spaced points along the axis, before the knees and crossings are added. */
    private const SAMPLES = 40;

    /**
     * Points spaced evenly on log(1 + 100t / top), the scale the browser's log
     * axis uses. The chart can be zoomed to its first few thousand dollars and
     * drawn on that axis, both in the browser, and the even samples alone left
     * a handful of points there — straight lines between them cut across every
     * deductible's bend. A plain log(1 + t) would spend half of them on the
     * first hundredth of the axis instead.
     */
    private const LOG_SAMPLES = 40;

    /** The axis never runs further than this, however slowly a plan's coinsurance climbs. */
    private const AXIS_CAP = 250_000.0;

    public function __construct(private HealthPlanCostCalculator $calculator) {}

    /**
     * The curve the query asks for, or null when there is nothing to draw: no
     * plans, nobody covered, a need or person not in this comparison, or no
     * covered care to walk.
     */
    public function curve(HealthComparison $comparison, HealthComparisonResult $result, HealthCurveQuery $query): ?HealthCostCurve
    {
        $members = $comparison->members;
        if ($result->valid() === [] || $members->isEmpty()) {
            return null;
        }

        $needs = $members
            ->flatMap(fn (HealthMember $member) => $member->needs->map(fn (HealthCareNeed $need) => $this->readFast($need)->setRelation('member', $member)))
            ->values();

        $path = match ($query->driver) {
            HealthCurveQuery::CARE => $this->carePath($members, $needs, $query->memberId),
            HealthCurveQuery::BILL => $this->billPath($members, $needs, $query, $result),
            HealthCurveQuery::NEED => $this->needPath($members, $needs, $query->needId),
        };
        if ($path === null) {
            return null;
        }

        $limits = IrsHealthLimits::forYear($comparison->plan_year);
        $fast = $this->readFast($comparison);
        // Every coverage choice the household could make, keyed by id the
        // way the results are — a plan for everyone or a stored mix.
        $plans = collect(HealthCoverageChoice::forComparison($comparison, $comparison->plans->map(fn (HealthPlan $plan) => $this->readFast($plan))))
            ->filter(fn (HealthCoverageChoice $choice) => $choice->isValid());

        // Remembered per point: the regions, the knees and the drawn series
        // all ask the same plan about the same year.
        // The needs are the same at every point — only their counts, or the
        // bill's price, move — so each plan's year is read once (prepare) and
        // each point is only the arithmetic (run). Remembered per point too:
        // the regions, the knees and the drawn series all ask the same plan
        // about the same year.
        $prepared = $plans->map(fn (HealthCoverageChoice $choice) => $this->calculator->prepareChoice($fast, $choice, ($path->needsAt)(0.0)));
        $memo = [];
        $cost = function (int $planId, float $t) use (&$memo, $prepared, $path, $limits): float {
            $key = $planId.':'.$t;
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            ($path->needsAt)($t);

            return $memo[$key] = $this->calculator
                ->runChoice($prepared[$planId], $path->level, $limits, $path->prices === null ? [] : ($path->prices)($t))
                ->net();
        };

        if ($path->integer) {
            $ts = collect(range(0, (int) $path->end))->map(fn (int $t) => (float) $t);
        } else {
            $knees = $plans->keys()->map(fn (int $id) => $this->knee(fn (float $t) => $cost($id, $t), $path));
            $top = ($path->top)($knees->max());
            $ts = collect(range(0, self::SAMPLES))->map(fn (int $i) => round($top * $i / self::SAMPLES, 4))
                ->merge(collect(range(1, self::LOG_SAMPLES))->map(fn (int $i) => round($top / 100 * expm1(log1p(100) * $i / self::LOG_SAMPLES), 4)))
                ->merge(collect($path->knots)->values()->filter(fn (float $t) => $t <= $top))
                ->merge($knees->filter(fn (float $knee) => $knee < $top))
                ->unique()->sort()->values();
        }

        $planIds = $plans->keys()->all();
        $regions = $this->regions($planIds, $ts->all(), $cost, $path);
        $ts = $ts->merge(collect($regions)->pluck('to')->filter(fn ($t) => $t !== null))->unique()->sort()->values();

        // Two t on one whole-claim step land on one x: draw the point once.
        $ts = $ts->unique(fn (float $t) => (string) round(($path->x)($t), 2))->values();
        $xs = $ts->map(fn (float $t) => round(($path->x)($t), 2));

        $markers = $path->markers ?? ($path->knots === [] ? [] : $plans->keys()->mapWithKeys(fn (int $id) => [
            $id => collect($path->knots)->map(fn (float $t) => ['x' => round(($path->x)($t), 2), 'y' => $cost($id, $t)])->all(),
        ])->all());

        $onAxis = $this->onAxis($regions, $path);

        // The table's worst case sits beside the lines, because a care curve
        // need not reach it: it walks the care that was entered, and one
        // person's care stops at one person's maximum.
        $worst = $query->driver === HealthCurveQuery::CARE
            ? $plans->map(fn (HealthCoverageChoice $choice, int $id) => $result->estimate($id, 'worst')->net())->all()
            : [];
        $short = collect($worst)->contains(fn (float $net, int $id) => $net - $cost($id, $path->end) >= 1);

        return HealthCostCurve::make(
            $query->driver,
            $xs->all(),
            $plans->keys()->mapWithKeys(fn (int $id) => [$id => $ts->map(fn (float $t) => $cost($id, $t))->all()])->all(),
            $onAxis,
            $markers,
            $plans->map(fn (HealthCoverageChoice $choice) => $choice->name)->all(),
            unit: $path->unit,
            noun: $path->noun,
            origin: $path->origin,
            marks: $path->marks,
            axisTitle: $path->axisTitle,
            // The dashed rules are the one mark no view's own caption explains.
            caption: $path->caption.(count($onAxis) > 1 ? ' Dashed lines mark where the cheapest plan changes.' : '')
                .($worst === [] ? '' : $this->worstCaption($members, $needs, $query->memberId, $short)),
            intro: $path->intro,
            worst: $worst,
        );
    }

    /**
     * What the marks at the right edge are, and why a line can level off below
     * its own. Said only when one does.
     *
     * @param  Collection<int, HealthMember>  $members
     * @param  Collection<int, HealthCareNeed>  $needs
     */
    private function worstCaption(Collection $members, Collection $needs, ?int $memberId, bool $short): string
    {
        $caption = ' With everything shown, the diamonds on the right are each plan\'s worst case from the table.';
        if (! $short) {
            return $caption;
        }

        $carers = $needs
            ->filter(fn (HealthCareNeed $need) => $need->service->coveredByMedicalPlan() && $need->high_count > 0 && (float) $need->unit_cost > 0)
            ->pluck('member_id')->unique();

        return $caption.match (true) {
            $members->count() > 1 && ($memberId !== null || $carers->count() === 1) => ' A line can level off below its diamond: one person\'s care '
                .'stops at that person\'s maximum, and reaching the family maximum takes care for someone else too.',
            default => ' A line can level off below its diamond, because it counts only the care you entered.',
        };
    }

    /**
     * The household's own care — or one person's, with everyone else held at
     * Medium — walked from none through Low (t = 1), Medium (2) and High (3),
     * then on as multiples of High (t = 4 is twice High). Counts are
     * interpolated between the knots and rounded to whole claims, so the lines
     * step; at each knot they are exactly the level's own counts, which is what
     * puts the results table's dots on the lines.
     *
     * x is always the household's billed care. On one person's walk everyone
     * else's Medium bills are a fixed part of it, so the axis starts there and
     * the Medium dot lands where it does on the household's own walk; counting
     * only the walker's bills put the same year at two different x.
     *
     * @param  Collection<int, HealthMember>  $members
     * @param  Collection<int, HealthCareNeed>  $needs
     */
    private function carePath(Collection $members, Collection $needs, ?int $memberId): ?HealthCurvePath
    {
        $member = $memberId === null ? null : $members->firstWhere('id', $memberId);
        if ($memberId !== null && $member === null) {
            return null;
        }

        // Each walking need with its three counts, read before the path starts
        // writing its Medium column.
        $walking = $needs
            ->filter(fn (HealthCareNeed $need) => $memberId === null || $need->member_id === $memberId)
            ->map(fn (HealthCareNeed $need) => [
                'need' => $need,
                'counts' => [$need->low_count, $need->medium_count, $need->high_count],
                'covered' => $need->service->coveredByMedicalPlan(),
                'price' => $need->service->coveredByMedicalPlan() ? (float) $need->unit_cost : 0.0,
            ])->values();
        $countAt = static function (array $walker, float $t): int {
            [$low, $medium, $high] = $walker['counts'];
            $value = match (true) {
                $t <= 1 => $low * $t,
                $t <= 2 => $low + ($medium - $low) * ($t - 1),
                $t <= 3 => $medium + ($high - $medium) * ($t - 2),
                // Past High only covered care keeps growing: dental and vision
                // have no maximum to reach, and would keep every line climbing.
                $walker['covered'] => $high * ($t - 2),
                default => $high,
            };

            return max(0, (int) round($value));
        };
        $walked = fn (float $t): float => $walking->sum(fn (array $walker) => $countAt($walker, $t) * $walker['price']);
        // Everyone else's Medium year, read before the walk starts writing
        // Medium counts; nothing on the household's own walk.
        $others = $memberId === null ? 0.0 : (float) $needs
            ->filter(fn (HealthCareNeed $need) => $need->member_id !== $memberId && $need->service->coveredByMedicalPlan())
            ->sum(fn (HealthCareNeed $need) => $need->medium_count * (float) $need->unit_cost);
        $x = fn (float $t): float => $others + $walked($t);

        // The axis past High is High repeated, so the walker's own bills reach
        // dollar d at t = 2 + d / High's bill.
        $highBill = $walked(3.0);
        if ($highBill <= 0) {
            return null;
        }

        return new HealthCurvePath(
            needsAt: function (float $t) use ($needs, $walking, $countAt): Collection {
                foreach ($walking as $walker) {
                    $walker['need']->medium_count = $countAt($walker, $t);
                }

                return $needs;
            },
            x: $x,
            // Rounded on the household's total, so the axis ends on a round
            // figure wherever it starts.
            top: fn (float $knee) => 2 + min(self::AXIS_CAP, max($highBill * 1.25, ceil($x($knee) * 1.15 / 1000) * 1000 - $others)) / $highBill,
            level: HealthUsageLevel::Medium,
            integer: false,
            // Every point past High adds claims, so the knee search stops at
            // the axis cap rather than four times past it as a bill's does.
            end: 2 + self::AXIS_CAP / $highBill,
            kneeStart: 1.0,
            resolution: 0.0005,
            // A family maximum can be approached for ever by the member with
            // the least care, one small deductible step at a time; the axis
            // stops where every line has done nine-tenths of its climbing
            // rather than running out to the cap for the last few hundred.
            kneeSlack: 0.1,
            prices: null,
            knots: $member === null ? ['low' => 1.0, 'medium' => 2.0, 'high' => 3.0] : ['medium' => 2.0],
            markers: null,
            unit: HealthCostCurve::MONEY,
            noun: 'of billed care',
            origin: $member === null ? null : "Everyone else at Medium, none of {$member->possessive()} care",
            // The walker's own three estimates, where they land on the axis.
            marks: $member === null ? [] : $this->levelMarks(['low' => $x(1.0), 'medium' => $x(2.0), 'high' => $x(3.0)]),
            axisTitle: $member === null ? 'Your care, billed in the year' : "Everyone's care billed in the year, as {$member->possessiveAlone()} changes",
            caption: 'Each line is one plan. '.($member === null
                ? 'The dots are your Low, Medium and High years; the lines step because visits come whole.'
                : 'The dot is your Medium year, in the same place as on Everyone\'s care; Low, Medium and High on the '
                    .'axis are '.$member->possessive().' own estimates.'),
            // Only what the axis title cannot say: what stays put while it moves.
            intro: $member === null ? '' : 'Everyone else is held at their Medium estimate.',
        );
    }

    /**
     * One extra bill of $t on top of a year. With no base it is the
     * spreadsheet's curve: nothing but the bill (and care outside the plan,
     * at Medium). Charged as one service it goes through that row of each
     * plan's benefits; with none it takes the plan's deductible and then its
     * coinsurance. Shared evenly by everyone covered, which runs to the family
     * maximum, or all on one person, which stops at their own — the embedded
     * cap the ACA writes into every family plan.
     *
     * @param  Collection<int, HealthMember>  $members
     * @param  Collection<int, HealthCareNeed>  $needs
     */
    private function billPath(Collection $members, Collection $needs, HealthCurveQuery $query, HealthComparisonResult $result): ?HealthCurvePath
    {
        $member = $query->memberId === null ? null : $members->firstWhere('id', $query->memberId);
        if ($query->memberId !== null && $member === null) {
            return null;
        }

        $year = $query->base === null
            ? $needs->filter(fn (HealthCareNeed $need) => ! $need->service->coveredByMedicalPlan())->values()
            : $needs;
        // The bill's claims, built once and re-priced at every point: making
        // a model costs more than adjudicating it.
        $bills = ($member === null ? $members : collect([$member]))
            ->values()->map(fn (HealthMember $bearer, int $i) => $this->bill($bearer, $i, $query->service));
        $count = $bills->count();
        // The bill split evenly among the people bearing it; the last takes
        // the rounding, so the shares add to the bill. A share of $0 is a
        // claim the plan charges nothing for.
        $prices = function (float $t) use ($bills, $count): array {
            $share = floor($t / $count * 100) / 100;

            return $bills->values()->mapWithKeys(fn (HealthCareNeed $bill, int $i) => [
                $bill->id => $i === $count - 1 ? round($t - $share * ($count - 1), 2) : $share,
            ])->all();
        };

        // The dots are the household's whole year with nothing extra, so they
        // belong only on the spreadsheet's view; on one person's curve, or on
        // top of a year already counted, they would float off any line.
        $markers = $query->base === null && $member === null ? $this->resultMarkers($result) : [];
        $reach = collect($markers)->flatten(1)->max('x') ?? 0.0;

        $on = $member === null ? 'shared evenly by everyone covered' : "all on {$member->inSentence()}";
        $charged = $query->service === null
            ? 'on each plan\'s deductible and coinsurance'
            : 'as '.Str::lcfirst(HealthCurveQuery::serviceLabel($query->service)).' under each plan\'s own benefits';

        return new HealthCurvePath(
            needsAt: fn () => $year->concat($bills)->values(),
            x: fn (float $t) => $t,
            top: fn (float $knee) => $this->niceCeiling(min(self::AXIS_CAP, max(1000.0, $knee * 1.15, $reach * 1.25))),
            level: $query->base ?? HealthUsageLevel::Medium,
            integer: false,
            end: self::AXIS_CAP * 4,
            kneeStart: 1000.0,
            resolution: 0.5,
            kneeSlack: 0.0,
            prices: $prices,
            knots: [],
            markers: $markers,
            unit: HealthCostCurve::MONEY,
            noun: ($query->base === null ? 'of billed care' : 'of extra care').($member === null ? '' : " on {$member->inSentence()}"),
            origin: $query->base === null ? null : "Your {$query->base->label()} year",
            marks: [],
            axisTitle: $query->base === null ? 'Care billed in the year' : 'Extra care billed on top',
            caption: 'Each line is one plan.'
                .($markers === [] ? '' : ' Hollow dots are your Low, Medium and High years, charged with their own copays, so one can sit off its line.')
                .($member === null ? '' : " It stops at {$member->possessive()} own out-of-pocket maximum."),
            intro: Str::ucfirst("charged {$charged}, {$on}")
                .($query->base === null ? ', with no other medical care in the year.' : '.'),
        );
    }

    /**
     * One need's count from none to well past its High, with the rest of the
     * year at Medium — "how many therapy sessions before the other plan wins?"
     *
     * @param  Collection<int, HealthMember>  $members
     * @param  Collection<int, HealthCareNeed>  $needs
     */
    private function needPath(Collection $members, Collection $needs, ?int $needId): ?HealthCurvePath
    {
        $need = $needs->firstWhere('id', $needId);
        if ($need === null) {
            return null;
        }

        $end = max(12, 2 * $need->high_count);
        $unit = $need->service->unit();
        $levels = ['low' => $need->low_count, 'medium' => $need->medium_count, 'high' => $need->high_count];

        return new HealthCurvePath(
            needsAt: function (float $t) use ($needs, $need): Collection {
                $need->medium_count = (int) $t;

                return $needs;
            },
            x: fn (float $t) => $t,
            top: fn () => (float) $end,
            level: HealthUsageLevel::Medium,
            integer: true,
            end: (float) $end,
            kneeStart: 1.0,
            resolution: 1.0,
            kneeSlack: 0.0,
            prices: null,
            knots: $levels['medium'] <= $end ? ['medium' => (float) $levels['medium']] : [],
            markers: null,
            unit: HealthCostCurve::COUNT,
            noun: $unit,
            origin: null,
            marks: $this->levelMarks(collect($levels)->filter(fn (int $n) => $n <= $end)->map(fn (int $n) => (float) $n)->all()),
            axisTitle: Str::ucfirst(Str::plural($unit)).' of '.$need->name.' in the year',
            caption: 'Each line is one plan. The dot is your Medium year; Low, Medium and High on the axis are this '
                .'need\'s own estimates.',
            intro: 'All other care is held at Medium.',
        );
    }

    /**
     * Low, Medium and High marked on the axis. Two levels on one x share a
     * mark ("Low/Medium") rather than printing over each other.
     *
     * @param  array<string, float>  $at  level => x
     * @return list<array{x: float, label: string}>
     */
    private function levelMarks(array $at): array
    {
        return collect($at)
            ->map(fn (float $x, string $level) => ['x' => round($x, 2), 'label' => HealthUsageLevel::from($level)->label()])
            ->groupBy(fn (array $mark) => (string) $mark['x'])
            ->map(fn ($same) => ['x' => $same->first()['x'], 'label' => $same->pluck('label')->implode('/')])
            ->values()->all();
    }

    /** One claim on $member; the path sets its amount at every point. */
    private function bill(HealthMember $member, int $i, ?HealthService $service): HealthCareNeed
    {
        $need = new HealthCareNeed([
            'name' => 'Billed care',
            'service' => $service ?? HealthService::Specialist,
            'low_count' => 1,
            'medium_count' => 1,
            'high_count' => 1,
            'sort_order' => -1,
        ]);
        $need->onHeadlineTerms = $service === null;
        $need->mergeCasts(['unit_cost' => 'float']);
        $need->unit_cost = 0.0;
        $need->id = -1 - $i;
        $need->member_id = $member->id;
        $need->setRelation('member', $member);
        $need->setRelation('prices', collect());

        return $need;
    }

    /**
     * The smallest t past which a plan's cost stops rising — its maximum
     * reached, or its coinsurance run out — or, with the path's slack, nearly
     * stops. Net cost never falls as care grows (an account dollar can offset
     * a care dollar, never more), so a bisection finds it.
     *
     * @param  callable(float): float  $cost
     */
    private function knee(callable $cost, HealthCurvePath $path): float
    {
        $ceiling = $cost($path->end);
        $floor = $cost(0.0);
        $ceiling -= max(0.005, $path->kneeSlack * ($ceiling - $floor));
        if ($floor >= $ceiling) {
            return 0.0;
        }

        // Double up to the first t that reaches the ceiling, then bisect back
        // — cheaper than bisecting the whole range.
        $low = 0.0;
        $high = $path->kneeStart;
        while ($high < $path->end && $cost($high) < $ceiling) {
            [$low, $high] = [$high, $high * 2];
        }
        while ($high - $low > $path->resolution) {
            $mid = round(($low + $high) / 2, 4);
            $cost($mid) >= $ceiling ? $high = $mid : $low = $mid;
        }

        return round(min($high, $path->end), 4);
    }

    /**
     * Which plans cost least, segment by segment along t. Where the answer
     * changes between two samples, the boundary is bisected on the calculator
     * itself, so "up to $6,200" is a figure the results table would agree with
     * rather than an interpolation. A whole-step path has every step sampled,
     * so its boundary is simply the first step the answer changes on.
     *
     * @param  list<int>  $planIds
     * @param  list<float>  $ts
     * @param  callable(int, float): float  $cost
     * @return list<array{plans: list<int>, from: float, to: ?float}> in t
     */
    private function regions(array $planIds, array $ts, callable $cost, HealthCurvePath $path): array
    {
        $cheapest = function (float $t) use ($planIds, $cost): array {
            $costs = array_combine($planIds, array_map(fn (int $id) => $cost($id, $t), $planIds));
            $min = min($costs);

            return array_values(array_keys(array_filter($costs, fn (float $c) => $c <= $min + 0.005)));
        };

        $regions = [];
        $current = $cheapest($ts[0]);
        $from = $ts[0];
        for ($i = 1, $n = count($ts); $i < $n; $i++) {
            $next = $cheapest($ts[$i]);
            if ($next === $current) {
                continue;
            }

            $low = $ts[$i - 1];
            $high = $ts[$i];
            if (! $path->integer) {
                while ($high - $low > $path->resolution) {
                    $mid = ($low + $high) / 2;
                    $cheapest($mid) === $current ? $low = $mid : $high = $mid;
                }
            }
            // A bill's boundary lands on a whole dollar. The next region is
            // read just past the boundary, never on it, where two lines that
            // cross are tied.
            $boundary = (float) ($path->resolution >= 0.5 ? round($high) : round($high, 4));

            $regions[] = ['plans' => $current, 'from' => $from, 'to' => $boundary];
            $current = $cheapest($high);
            $from = $boundary;
        }
        $regions[] = ['plans' => $current, 'from' => $from, 'to' => null];

        return $regions;
    }

    /**
     * The regions moved from t onto the axis. Two lines crossing exactly on a
     * sampled point tie there and nowhere else, which reads as a zero-width
     * region; those are dropped, the neighbours they separated merged, and
     * each start chained to the previous end.
     *
     * @param  list<array{plans: list<int>, from: float, to: ?float}>  $regions
     * @return list<array{plans: list<int>, from: float, to: ?float}>
     */
    private function onAxis(array $regions, HealthCurvePath $path): array
    {
        $kept = [];
        foreach ($regions as $region) {
            $region['from'] = round(($path->x)($region['from']), 2);
            $region['to'] = $region['to'] === null ? null : round(($path->x)($region['to']), $path->unit === HealthCostCurve::MONEY ? 0 : 2);
            if ($region['to'] !== null && $region['to'] - $region['from'] < 1) {
                continue;
            }
            if ($kept !== [] && end($kept)['plans'] === $region['plans']) {
                $kept[count($kept) - 1]['to'] = $region['to'];

                continue;
            }
            $region['from'] = $kept === [] ? $region['from'] : end($kept)['to'];
            $kept[] = $region;
        }

        return $kept;
    }

    /**
     * Each plan's own three estimates, placed on the axis at the covered care
     * they bill under that plan — a negotiated price can put the same visits
     * at a different spot under each — and at the net the results table
     * prints.
     *
     * @return array<int, array<string, array{x: float, y: float}>>
     */
    private function resultMarkers(HealthComparisonResult $result): array
    {
        $markers = [];
        foreach (array_keys($result->valid()) as $planId) {
            foreach (HealthUsageLevel::cases() as $level) {
                $estimate = $result->estimate($planId, $level->value);
                $billed = collect($estimate->lines)->filter(fn ($line) => $line->inPlan)->sum('billed');
                $markers[$planId][$level->value] = ['x' => round($billed, 2), 'y' => $estimate->net()];
            }
        }

        return $markers;
    }

    /** Round an axis end up to 1, 2, 2.5 or 5 times a power of ten. */
    private function niceCeiling(float $value): float
    {
        $magnitude = 10 ** floor(log10($value));
        foreach ([1, 2, 2.5, 5, 10] as $step) {
            if ($value <= $step * $magnitude) {
                return $step * $magnitude;
            }
        }

        return 10 * $magnitude;
    }
}
