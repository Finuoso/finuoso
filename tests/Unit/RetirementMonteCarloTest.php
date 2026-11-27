<?php

namespace Tests\Unit;

use App\Enums\MilestoneAnchor;
use App\Enums\RiskProfile;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Retirement\MilestoneTimeline;
use App\Services\RetirementMonteCarlo;
use App\Services\RetirementProjector;
use App\Support\RandomSource;
use App\Support\RetirementAssumptions;
use App\Support\RetirementCourse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * The sampled half of the engine: one course run against a thousand simulated
 * markets, reduced to a percentile fan and a success rate.
 *
 * The first test is the load-bearing one, and it is the same *kind* of test
 * RetirementDrawdownTest opens with. There, basis() must reproduce simulate().
 * Here, a run at **zero volatility** must reproduce simulate() too — with no
 * shocks every path is the deterministic walk, so all three percentiles have to
 * collapse onto it exactly. That is what proves the shock is wired into the walk
 * without disturbing anything else in it, and nothing else in the suite would
 * notice if a stray term crept in.
 */
class RetirementMonteCarloTest extends TestCase
{
    private RetirementMonteCarlo $monteCarlo;

    private RetirementProjector $projector;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projector = new RetirementProjector;
        $this->monteCarlo = new RetirementMonteCarlo($this->projector);
        $this->today = Carbon::create(2026, 7, 6);

        // The cache key is scoped by user, so a run needs one — but not a stored
        // one. No test in this file touches the database, which is the same
        // footing RetirementDrawdownTest stands on: the engine takes models and
        // answers arithmetic, and giving it a migration to wait for would only
        // make it slower to run.
        Auth::setUser((new User)->forceFill(['id' => 1]));

        // A fifth of production's thousand. Every property below — the
        // percentiles not crossing, a wider σ widening the fan, a pension
        // lifting the success rate — is a property of the *method* and holds at
        // any trial count; a thousand buys smoothness on screen, which no
        // assertion here reads. It is the difference between this file taking
        // ten seconds and two.
        config()->set('finuoso.retirement.monte_carlo.trials', 200);
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function accounts(array $rows): Collection
    {
        return collect($rows)->map(fn (array $row, int $i) => (new RetirementAccount)->forceFill($row + [
            'id' => $i + 1,
            'name' => 'Account '.($i + 1),
            'balance' => 0,
            'monthly_contribution' => 0,
            'employer_match_monthly' => 0,
            'expected_return_pct' => 6,
        ]))->values();
    }

    private function assumptions(int $toRetirement = 300, int $horizon = 600): RetirementAssumptions
    {
        return RetirementAssumptions::make(
            monthsToRetirement: $toRetirement,
            horizonMonths: $horizon,
            returnPct: null,
            postRetirementReturnPct: 5.0,
            spendGrowthPct: 2.5,
        );
    }

    private function course(
        float $volatility = 10.0,
        float $drawdownVolatility = 6.0,
        ?RetirementAssumptions $assumptions = null,
        ?MilestoneTimeline $timeline = null,
        string $key = 'current',
    ): RetirementCourse {
        $assumptions ??= $this->assumptions();

        return new RetirementCourse(
            key: $key,
            label: 'Current course',
            slot: 1,
            assumptions: $assumptions,
            timeline: $timeline ?? MilestoneTimeline::empty(),
            returnPct: 6.0,
            volatility: $volatility,
            drawdownVolatility: $drawdownVolatility,
        );
    }

    /**
     * The oracle. With σ of zero there is nothing to sample, so every one of the
     * thousand paths is the deterministic walk and each percentile is that walk.
     * A divergence here means the shock has leaked into a term it does not
     * belong in.
     */
    public function test_zero_volatility_reproduces_the_deterministic_walk(): void
    {
        $accounts = $this->accounts([
            ['balance' => 120000, 'expected_return_pct' => 6.5, 'employer_match_monthly' => 150],
            ['balance' => 45000, 'expected_return_pct' => 5.0],
        ]);

        $assumptions = $this->assumptions();
        $course = $this->course(volatility: 0.0, drawdownVolatility: 0.0, assumptions: $assumptions);

        $walk = $this->projector->simulate($accounts, $assumptions, 1200.0, 60000.0);
        $outcome = $this->monteCarlo->run($course, $accounts, 1200.0, 60000.0, 2026);

        foreach ($walk['years'] as $k => $expected) {
            $this->assertEqualsWithDelta($expected, $outcome->p10[$k], 0.01, "p10 at year {$k}");
            $this->assertEqualsWithDelta($expected, $outcome->p50[$k], 0.01, "p50 at year {$k}");
            $this->assertEqualsWithDelta($expected, $outcome->p90[$k], 0.01, "p90 at year {$k}");
        }
    }

