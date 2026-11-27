<?php

namespace App\Services;

use App\Enums\HealthUsageLevel;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Services\Concerns\ReadsDecimalsAsFloats;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthCoverageChoice;
use App\Support\HealthSimulationOutcome;
use App\Support\RandomSource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * "How often does each plan come out cheapest?" — the comparison's year drawn
 * many times over, each coverage choice's net cost read off every draw (the
 * same draws for every choice, which is what makes their odds comparable), and the spread
 * reduced to percentiles and a share of wins. The Overview's last card, behind
 * a Run button.
 *
 * **Per-person years.** Each trial gives each person one draw q in [0, 1) —
 * how their year went — and every one of their needs reads its count at that
 * quantile, so a person's bad year is bad across all their care at once while
 * two people's years are independent. The household's own three counts are
 * the quantile curve: Low at the 10th percentile, Medium at the 50th, High at
 * the 90th, straight lines between and past them on the neighbouring slope,
 * never below zero. A fractional count rounds up with the probability of its
 * fraction, so the mean is not biased by rounding.
 *
 * **Events by chance.** A what-if with a yearly chance joins each trial with
 * that probability; one without is the what-if table's alone.
 *
 * **The engine is not a second one.** Every trial and plan is the
 * calculator's own estimate on copies of the needs with their Medium count
 * set — prepared once per plan, since only counts change between years, and
 * run once per trial; estimate() is exactly that pair. The draws are
 * seeded from the comparison's own fingerprint, so the same comparison always
 * gets the same answer. See the simulation rule in
 * docs/health-insurance-rules.md.
 */
class HealthYearSimulator
{
    use ReadsDecimalsAsFloats;

    /** Bump when the outcome's stored shape or the arithmetic behind it changes. */
    private const CACHE_VERSION = 'v2';

    public function __construct(private HealthPlanCostCalculator $calculator) {}

    /** The cached run for this comparison, or null with no plans or nobody covered. */
    public function run(HealthComparison $comparison): ?HealthSimulationOutcome
    {
        if ($comparison->members->isEmpty() || ! collect(HealthCoverageChoice::forComparison($comparison))->contains(fn ($c) => $c->isValid())) {
            return null;
        }

        $trials = max(2, (int) config('finuoso.health.simulation.trials'));
        $fingerprint = $this->fingerprint($comparison, $trials);
        $key = 'health-sim:'.self::CACHE_VERSION.':'.$comparison->user_id.':'.$fingerprint;

        if (($cached = HealthSimulationOutcome::fromArray(Cache::get($key))) !== null) {
            return $cached;
        }

        // 15 hex digits — 60 bits — stays a positive int and never a float.
        $outcome = $this->simulate($comparison, $trials, (int) hexdec(substr($fingerprint, 0, 15)));
        Cache::put($key, $outcome->toArray(), (int) config('finuoso.health.simulation.cache_ttl'));

        return $outcome;
    }

