<?php

namespace Tests\Unit;

use App\Enums\MilestoneAnchor;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Retirement\MilestoneTimeline;
use App\Retirement\ProjectionState;
use App\Services\RetirementProjector;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * What each milestone kind does, and when.
 *
 * The arithmetic these tests pin is checked *against the trajectory* by
 * RetirementDrawdownTest, which proves basis() and simulate() agree with every
 * kind in play. What is left — and what lives here — is whether each handler
 * turns the knob it says it does, and whether the timeline puts it at the month
 * the reader named.
 */
class RetirementMilestoneTest extends TestCase
{
    private RetirementProjector $projector;

    private MilestoneRegistry $registry;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projector = new RetirementProjector;
        $this->registry = app(MilestoneRegistry::class);
        $this->today = Carbon::create(2026, 7, 6);
    }

    // ---------------------------------------------------------------- helpers

    private function plan(array $attributes = []): RetirementPlan
    {
        return (new RetirementPlan)->forceFill($attributes + [
            'birth_date' => '1986-07-06', // exactly 40 on $this->today
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'target_amount' => 1000000,
            'spend_growth_pct' => 2.5,
        ]);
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
        ]));
    }

    private function assumptions(array $overrides = []): RetirementAssumptions
    {
        return RetirementAssumptions::make(
            monthsToRetirement: $overrides['months'] ?? 300,
            horizonMonths: $overrides['horizon'] ?? 600,
            returnPct: $overrides['return'] ?? null,
            postRetirementReturnPct: $overrides['post'] ?? 4.5,
            spendGrowthPct: $overrides['growth'] ?? 2.5,
        );
    }

    private function context(?RetirementAssumptions $assumptions = null, int $month = 0): MilestoneContext
    {
        return new MilestoneContext(
            $this->today,
            $this->plan(),
            $assumptions ?? $this->assumptions(),
            $month,
        );
    }

    /** @param  array<string, mixed>  $params */
    private function milestone(
        string $type,
        array $params,
        MilestoneAnchor $anchor = MilestoneAnchor::Age,
        int $offset = 70,
        int $sort = 0,
        int $id = 1,
    ): RetirementMilestone {
        return (new RetirementMilestone)->forceFill([
            'id' => $id,
            'user_id' => 1,
            'strategy_id' => null,
            'type' => $type,
            'anchor' => $anchor,
            'anchor_offset' => $offset,
            'sort_order' => $sort,
            'params' => $params,
        ]);
    }

    /** @param  list<RetirementMilestone>  $milestones */
    private function timeline(array $milestones, ?RetirementAssumptions $assumptions = null): MilestoneTimeline
    {
        return MilestoneTimeline::build(
            collect($milestones),
            $this->registry,
            $this->context($assumptions),
        );
    }

    private function state(Collection $accounts, ?RetirementAssumptions $assumptions = null): ProjectionState
    {
        $assumptions ??= $this->assumptions();

        return ProjectionState::seed(
            $accounts,
            $assumptions,
            array_fill(0, $accounts->count(), 1 / max(1, $accounts->count())),
        );
    }

    // ----------------------------------------------------- allocation shift

    public function test_an_allocation_shift_moves_the_stated_share(): void
    {
        $accounts = $this->accounts([
            ['balance' => 100000, 'expected_return_pct' => 8],
            ['balance' => 20000, 'expected_return_pct' => 3],
        ]);

        $state = $this->state($accounts);

        $this->registry->get('allocation_shift')->apply($state, [
            'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 40,
        ], $this->context());

        $this->assertEqualsWithDelta(60000.0, $state->a[0], 0.001);
        $this->assertEqualsWithDelta(60000.0, $state->a[1], 0.001);
    }

    public function test_a_shift_into_a_new_account_gives_it_its_own_rate_and_no_contribution(): void
    {
        $accounts = $this->accounts([['balance' => 200000, 'monthly_contribution' => 800, 'employer_match_monthly' => 200]]);
        $state = $this->state($accounts);

        $this->registry->get('allocation_shift')->apply($state, [
            'from_account_id' => 1, 'to_name' => 'Short bonds', 'to_return_pct' => 2.5, 'percent' => 25,
        ], $this->context());

        $this->assertSame('Short bonds', $state->names[1]);
        $this->assertEqualsWithDelta(50000.0, $state->a[1], 0.001);
        $this->assertEqualsWithDelta(0.025 / 12, $state->rates[1], 1e-12);

        // A reallocation moves money that is already there. Redirecting new
        // money as well is a second statement the reader has not made.
        $this->assertSame(0.0, $state->weights[1]);
        $this->assertSame(0.0, $state->matchRate[1]);
        $this->assertSame(0.0, $state->matchCap[1]);
    }

    public function test_a_shift_after_retirement_moves_nothing_and_says_so(): void
    {
        $accounts = $this->accounts([['balance' => 100000], ['balance' => 0]]);
        $state = $this->state($accounts);
        $state->merge();

        $pot = $state->poolA;

        $this->registry->get('allocation_shift')->apply($state, [
            'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 50,
        ], $this->context(month: 400));

        $this->assertSame($pot, $state->poolA);

        $notices = $this->registry->get('allocation_shift')->notices($accounts, [
            'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 50,
        ], $this->context(month: 400));

        $this->assertStringContainsString('one pot', $notices[0]);
        $this->assertStringContainsString('rate change', $notices[0]);
    }

    public function test_a_shift_naming_a_deleted_account_does_nothing(): void
    {
        $accounts = $this->accounts([['balance' => 100000]]);
        $state = $this->state($accounts);

        $this->registry->get('allocation_shift')->apply($state, [
            'from_account_id' => 99, 'to_account_id' => 1, 'percent' => 50,
        ], $this->context());

        $this->assertEqualsWithDelta(100000.0, $state->a[0], 0.001);
        $this->assertStringContainsString(
            'no longer exists',
            $this->registry->get('allocation_shift')->summary($accounts, [
                'from_account_id' => 99, 'to_account_id' => 1, 'percent' => 50,
            ]),
        );
    }

    // --------------------------------------------------------- return change

    public function test_a_return_change_with_no_account_moves_every_rate(): void
    {
        $accounts = $this->accounts([
            ['balance' => 10000, 'expected_return_pct' => 8],
            ['balance' => 10000, 'expected_return_pct' => 3],
        ]);

        $state = $this->state($accounts);

        $this->registry->get('return_change')->apply($state, ['account_id' => null, 'return_pct' => 4], $this->context());

        $this->assertEqualsWithDelta(0.04 / 12, $state->rates[0], 1e-12);
        $this->assertEqualsWithDelta(0.04 / 12, $state->rates[1], 1e-12);
    }

    /**
     * The distinction that separates degrading from surprising: a named account
     * that has gone must not fall through to "every account", which is a much
     * larger change than the one that was asked for.
     */
    public function test_a_return_change_naming_a_deleted_account_does_not_hit_the_others(): void
    {
        $accounts = $this->accounts([
            ['balance' => 10000, 'expected_return_pct' => 8],
            ['balance' => 10000, 'expected_return_pct' => 3],
        ]);

        $state = $this->state($accounts);

        $this->registry->get('return_change')->apply($state, ['account_id' => 99, 'return_pct' => 1], $this->context());

        $this->assertEqualsWithDelta(0.08 / 12, $state->rates[0], 1e-12);
        $this->assertEqualsWithDelta(0.03 / 12, $state->rates[1], 1e-12);
    }

    public function test_a_return_change_after_retirement_moves_the_pot(): void
    {
        $accounts = $this->accounts([['balance' => 100000]]);
        $state = $this->state($accounts);
        $state->merge();

        $this->registry->get('return_change')->apply($state, ['account_id' => 1, 'return_pct' => 3], $this->context(month: 400));

        $this->assertEqualsWithDelta(0.03 / 12, $state->drawdownRate, 1e-12);
    }

    // ---------------------------------------------------------------- one-off

    public function test_a_one_off_inflates_only_when_asked(): void
    {
        $accounts = $this->accounts([['balance' => 0]]);

        $flat = $this->state($accounts);
        $this->registry->get('one_off')->apply($flat, ['amount' => 100000, 'inflate' => false], $this->context(month: 120));
        $this->assertEqualsWithDelta(100000.0, $flat->a[0], 0.001);

        $grown = $this->state($accounts);
        $this->registry->get('one_off')->apply($grown, ['amount' => 100000, 'inflate' => true], $this->context(month: 120));
        $this->assertEqualsWithDelta(100000 * pow(1.025, 10), $grown->a[0], 0.01);
    }

    public function test_an_unnamed_one_off_splits_by_contribution_weight(): void
    {
        $accounts = $this->accounts([['balance' => 0], ['balance' => 0]]);

        $state = ProjectionState::seed($accounts, $this->assumptions(), [0.75, 0.25]);
        $this->registry->get('one_off')->apply($state, ['amount' => 40000], $this->context());

        $this->assertEqualsWithDelta(30000.0, $state->a[0], 0.001);
        $this->assertEqualsWithDelta(10000.0, $state->a[1], 0.001);
    }

    /**
     * The same rule the debt lump sum follows: money aimed at something that is
     * gone goes nowhere, rather than quietly landing on the others. Redirecting
     * it would be a surprise, not a degradation.
     */
    public function test_a_one_off_naming_a_deleted_account_spends_nothing_anywhere(): void
    {
        $accounts = $this->accounts([['balance' => 5000], ['balance' => 5000]]);
        $state = $this->state($accounts);

        $this->registry->get('one_off')->apply($state, ['amount' => 40000, 'account_id' => 99], $this->context());

        $this->assertEqualsWithDelta(5000.0, $state->a[0], 0.001);
        $this->assertEqualsWithDelta(5000.0, $state->a[1], 0.001);
    }

    // ---------------------------------------------------------- income stream

    public function test_an_income_stream_makes_the_pot_last_longer(): void
    {
        $accounts = $this->accounts([['balance' => 700000, 'expected_return_pct' => 5]]);
        $assumptions = $this->assumptions(['months' => 0, 'horizon' => 360]);

        $without = $this->projector->simulate($accounts, $assumptions, 0.0, 60000.0);
        $with = $this->projector->simulate($accounts, $assumptions, 0.0, 60000.0, $this->timeline([
            $this->milestone('income_stream', ['monthly_amount' => 2500, 'growth_pct' => 0],
                MilestoneAnchor::Retirement, 0),
        ], $assumptions));

        $this->assertNotNull($without['depleted_month']);
        $this->assertTrue(
            $with['depleted_month'] === null || $with['depleted_month'] > $without['depleted_month'],
            'income should push the depletion month out or remove it',
        );
    }

    public function test_an_income_stream_stops_when_it_is_told_to(): void
    {
        // Deliberately a pot that outlives the horizon either way: two depleted
        // curves both end at zero and would agree while saying nothing.
        $accounts = $this->accounts([['balance' => 1500000, 'expected_return_pct' => 4]]);
        $assumptions = $this->assumptions(['months' => 0, 'horizon' => 360]);

        $forever = $this->projector->simulate($accounts, $assumptions, 0.0, 40000.0, $this->timeline([
            $this->milestone('income_stream', ['monthly_amount' => 1500, 'growth_pct' => 0],
                MilestoneAnchor::Retirement, 0),
        ], $assumptions));

        $ending = $this->projector->simulate($accounts, $assumptions, 0.0, 40000.0, $this->timeline([
            $this->milestone('income_stream', [
                'monthly_amount' => 1500, 'growth_pct' => 0,
                'end_anchor' => 'age', 'end_offset' => 55,
            ], MilestoneAnchor::Retirement, 0),
        ], $assumptions));

        $this->assertGreaterThan(0.0, end($ending['years']));
        $this->assertLessThan(end($forever['years']), end($ending['years']));
    }

    public function test_an_income_stream_wholly_before_retirement_says_it_changes_nothing(): void
    {
        $notices = $this->registry->get('income_stream')->notices(collect(), [
            'monthly_amount' => 1200, 'end_anchor' => 'age', 'end_offset' => 60,
        ], $this->context(month: 120));

        $this->assertStringContainsString('changes nothing', $notices[0]);
    }

    // ----------------------------------------------------------- spend change

    /**
     * Absolute, never cumulative: 85% then 70% leaves 70%, not 59.5%. A
     * cumulative reading would make one milestone's effect depend on whether an
     * earlier one is still in the list.
     */
    public function test_stacked_spend_shares_are_absolute_not_cumulative(): void
    {
        $state = $this->state($this->accounts([['balance' => 1000]]));
        $handler = $this->registry->get('spend_change');

        $handler->apply($state, ['mode' => 'share', 'share_pct' => 85], $this->context());
        $handler->apply($state, ['mode' => 'share', 'share_pct' => 70], $this->context());

        $this->assertEqualsWithDelta(0.70, $state->spendFactor, 1e-12);
    }

    public function test_a_spend_change_can_be_a_flat_monthly_amount(): void
    {
        $state = $this->state($this->accounts([['balance' => 1000]]));

        $this->registry->get('spend_change')->apply($state, [
            'mode' => 'amount', 'amount_monthly' => -450,
        ], $this->context());

        $this->assertEqualsWithDelta(-450.0, $state->spendDelta, 1e-12);
        $this->assertEqualsWithDelta(1.0, $state->spendFactor, 1e-12);
    }

    // -------------------------------------------------- contribution change

    public function test_stacked_contribution_changes_are_absolute_not_cumulative(): void
    {
        $state = $this->state($this->accounts([['balance' => 1000]]));
        $handler = $this->registry->get('contribution_change');

        $handler->apply($state, ['percent' => 150], $this->context());
        $this->assertEqualsWithDelta(1.5, $state->contributionFactor, 1e-12);
        $this->assertEqualsWithDelta(1.5, $state->matchSlope(0), 1e-12, 'a raise raises the match, up to its cap');

        $handler->apply($state, ['percent' => 0], $this->context());
        $this->assertEqualsWithDelta(0.0, $state->contributionFactor, 1e-12);
        $this->assertEqualsWithDelta(0.0, $state->matchSlope(0), 1e-12, 'a stop stops the match');
    }

    /**
     * The knob scales what each month adds, never the weights: credit() splits
     * an unnamed one-off by those weights, and a stop that zeroed them would
     * make a later inheritance vanish.
     */
    public function test_a_stop_leaves_an_unnamed_one_off_its_split(): void
    {
        $accounts = $this->accounts([['balance' => 0], ['balance' => 0]]);
        $state = ProjectionState::seed($accounts, $this->assumptions(), [0.75, 0.25]);

        $this->registry->get('contribution_change')->apply($state, ['percent' => 0], $this->context());
        $this->registry->get('one_off')->apply($state, ['amount' => 40000], $this->context());

        $this->assertEqualsWithDelta(30000.0, $state->a[0], 0.001);
        $this->assertEqualsWithDelta(10000.0, $state->a[1], 0.001);
    }

    public function test_a_stop_flattens_the_contribution_coefficient_from_that_month(): void
    {
        $accounts = $this->accounts([['balance' => 0, 'monthly_contribution' => 500, 'expected_return_pct' => 0]]);
        $assumptions = $this->assumptions();

        // 45 is month 60; nothing more goes in after it, at 0% growth.
        $timeline = $this->timeline([
            $this->milestone('contribution_change', ['percent' => 0], MilestoneAnchor::Age, 45),
        ], $assumptions);

        $plain = $this->projector->basis($accounts, $assumptions);
        $stopped = $this->projector->basis($accounts, $assumptions, $timeline);

        // Year 5 is month 60, the month it fires: the timeline runs at the top
        // of the month, so the five years before it are the only ones counted.
        $this->assertEqualsWithDelta(59.0, $stopped['b'][5], 1e-9);
        $this->assertEqualsWithDelta($stopped['b'][5], $stopped['b'][10], 1e-9);
        $this->assertGreaterThan($stopped['b'][10], $plain['b'][10]);
    }

    public function test_a_contribution_change_after_retirement_says_it_changes_nothing(): void
    {
        $handler = $this->registry->get('contribution_change');
        $accounts = $this->accounts([['balance' => 1000]]);

        $this->assertNotEmpty($handler->notices($accounts, ['percent' => 0], $this->context(month: 300)));
        $this->assertSame([], $handler->notices($accounts, ['percent' => 0], $this->context(month: 120)));
    }

    public function test_a_contribution_change_names_the_match_only_when_there_is_one(): void
    {
        $handler = $this->registry->get('contribution_change');

        $this->assertSame('Stop contributing.', $handler->summary($this->accounts([['balance' => 0]]), ['percent' => 0]));
        $this->assertSame(
            'Stop contributing; the employer match stops too.',
            $handler->summary($this->accounts([['employer_match_monthly' => 200]]), ['percent' => 0]),
        );
        // A raise lifts a match worked out from the contribution, up to its limit.
        $this->assertSame(
            'Contribute 150% of the monthly contribution. The employer match rises with it, up to its limit.',
            $handler->summary($this->accounts([['employer_match_monthly' => 200]]), ['percent' => 150]),
        );
        $this->assertSame(
            'Contribute 150% of the monthly contribution.',
            $handler->summary($this->accounts([['balance' => 0]]), ['percent' => 150]),
        );
    }

    // ---------------------------------------------------------------- anchors

    public function test_each_anchor_resolves_to_the_month_it_names(): void
    {
        $context = $this->context();

        // Age 40 today, so age 65 is 300 months out.
        $this->assertSame(300, $context->resolveMonth(MilestoneAnchor::Age, 65));
        // Today is July 2026, and a year means its January: twelve years less six months.
        $this->assertSame(138, $context->resolveMonth(MilestoneAnchor::Year, 2038));
        // Retirement is 300 months out; five years past it is 360.
        $this->assertSame(360, $context->resolveMonth(MilestoneAnchor::Retirement, 5));
        $this->assertSame(240, $context->resolveMonth(MilestoneAnchor::Retirement, -5));
    }

    /**
     * The reason `retirement` is an anchor at all. Each series already carries
     * its own retirement offset because a strategy may move the age; a
     * milestone pinned to that date has to move with it, and a stored year
     * could not.
     */
    public function test_a_retirement_anchored_milestone_follows_a_strategy_that_moves_the_age(): void
    {
        $situation = $this->context($this->assumptions(['months' => 300]));
        $early = $this->context($this->assumptions(['months' => 240]));

        $this->assertSame(300, $situation->resolveMonth(MilestoneAnchor::Retirement, 0));
        $this->assertSame(240, $early->resolveMonth(MilestoneAnchor::Retirement, 0));

        // An age-anchored one does not move, which is the other half of the
        // distinction: a house sale is not rescheduled by retiring early.
        $this->assertSame(
            $situation->resolveMonth(MilestoneAnchor::Age, 70),
            $early->resolveMonth(MilestoneAnchor::Age, 70),
        );
    }

    public function test_a_date_already_past_fires_on_the_first_month(): void
    {
        $accounts = $this->accounts([['balance' => 100000, 'expected_return_pct' => 8], ['balance' => 0, 'expected_return_pct' => 8]]);
        $assumptions = $this->assumptions();

        // Age 30 for a forty-year-old: already behind them.
        $timeline = $this->timeline([
            $this->milestone('allocation_shift', [
                'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 50,
            ], MilestoneAnchor::Age, 30),
        ], $assumptions);

        $basis = $this->projector->basis($accounts, $assumptions, $timeline);

        // Both accounts earn the same, so the portfolio total is untouched —
        // what is asserted is that the walk did not throw and the split
        // happened at month zero rather than being dropped.
        $this->assertEqualsWithDelta(100000.0, $basis['a'][0], 0.01);
        $this->assertFalse($timeline->isEmpty());
        $this->assertSame([0], $timeline->months());
    }

    public function test_a_milestone_past_the_horizon_never_fires(): void
    {
        $timeline = $this->timeline([
            $this->milestone('spend_change', ['mode' => 'share', 'share_pct' => 50], MilestoneAnchor::Age, 110),
        ]);

        $this->assertTrue($timeline->isEmpty());
    }

    public function test_milestones_in_one_month_run_in_sort_order(): void
    {
        $accounts = $this->accounts([['balance' => 100000], ['balance' => 0]]);
        $assumptions = $this->assumptions();

        // Sell first, then move the proceeds: the second sees the first's money.
        $timeline = $this->timeline([
            $this->milestone('allocation_shift', [
                'from_account_id' => 1, 'to_account_id' => 2, 'percent' => 100,
            ], MilestoneAnchor::Age, 50, sort: 1, id: 2),
            $this->milestone('one_off', ['amount' => 50000, 'account_id' => 1],
                MilestoneAnchor::Age, 50, sort: 0, id: 1),
        ], $assumptions);

        $state = $this->state($accounts, $assumptions);
        $timeline->applyAt(120, $state);

        // The one-off ran first, so all $150,000 moved.
        $this->assertEqualsWithDelta(0.0, $state->a[0], 0.001);
        $this->assertEqualsWithDelta(150000.0, $state->a[1], 0.001);
    }

    public function test_an_unknown_type_is_skipped_rather_than_fataling(): void
    {
        $timeline = $this->timeline([
            $this->milestone('a_kind_removed_in_some_future_release', ['whatever' => 1]),
            $this->milestone('spend_change', ['mode' => 'share', 'share_pct' => 50], MilestoneAnchor::Age, 70, id: 2),
        ]);

        $this->assertSame([360], $timeline->months());
    }

    public function test_a_year_is_its_january_whatever_month_it_is_today(): void
    {
        foreach (['2026-01-15' => 48, '2026-07-06' => 42, '2026-12-27' => 37] as $today => $months) {
            $context = new MilestoneContext(Carbon::parse($today), $this->plan(), $this->assumptions());

            $this->assertSame($months, $context->resolveMonth(MilestoneAnchor::Year, 2030), $today);
            $this->assertSame('2030-01', Carbon::parse($today)->startOfMonth()->addMonths($months)->format('Y-m'));
            // This year's January is behind the reader, so it fires now.
            $this->assertSame(0, $context->resolveMonth(MilestoneAnchor::Year, 2026));
        }
    }

    // ---------------------------------------------------------- how income rises

    /** What $2,850 a month at 67 pays in its first month and 25 years later. */
    private function incomeOver(array $params, float $inflation = 2.5): array
    {
        $assumptions = $this->assumptions(['growth' => $inflation]);
        $state = $this->state($this->accounts([['balance' => 0]]), $assumptions);
        $this->registry->get('income_stream')->apply($state, ['monthly_amount' => 2850] + $params, $this->context($assumptions, 324));

        return [round($state->incomeAt(324), 2), round($state->incomeAt(624), 2)];
    }

    public function test_income_rises_with_prices_at_its_own_rate_or_never(): void
    {
        $at = fn (float $rate, int $month) => round(2850 * pow(1 + $rate, $month / 12), 2);

        $this->assertSame([$at(0.025, 324), $at(0.025, 624)], $this->incomeOver(['rises' => 'inflation']));
        // It follows the plan's own inflation, not a figure frozen when it was saved.
        $this->assertSame([$at(0.04, 324), $at(0.04, 624)], $this->incomeOver(['rises' => 'inflation'], 4));
        $this->assertSame([$at(0.01, 324), $at(0.01, 624)], $this->incomeOver(['rises' => 'rate', 'growth_pct' => 1]));
        $this->assertSame([2850.0, 2850.0], $this->incomeOver(['rises' => 'none']));
    }

    public function test_income_saved_before_it_was_asked_keeps_its_figures(): void
    {
        $this->assertSame([2850.0, 2850.0], $this->incomeOver([]));
        $this->assertSame([2850.0, 2850.0], $this->incomeOver(['growth_pct' => null]));
        $this->assertSame($this->incomeOver(['rises' => 'rate', 'growth_pct' => 2]), $this->incomeOver(['growth_pct' => 2]));
    }

    public function test_only_a_blank_older_income_is_asked_about(): void
    {
        $handler = $this->registry->get('income_stream');

        $asked = $handler->unsettled(['monthly_amount' => 2850, 'growth_pct' => null, 'end_anchor' => 'age', 'end_offset' => 90]);
        $this->assertStringContainsString('stays at $2,850.00 every year', $asked['question']);
        $this->assertSame(['inflation', 'none'], array_column(array_column($asked['choices'], 'params'), 'rises'));
        $this->assertSame(90, $asked['choices'][0]['params']['end_offset']);

        foreach ([['growth_pct' => 2], ['growth_pct' => 0], ['rises' => 'none'], ['rises' => 'inflation']] as $settled) {
            $this->assertNull($handler->unsettled(['monthly_amount' => 2850] + $settled));
        }
    }

    public function test_a_summary_says_whose_money_an_amount_is_in(): void
    {
        $say = fn (string $type, array $params) => $this->registry->get($type)->summary(collect(), $params);

        $this->assertSame('$2,850.00 a month in today’s money, rising with prices.', $say('income_stream', ['monthly_amount' => 2850, 'rises' => 'inflation']));
        $this->assertSame('$2,850.00 a month in today’s money, rising 2% a year, until age 72.', $say('income_stream', ['monthly_amount' => 2850, 'growth_pct' => 2, 'end_anchor' => 'age', 'end_offset' => 72]));
        $this->assertSame('$2,850.00 a month, never rising, until 2035.', $say('income_stream', ['monthly_amount' => 2850, 'end_anchor' => 'year', 'end_offset' => 2035]));
        $this->assertSame('Add $500.00 in that year’s money.', $say('one_off', ['amount' => 500]));
        $this->assertSame('Spend $400.00 a month more than planned, in today’s money.', $say('spend_change', ['mode' => 'amount', 'amount_monthly' => 400]));
    }
}