    /**
     * The oracle's companion, and the one that pins ReturnSequence's drift.
     *
     * With σ of zero the fan collapses onto the deterministic walk; the harder
     * property is that with a *real* σ the fan stays centered on it. The stated
     * return is the rate the money compounds at everywhere else in this app, so
     * the median simulated future has to grow at that rate too — which means the
     * draws are centered at μ + σ²/2 rather than at μ. Drawn at μ, the median
     * lands about 15% low over forty years, and the fan sags beneath the very
     * line it is meant to straddle.
     *
     * Accumulation-only and long, because the effect compounds and that is where
     * it is cleanest to read. The 8% tolerance separates the two readings with
     * room to spare — the defect is 15%, the residual of the first-order
     * correction about 2% — while absorbing what 200 trials cost in noise.
     */
    public function test_the_median_future_grows_at_the_stated_rate(): void
    {
        $accounts = $this->accounts([['balance' => 200000, 'expected_return_pct' => 7.0]]);

        // 40 years of contributing and no drawdown at all: horizon == retirement.
        $assumptions = $this->assumptions(toRetirement: 480, horizon: 480);
        $course = $this->course(volatility: 10.0, drawdownVolatility: 10.0, assumptions: $assumptions);

        $walk = $this->projector->simulate($accounts, $assumptions, 1000.0, 0.0);
        $outcome = $this->monteCarlo->run($course, $accounts, 1000.0, 0.0, 2026);

        $k = count($walk['years']) - 1;

        $this->assertEqualsWithDelta(
            $walk['years'][$k],
            $outcome->p50[$k],
            $walk['years'][$k] * 0.08,
            'the median future should grow at the rate the account states',
        );
    }

    /**
     * A fan the reader can be told a number from has to give the same number
     * twice. Checked across a fresh service *and* a fresh cache, so this is
     * really the seeding rather than the memo.
     */
    public function test_the_same_question_gets_the_same_answer(): void
    {
        $accounts = $this->accounts([['balance' => 100000, 'expected_return_pct' => 6.5]]);
        $course = $this->course();

        $first = $this->monteCarlo->run($course, $accounts, 900.0, 48000.0, 2026);

        cache()->flush();

        $second = (new RetirementMonteCarlo($this->projector))
            ->run($course, $accounts, 900.0, 48000.0, 2026);

        $this->assertSame($first->p10, $second->p10);
        $this->assertSame($first->p50, $second->p50);
        $this->assertSame($first->p90, $second->p90);
        $this->assertSame($first->successRate, $second->successRate);
    }

    public function test_the_percentiles_never_cross(): void
    {
        $accounts = $this->accounts([['balance' => 80000, 'expected_return_pct' => 7.0]]);

        $outcome = $this->monteCarlo->run($this->course(), $accounts, 1000.0, 55000.0, 2026);

        foreach ($outcome->p50 as $k => $median) {
            $this->assertGreaterThanOrEqual($outcome->p10[$k], $median, "p50 below p10 at year {$k}");
            $this->assertGreaterThanOrEqual($median, $outcome->p90[$k], "p90 below p50 at year {$k}");
        }
    }

    /**
     * The whole point of stating a σ. A riskier course must produce a wider fan
     * at the same figures — if it did not, the volatility table would be
     * decorative.
     */
    public function test_a_higher_volatility_widens_the_fan(): void
    {
        $accounts = $this->accounts([['balance' => 100000, 'expected_return_pct' => 6.5]]);

        $calm = $this->monteCarlo->run($this->course(volatility: 5.0), $accounts, 1000.0, 50000.0, 2026);
        $wild = $this->monteCarlo->run($this->course(volatility: 18.0), $accounts, 1000.0, 50000.0, 2026);

        $k = 25; // the retirement year on these assumptions

        $this->assertGreaterThan(
            $calm->p90[$k] - $calm->p10[$k],
            $wild->p90[$k] - $wild->p10[$k],
        );
    }