    /** One uncached run: query-free, so the unit tests build every case in memory. */
    public function simulate(HealthComparison $comparison, int $trials, int $seed): HealthSimulationOutcome
    {
        $random = new RandomSource($seed);
        $limits = IrsHealthLimits::forYear($comparison->plan_year);
        $members = $comparison->members;
        $fast = $this->readFast($comparison);
        $choices = array_filter(
            HealthCoverageChoice::forComparison($comparison, $comparison->plans->map(fn (HealthPlan $plan) => $this->readFast($plan))),
            fn (HealthCoverageChoice $choice) => $choice->isValid(),
        );

        // Each person's needs as copies, with the three counts read before
        // any trial writes the Medium column.
        $people = $members->map(fn (HealthMember $member) => $member->needs->map(fn (HealthCareNeed $need) => [
            'need' => $this->readFast($need)->setRelation('member', $member),
            'counts' => [$need->low_count, $need->medium_count, $need->high_count],
        ])->values())->values();
        $needs = $people->flatten(1)->pluck('need')->values();

        // Every event with a chance is in every year, its counts zeroed in
        // the years it does not happen — so the year can be prepared once.
        $events = $comparison->scenarios
            ->filter(fn (HealthScenario $scenario) => $scenario->chance_pct !== null && (float) $scenario->chance_pct > 0)
            ->map(fn (HealthScenario $scenario) => [
                'chance' => (float) $scenario->chance_pct / 100,
                'needs' => $scenario->needs($members->firstWhere('id', $scenario->member_id) ?? $scenario->member)
                    ->map(fn (HealthCareNeed $need) => ['need' => $need, 'count' => $need->medium_count])->all(),
            ])->values();
        $year = $needs->concat($events->flatMap(fn (array $event) => array_column($event['needs'], 'need')))->values();
        $prepared = array_map(fn (HealthCoverageChoice $choice) => $this->calculator->prepareChoice($fast, $choice, $year), $choices);

        $nets = array_fill_keys(array_keys($choices), []);
        $wins = array_fill_keys(array_keys($choices), 0.0);
        $withEvent = 0;

        for ($trial = 0; $trial < $trials; $trial++) {
            foreach ($people as $theirs) {
                $q = $random->float();
                foreach ($theirs as $walker) {
                    $walker['need']->medium_count = $this->drawCount($random, $walker['counts'], $q);
                }
            }

            $drawn = false;
            foreach ($events as $event) {
                $happens = $random->float() < $event['chance'];
                foreach ($event['needs'] as $item) {
                    $item['need']->medium_count = $happens ? $item['count'] : 0;
                }
                $drawn = $drawn || $happens;
            }
            $withEvent += $drawn ? 1 : 0;

            $costs = [];
            foreach ($prepared as $id => $choice) {
                $costs[$id] = $nets[$id][] = $this->calculator
                    ->runChoice($choice, HealthUsageLevel::Medium, $limits)
                    ->net();
            }
            $min = min($costs);
            $winners = array_keys(array_filter($costs, fn (float $c) => $c <= $min + 0.005));
            foreach ($winners as $id) {
                $wins[$id] += 1 / count($winners);
            }
        }

        $plansOut = [];
        foreach ($nets as $id => $values) {
            sort($values);
            $plansOut[$id] = [
                'p10' => $this->percentile($values, 0.10),
                'p25' => $this->percentile($values, 0.25),
                'p50' => $this->percentile($values, 0.50),
                'p75' => $this->percentile($values, 0.75),
                'p90' => $this->percentile($values, 0.90),
                'mean' => round(array_sum($values) / $trials, 2),
                'wins' => round($wins[$id] / $trials, 4),
            ];
        }

        return HealthSimulationOutcome::make(
            $plansOut,
            array_map(fn (HealthCoverageChoice $choice) => $choice->name, $choices),
            $trials,
            $events->count(),
            round($withEvent / $trials, 4),
        );
    }

    /**
     * One need's count for a person whose year landed at quantile q: the
     * piecewise-linear curve through (0.1, Low), (0.5, Medium), (0.9, High),
     * extended past both ends on the neighbouring slope and floored at zero,
     * then rounded up with the probability of its fraction.
     *
     * @param  array{0: int, 1: int, 2: int}  $counts
     */
    public static function countAt(array $counts, float $q): float
    {
        [$low, $medium, $high] = $counts;
        $value = $q <= 0.5
            ? $low + ($medium - $low) * ($q - 0.1) / 0.4
            : $medium + ($high - $medium) * ($q - 0.5) / 0.4;

        return max(0.0, $value);
    }

    /** @param array{0: int, 1: int, 2: int} $counts */
    private function drawCount(RandomSource $random, array $counts, float $q): int
    {
        $value = self::countAt($counts, $q);
        $whole = (int) floor($value);
        $fraction = $value - $whole;

        // No draw at all when there is nothing to round: a need counted the
        // same at every level spends no randomness, so adding one does not
        // reshuffle every other person's years.
        return $fraction < 1e-9 ? $whole : $whole + ($random->float() < $fraction ? 1 : 0);
    }

    /**
     * Linear interpolation between the order statistics either side of the
     * rank — numpy's and every spreadsheet's definition, as the retirement
     * simulation uses.
     *
     * @param  list<float>  $sorted
     */
    private function percentile(array $sorted, float $q): float
    {
        $n = count($sorted);
        $rank = $q * ($n - 1);
        $lower = (int) floor($rank);
        $upper = min($n - 1, $lower + 1);

        return round($sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($rank - $lower), 2);
    }

    /** Everything a run reads, hashed: change any input and the cache misses and the seed moves. */
    private function fingerprint(HealthComparison $comparison, int $trials): string
    {
        $rows = fn (Collection $models) => $models->map(fn ($model) => $model->getAttributes())->values()->all();

        return hash('sha256', (string) json_encode([
            $comparison->only(['plan_year', 'federal_rate_pct', 'state_rate_pct', 'fica_applies', 'pay_periods', 'hsa_catch_up']),
            $rows($comparison->plans),
            $rows($comparison->members),
            $comparison->members->map(fn (HealthMember $member) => [
                $rows($member->needs),
                $member->needs->map(fn (HealthCareNeed $need) => $rows($need->prices))->all(),
            ])->all(),
            $rows($comparison->scenarios),
            $comparison->relationLoaded('coverageOptions') ? $comparison->coverageOptions->map(fn ($option) => [
                $option->getAttributes(), $rows($option->assignments),
            ])->all() : [],
            $trials,
        ]));
    }
}