    /**
     * A milestone is written once and obeyed by every walk, including a sampled
     * one — the property ProjectionState exists to give. A pension starting at
     * retirement must lift the share of futures that survive.
     */
    public function test_a_milestone_is_obeyed_by_every_sampled_path(): void
    {
        $accounts = $this->accounts([['balance' => 150000, 'expected_return_pct' => 6.5]]);
        $assumptions = $this->assumptions();

        $bare = $this->monteCarlo->run(
            $this->course(assumptions: $assumptions, key: 'bare'),
            $accounts,
            600.0,
            60000.0,
            2026,
        );

        $withPension = $this->monteCarlo->run(
            $this->course(
                assumptions: $assumptions,
                timeline: $this->timelineWithPension($assumptions),
                key: 'pension',
            ),
            $accounts,
            600.0,
            60000.0,
            2026,
        );

        $this->assertGreaterThan($bare->successRate, $withPension->successRate);
    }

    public function test_a_pot_that_cannot_fail_succeeds_every_time(): void
    {
        $accounts = $this->accounts([['balance' => 40000000, 'expected_return_pct' => 6.5]]);

        $outcome = $this->monteCarlo->run($this->course(), $accounts, 0.0, 24000.0, 2026);

        $this->assertSame(1.0, $outcome->successRate);
        $this->assertNull($outcome->medianDepletionYear);
        $this->assertNull($outcome->earlyDepletionYear);
    }

    public function test_a_pot_that_cannot_last_fails_every_time(): void
    {
        $accounts = $this->accounts([['balance' => 1000, 'expected_return_pct' => 4.0]]);

        $outcome = $this->monteCarlo->run($this->course(), $accounts, 0.0, 90000.0, 2026);

        $this->assertSame(0.0, $outcome->successRate);
        $this->assertNotNull($outcome->medianDepletionYear);
        $this->assertNotNull($outcome->earlyDepletionYear);
        $this->assertLessThanOrEqual($outcome->medianDepletionYear, $outcome->earlyDepletionYear);
    }

    /**
     * The trial count is even by construction, because a trial is half of an
     * antithetic pair and an unpaired draw is the very sampling error the
     * pairing exists to cancel.
     */
    public function test_trials_are_run_in_antithetic_pairs(): void
    {
        config()->set('finuoso.retirement.monte_carlo.trials', 101);

        $accounts = $this->accounts([['balance' => 50000, 'expected_return_pct' => 6.0]]);
        $outcome = $this->monteCarlo->run($this->course(), $accounts, 500.0, 40000.0, 2026);

        $this->assertSame(100, $outcome->trials);
    }

    /**
     * Two users asking the same question must not share a cache entry, even
     * though the answer would agree — a shared key is one schema change away
     * from being a cross-tenant read. White-box because the property is in the
     * key rather than in anything the return value can show.
     */
    public function test_the_cache_key_is_scoped_to_the_user_and_to_the_inputs(): void
    {
        $accounts = $this->accounts([['balance' => 100000, 'expected_return_pct' => 6.5]]);
        $course = $this->course();

        $key = function () use ($course, $accounts): string {
            $method = new \ReflectionMethod($this->monteCarlo, 'cacheKey');

            return $method->invoke($this->monteCarlo, $course, $accounts, 900.0, 48000.0);
        };

        $mine = $key();

        Auth::setUser((new User)->forceFill(['id' => 2]));

        $this->assertNotSame($mine, $key(), 'two users must not share a key');

        $moved = (new \ReflectionMethod($this->monteCarlo, 'cacheKey'))
            ->invoke($this->monteCarlo, $course, $accounts, 901.0, 48000.0);

        $this->assertNotSame($key(), $moved, 'a moved slider must not hit the same entry');

        $richer = (new \ReflectionMethod($this->monteCarlo, 'cacheKey'))->invoke(
            $this->monteCarlo,
            $course,
            $this->accounts([['balance' => 100001, 'expected_return_pct' => 6.5]]),
            900.0,
            48000.0,
        );

        $this->assertNotSame($key(), $richer, 'an edited account must not hit the same entry');
    }

    /**
     * The fallback for a course that states no mix at all — the current course,
     * whose accounts carry only typed rates.
     *
     * It reads the σ of the mix that *earns* that rate now, rather than
     * interpolating between three preset (return, σ) pairs as it did while those
     * tables existed. The endpoints therefore fall out of the asset table rather
     * than being clamped by hand: nothing reachable earns more than all-stocks or
     * less than all-cash.
     */
    public function test_volatility_is_the_sigma_of_the_mix_that_earns_that_return(): void
    {
        // An all-bond portfolio, and an all-stock one.
        $this->assertEqualsWithDelta(8.0, RiskProfile::volatilityForReturn(4.0), 0.001);
        $this->assertEqualsWithDelta(16.5, RiskProfile::volatilityForReturn(9.0), 0.001);

        // Between them, a stock/bond blend with no cash: 6.5% is exactly half
        // way, so 50/50, which is what a Moderate strategy at retirement holds
        // before its cash buffer.
        $this->assertEqualsWithDelta(9.693, RiskProfile::volatilityForReturn(6.5), 0.001);

        // Below what bonds alone earn, a bond/cash blend rather than a negative
        // share of anything.
        $this->assertEqualsWithDelta(1.0, RiskProfile::volatilityForReturn(3.0), 0.001);

        // Past either end the answer is that endpoint's own σ. No hand-written
        // clamp: the bound is a portfolio, so there is nowhere further to go.
        $this->assertEqualsWithDelta(16.5, RiskProfile::volatilityForReturn(30.0), 0.001);
        $this->assertEqualsWithDelta(1.0, RiskProfile::volatilityForReturn(-3.0), 0.001);
    }

    public function test_a_strategy_resolves_volatility_from_its_mix_then_its_profile(): void
    {
        // A preset reads the glide path at the horizon it is asked for, so the
        // *same* strategy is drawn against a different σ for a thirty-year-old
        // than for someone retiring now. That is the whole change.
        $preset = (new RetirementStrategy)->forceFill(['risk_profile' => RiskProfile::Aggressive]);
        $this->assertEqualsWithDelta(16.5, $preset->volatility(25), 0.001, 'all shares, far out');
        $this->assertEqualsWithDelta(11.616, $preset->volatility(0), 0.001, 'at retirement');

        // A stated mix answers directly and ignores the horizon, through the
        // same blend an account's own resolvedVolatility() uses — so a strategy
        // describing itself as 70/25/5 and an account describing itself the same
        // way are drawn against one σ.
        $custom = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Custom,
            'allocation' => ['stocks' => 70, 'bonds' => 25, 'cash' => 5],
        ]);
        $this->assertEqualsWithDelta(12.014, $custom->volatility(25), 0.001);
        $this->assertEqualsWithDelta(12.014, $custom->volatility(0), 0.001, 'a stated mix does not glide');

        // A stored mix outranks the profile's path, which is only reachable from
        // a factory: the controller nulls both mixes for a preset.
        $overridden = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Conservative,
            'allocation' => ['stocks' => 90, 'bonds' => 10, 'cash' => 0],
        ]);
        $this->assertEqualsWithDelta(14.991, $overridden->volatility(25), 0.001);

        // Custom with only a rate sits on no path at all and falls through to
        // the curve, rather than to a zero that would draw a fan with no width.
        $bare = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => 6.5,
        ]);
        $this->assertEqualsWithDelta(9.693, $bare->volatility(25), 0.001);
    }

    /**
     * The drawdown σ is the same question asked of the other side of the
     * retirement date, and until the mix existed it had only one answer: the
     * curve, read at whatever rate the pot was assumed to earn. That inference
     * cannot tell a bond-heavy pot from a stock-heavy one assumed at the same
     * rate, which is the whole objection the allocation rule makes about
     * accounts, applied here.
     */
    public function test_a_stated_drawdown_mix_answers_ahead_of_the_curve(): void
    {
        // A Custom strategy sits on no glide path, so without a stated drawdown
        // mix it has only the curve. With one, both the rate and the σ come off
        // it and cannot disagree about which way risk went.
        $safer = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => 7.0,
            'post_retirement_allocation' => ['stocks' => 30, 'bonds' => 60, 'cash' => 10],
        ]);
        $this->assertEqualsWithDelta(7.3946, $safer->drawdownVolatility(0), 0.001);
        $this->assertEqualsWithDelta(5.4, $safer->postRetirementReturn(0), 0.001);

        // A stored post-retirement *rate* still wins over the mix, the override
        // order expectedReturn() uses on the accumulation side.
        $typed = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => 7.0,
            'post_retirement_return_pct' => 4.0,
            'post_retirement_allocation' => ['stocks' => 30, 'bonds' => 60, 'cash' => 10],
        ]);
        $this->assertEqualsWithDelta(4.0, $typed->postRetirementReturn(0), 0.001);
        // The σ still comes off the mix: a typed rate is a claim about return,
        // and says nothing about how much that return bounces.
        $this->assertEqualsWithDelta(7.3946, $typed->drawdownVolatility(0), 0.001);

        // Nothing stated at all: the accumulation rate carries through, on the
        // assumption the allocation does not change at retirement, and σ is the
        // curve at that rate.
        $bare = (new RetirementStrategy)->forceFill([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => 7.0,
        ]);
        $this->assertEqualsWithDelta(7.0, $bare->postRetirementReturn(0), 0.001);
        $this->assertEqualsWithDelta(10.8515, $bare->drawdownVolatility(0), 0.001);
    }

    /**
     * A **preset** needs no drawdown mix stored, because the glide path already
     * says where it lands. That is what replaced the deleted
     * postRetirementReturn() table, whose three figures were exactly the
     * accumulation returns minus 1, 2 and 3.
     *
     * Horizon-free on purpose: the landing point is seven years past retirement
     * wherever that falls, so it is the same answer for a thirty-year-old and a
     * sixty-year-old holding the same preset. Only the *accumulation* half of a
     * preset glides.
     */
    public function test_a_preset_lands_on_the_glide_paths_end_without_storing_one(): void
    {
        $moderate = (new RetirementStrategy)->forceFill(['risk_profile' => RiskProfile::Moderate]);

        // 30/50/20, the landing point.
        $this->assertEqualsWithDelta(5.3, $moderate->postRetirementReturn(25), 0.001);
        $this->assertEqualsWithDelta(5.3, $moderate->postRetirementReturn(0), 0.001, 'the landing does not glide');
        $this->assertEqualsWithDelta(6.8178, $moderate->drawdownVolatility(25), 0.001);

        // And a bolder preset lands bolder, holding more shares into drawdown.
        $aggressive = (new RetirementStrategy)->forceFill(['risk_profile' => RiskProfile::Aggressive]);

        $this->assertGreaterThan(
            $moderate->postRetirementReturn(0),
            $aggressive->postRetirementReturn(0),
        );
    }

    /**
     * The generator is the app's own, not PHP's, so that seeding it reproducibly
     * costs nothing outside this object. These bounds are loose on purpose —
     * they catch a broken generator (all zeros, a stuck bit, sign extension)
     * without pinning a distribution to a tolerance that would flake.
     */
    public function test_the_random_source_is_normal_and_reproducible(): void
    {
        $draw = function (int $seed): array {
            $random = new RandomSource($seed);
            $values = [];

            for ($i = 0; $i < 20000; $i++) {
                $values[] = $random->normal();
            }

            return $values;
        };

        $a = $draw(42);
        $this->assertSame($a, $draw(42), 'the same seed must give the same stream');
        $this->assertNotSame($a, $draw(43), 'neighboring seeds must not correlate');

        $mean = array_sum($a) / count($a);
        $variance = array_sum(array_map(fn (float $x): float => ($x - $mean) ** 2, $a)) / count($a);

        $this->assertEqualsWithDelta(0.0, $mean, 0.05);
        $this->assertEqualsWithDelta(1.0, sqrt($variance), 0.05);
        $this->assertGreaterThan(3.0, max($a), 'a normal has tails');
        $this->assertLessThan(-3.0, min($a));
    }

    private function timelineWithPension(RetirementAssumptions $assumptions): MilestoneTimeline
    {
        $plan = (new RetirementPlan)->forceFill([
            'birth_date' => '1986-07-06',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'spend_growth_pct' => 2.5,
        ]);

        $milestone = (new RetirementMilestone)->forceFill([
            'id' => 1,
            'type' => 'income_stream',
            'anchor' => MilestoneAnchor::Retirement,
            'anchor_offset' => 0,
            'sort_order' => 0,
            'params' => ['monthly_amount' => 2500, 'growth_pct' => 0],
        ]);

        return MilestoneTimeline::build(
            collect([$milestone]),
            app(MilestoneRegistry::class),
            new MilestoneContext($this->today, $plan, $assumptions),
        );
    }
}
