<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\LifeStage;
use App\Enums\MilestoneAnchor;
use App\Enums\PaymentTier;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use App\Services\PaymentCapacityService;
use App\Services\RetirementAxis;
use App\Services\RetirementProjector;
use App\Support\PaymentCapacity;
use App\Support\RetirementAssumptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The axis payload: the two grids, the funding bands, the markers and one
 * series per course.
 *
 * The arithmetic the browser recomposes from this payload is proved in
 * RetirementDrawdownTest — that is where the affine identity lives. What is
 * checked here is everything around it: that the grids quantize sensibly, that
 * a strategy gets its own retirement kink and its own band, and that the bands
 * say what the capacity actually knows.
 */
class RetirementAxisTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RetirementAxis $axis;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->axis = app(RetirementAxis::class);
        $this->today = Carbon::create(2026, 7, 6);
    }

    private function plan(array $attributes = []): RetirementPlan
    {
        return RetirementPlan::factory()->for($this->user)->create($attributes + [
            'birth_date' => '1986-07-06', // exactly 40 on $this->today
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'target_amount' => 1500000,
            'spend_growth_pct' => 2.5,
        ]);
    }

    private function account(array $attributes = []): RetirementAccount
    {
        return RetirementAccount::factory()->for($this->user)->create($attributes + [
            'name' => '401(k)',
            'balance' => 150000,
            'monthly_contribution' => 800,
            'employer_match_monthly' => 200,
            'expected_return_pct' => 6,
        ]);
    }

    // The contribution floor is zero, so `committed` is always 0.0 on this axis
    // and the budgeted figure is the whole of the first band — see
    // PaymentCapacityService::forContributions().
    private function blindCapacity(): PaymentCapacity
    {
        return PaymentCapacity::make(2026, 0.0, null, null, null, null, [
            PaymentTier::DebtBudget->value => 'not linked',
            PaymentTier::Unallocated->value => 'no budget',
            PaymentTier::SavingsPastTarget->value => 'no goals',
            PaymentTier::SavingsInGoals->value => 'no goals',
        ]);
    }

    private function capacity(?float $budgeted = 800.0, ?float $unallocated = 600.0, ?float $savings = 20000.0): PaymentCapacity
    {
        return PaymentCapacity::make(2026, 0.0, $budgeted, $unallocated, $savings, null, [], 0.0, $budgeted !== null);
    }

    public function test_years_span_today_to_life_expectancy(): void
    {
        $plan = $this->plan();
        $this->account();

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        // 40 today, dies at 90 — fifty years, inclusive of both ends.
        $this->assertSame(2026, $curve['years'][0]);
        $this->assertSame(2076, end($curve['years']));
        $this->assertCount(51, $curve['years']);
        $this->assertSame(LifeStage::Accumulating->value, $curve['stage']);
        $this->assertSame(2051, $curve['retirement_year']);
    }

    public function test_the_current_course_is_slot_one(): void
    {
        $plan = $this->plan();
        $this->account();

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        $this->assertCount(1, $curve['series']);
        $this->assertSame('current', $curve['series'][0]['key']);
        $this->assertSame('Current course', $curve['series'][0]['label']);
        $this->assertSame(1, $curve['series'][0]['slot']);
        $this->assertCount(51, $curve['series'][0]['a']);
        $this->assertEqualsWithDelta(25.0, $curve['series'][0]['retirement_offset'], 0.01);
    }

    /**
     * The comparison table's Retires column reads each series' calendar year,
     * which has to be the Outlook's: today plus the months to retirement. It
     * used to add the *rounded* year offset to this year, so 61 in December,
     * retiring at 64 in May 2029 (29 months, 2.4 years away), printed 2028
     * beside an Outlook saying 2029.
     */
    public function test_each_course_retires_in_the_outlooks_calendar_year(): void
    {
        $today = Carbon::create(2026, 12, 13);
        $plan = $this->plan(['birth_date' => '1965-05-01', 'target_retirement_age' => 64]);
        $this->account();

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $today);

        $this->assertSame(2029, $curve['retirement_year']);
        $this->assertSame(2029, $curve['series'][0]['retirement_year']);
        // What the table used to print: the rounded offset, a year early.
        $this->assertSame(2028, $curve['years'][0] + (int) round($curve['series'][0]['retirement_offset']));
    }

    /**
     * The band that used to ride along in every series is gone, and its absence
     * is worth pinning rather than merely no longer asserting: it was two extra
     * basis() calls per strategy on every page load, and the Monte Carlo fan
     * that replaced it is fetched on demand. A `band` key reappearing here would
     * mean somebody had put the page load's cost back.
     */
    public function test_no_series_carries_a_band(): void
    {
        $plan = $this->plan();
        $this->account();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady', 'risk_profile' => 'moderate']);

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            $this->blindCapacity(),
            collect(),
            $this->today,
        );

        foreach ($curve['series'] as $series) {
            $this->assertArrayNotHasKey('band', $series);
            $this->assertArrayNotHasKey('spread_pct', $series);
        }
    }

    /**
     * The σ each course is simulated at, resolved three different ways. This is
     * where the reversal of "the current course carries no band" actually
     * lands: it now gets a volatility like everything else, read off the preset
     * curve at its own blended return.
     */
    public function test_each_course_resolves_its_own_volatility(): void
    {
        $plan = $this->plan();
        $this->account();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady', 'risk_profile' => 'moderate']);
        RetirementStrategy::factory()->for($this->user)->mix(70, 25, 5)->create(['name' => 'Mine']);

        $courses = $this->axis->courses(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            collect(),
            300,
            612,
            $this->today,
        );

        $byKey = collect($courses)->keyBy('key');

        // The account is 6% (see account()) and states no mix, so its σ is that
        // of the portfolio which earns 6% — a 40/60 stock/bond blend, since 6%
        // is two fifths of the way from all-bonds to all-stocks.
        $this->assertEqualsWithDelta(8.7238, $byKey['current']->volatility, 0.001);

        // A preset now reads the glide path at its own horizon rather than a
        // table. 300 months is 25 years out, the plateau, so Moderate is all but
        // all-shares and its σ is far above the 10.0 the deleted table stated.
        $steady = $courses[1]->key === 'strategy-'.RetirementStrategy::forUser()->where('name', 'Steady')->value('id')
            ? $courses[1]
            : $courses[2];
        $this->assertEqualsWithDelta(14.991, $steady->volatility, 0.001, 'a preset reads the glide path');

        $mine = collect($courses)->first(fn ($c) => $c->label === 'Mine');
        $this->assertEqualsWithDelta(12.014, $mine->volatility, 0.001, 'a custom strategy reads σ off its stated mix');
        // The mix is carried onto the course for the simulation readout to name.
        // It is display only — the σ above has already been resolved from it —
        // which is why RetirementCourse::fingerprint() leaves it out.
        $this->assertSame('70/25/5', $mine->mix?->shorthand());
    }

    /**
     * The situation states what the pot moves into at retirement, and the
     * current course's drawdown σ follows from that rather than from the curve
     * at whatever rate the accounts happen to earn.
     */
    public function test_the_situations_drawdown_mix_sets_the_current_courses_drawdown_volatility(): void
    {
        $plan = $this->plan();
        $this->account();

        $args = fn () => [
            $plan->fresh(),
            RetirementAccount::forUser()->get(),
            collect(),
            collect(),
            300,
            612,
            $this->today,
        ];

        // The account is 6%, so without a mix the drawdown σ is that of the
        // portfolio earning 6% — the same 40/60 blend as above.
        $this->assertEqualsWithDelta(8.7238, $this->axis->courses(...$args())[0]->drawdownVolatility, 0.001);

        $plan->update(['post_retirement_allocation' => ['stocks' => 30, 'bonds' => 60, 'cash' => 10]]);

        $current = $this->axis->courses(...$args())[0];

        $this->assertEqualsWithDelta(7.3946, $current->drawdownVolatility, 0.001);
        $this->assertSame('30/60/10', $current->drawdownMix?->shorthand());
        // And the rate it earns after retirement comes off the same mix, so the
        // two can never disagree about which way risk went.
        $this->assertEqualsWithDelta(5.4, $current->assumptions->postRetirementReturnPct, 0.001);
    }

    /** An unknown key is how the simulation endpoint refuses a foreign course. */
    public function test_a_course_is_found_by_key_and_missing_ones_answer_null(): void
    {
        $plan = $this->plan();
        $this->account();

        $args = [$plan, RetirementAccount::forUser()->get(), collect(), collect(), 300, 612, $this->today];

        $this->assertSame('current', $this->axis->course('current', ...$args)?->key);
        $this->assertNull($this->axis->course('strategy-99999', ...$args));
        $this->assertNull($this->axis->course('nonsense', ...$args));
    }

    /**
     * A fact on the situation is inherited by every course, exactly as the one
     * retirement-spend figure is. Leaving a pension off the strategies would
     * make the comparison between them dishonest.
     */
    public function test_a_situational_milestone_reaches_every_course(): void
    {
        $plan = $this->plan();
        $this->account();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady']);

        $milestone = RetirementMilestone::factory()->for($this->user)
            ->oneOff(250000)
            ->at(MilestoneAnchor::Age, 50)
            ->create();

        $bare = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            $this->blindCapacity(),
            collect(),
            $this->today,
        );

        $withIt = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            $this->blindCapacity(),
            collect([$milestone]),
            $this->today,
        );

        foreach ([0, 1] as $i) {
            $this->assertGreaterThan(
                $bare['series'][$i]['a'][25],
                $withIt['series'][$i]['a'][25],
                "series {$i} should carry the situational milestone",
            );
        }

        // Every course puts it in the same year, so it is drawn as a fact.
        $this->assertCount(1, $withIt['milestones']);
        $this->assertNull($withIt['milestones'][0]['slot']);
    }

    public function test_a_strategys_own_milestone_reaches_only_its_series(): void
    {
        $plan = $this->plan();
        $this->account();
        $strategy = RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady']);

        $milestone = RetirementMilestone::factory()->forStrategy($strategy)
            ->oneOff(250000)
            ->at(MilestoneAnchor::Age, 50)
            ->create();

        $bare = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), RetirementStrategy::forUser()->get(),
            $this->blindCapacity(), collect(), $this->today,
        );

        $curve = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), RetirementStrategy::forUser()->get(),
            $this->blindCapacity(), collect([$milestone]), $this->today,
        );

        $this->assertEqualsWithDelta($bare['series'][0]['a'][25], $curve['series'][0]['a'][25], 0.01);
        $this->assertGreaterThan($bare['series'][1]['a'][25], $curve['series'][1]['a'][25]);

        // Only one course puts it here, so the tick is tinted to that course.
        $this->assertSame(2, $curve['milestones'][0]['slot']);
        $this->assertSame('strategy-'.$strategy->id, $curve['milestones'][0]['key']);
    }

    /**
     * The reason a timeline is built per series rather than once per page: a
     * strategy that retires early moves a retirement-anchored milestone with it,
     * so one stored row lands on two different years.
     */
    public function test_a_retirement_anchored_fact_lands_on_each_courses_own_date(): void
    {
        $plan = $this->plan();
        $this->account();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Retire early', 'retirement_age' => 55]);

        $milestone = RetirementMilestone::factory()->for($this->user)
            ->returnChange(3.0)
            ->at(MilestoneAnchor::Retirement, 0)
            ->create();

        $curve = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), RetirementStrategy::forUser()->get(),
            $this->blindCapacity(), collect([$milestone]), $this->today,
        );

        $years = array_column($curve['milestones'], 'year');

        $this->assertSame([2041, 2051], $years);
        // Two courses disagree about the year, so neither tick is neutral.
        $this->assertNotNull($curve['milestones'][0]['slot']);
        $this->assertNotNull($curve['milestones'][1]['slot']);
    }

    /**
     * A milestone rarely lands on a year boundary. Flooring the label put the
     * notch a year before the bend it points at, which reads worse than no
     * notch — so the year rounds and the fractional offset travels with it for
     * the placement, exactly as `retirement_offset` already does.
     */
    public function test_a_mid_year_milestone_rounds_its_label_and_keeps_its_offset(): void
    {
        // Six months past a birthday, so retirement is 294 months out: 24.5
        // years, which floors to 2050 and rounds to 2051.
        $plan = $this->plan(['birth_date' => '1986-01-06']);
        $this->account();

        $milestone = RetirementMilestone::factory()->for($this->user)
            ->returnChange(3.0)
            ->at(MilestoneAnchor::Retirement, 0)
            ->create();

        $curve = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), collect(),
            $this->blindCapacity(), collect([$milestone]), $this->today,
        );

        $this->assertSame(2051, $curve['milestones'][0]['year']);
        $this->assertEqualsWithDelta(24.5, $curve['milestones'][0]['offset'], 0.001);
    }

    public function test_the_curve_carries_no_timeline_objects_to_the_browser(): void
    {
        $plan = $this->plan();
        $this->account();

        $curve = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), collect(),
            $this->blindCapacity(), collect(), $this->today,
        );

        // The whole payload is handed to the browser through @js(); a
        // MilestoneTimeline serializes to nothing anyone wants.
        $this->assertArrayNotHasKey('timeline', $curve['series'][0]);
        $this->assertIsString(json_encode($curve));
    }

    /**
     * A matched account splits the basis where its match is full, marks that
     * point on the contribution axis, and ships the terms the browser states
     * the unclaimed match from. Composing either side of the break point gives
     * what the walk gives.
     */
    public function test_a_matched_account_splits_the_basis_and_marks_the_full_match(): void
    {
        $plan = $this->plan();
        $this->account(['monthly_contribution' => 300, 'employer_match_monthly' => 200, 'employer_match_rate_pct' => 50]);

        $curve = $this->axis->build(
            $plan, RetirementAccount::forUser()->get(), collect(),
            $this->blindCapacity(), collect(), $this->today,
        );

        $series = $curve['series'][0];
        $this->assertCount(2, $series['pieces']);
        $this->assertEqualsWithDelta(400.0, $series['pieces'][1]['from'], 0.001);

        $this->assertSame(400.0, $curve['contribution']['match']['threshold']);
        $this->assertEquals([['slope' => 0.5, 'cap' => 200.0]], $curve['contribution']['match']['terms']);
        $this->assertContains('match', array_column($curve['contribution']['markers'], 'key'));

        // At $300 the pot is what $300 + $150 of match grows to; at $500, what
        // $500 + the full $200 does. The projector's own walk agrees with both.
        $projector = new RetirementProjector;
        $assumptions = RetirementAssumptions::forCurrentCourse(
            $plan, $projector->monthsToRetirement($plan, $this->today),
            $projector->monthsToDeath($plan, $this->today), 6.0,
        );
        $accounts = RetirementAccount::forUser()->get();

        foreach ([300.0, 500.0] as $contribution) {
            $walk = $projector->simulate($accounts, $assumptions, $contribution, 0.0);
            $this->assertEqualsWithDelta(
                $walk['at_retirement'],
                $this->axis->compose($series, $contribution, 0.0)['at_retirement'],
                0.01,
            );
        }
    }

    public function test_a_strategy_that_moves_the_retirement_age_moves_its_own_kink(): void
    {
        $plan = $this->plan();
        $this->account();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Retire early', 'retirement_age' => 55]);

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            $this->blindCapacity(),
            collect(),
            $this->today,
        );

        $this->assertEqualsWithDelta(25.0, $curve['series'][0]['retirement_offset'], 0.01);
        $this->assertEqualsWithDelta(15.0, $curve['series'][1]['retirement_offset'], 0.01);

        // Retiring ten years early means ten fewer years of contributions, so
        // the same money buys a visibly smaller pot at the same horizon end.
        $contribution = (float) RetirementAccount::forUser()->sum('monthly_contribution');
        $this->assertLessThan(
            end($this->axis->compose($curve['series'][0], $contribution, 0.0)['balances']),
            end($this->axis->compose($curve['series'][1], $contribution, 0.0)['balances']),
        );
    }

    public function test_only_seven_strategies_are_drawn(): void
    {
        $plan = $this->plan();
        $this->account();

        for ($i = 0; $i < 9; $i++) {
            RetirementStrategy::factory()->for($this->user)->create(['name' => "Strategy {$i}"]);
        }

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->orderBy('name')->get(),
            $this->blindCapacity(),
            collect(),
            $this->today,
        );

        // The current course plus seven, so the last slot is 8.
        $this->assertCount(8, $curve['series']);
        $this->assertSame(8, end($curve['series'])['slot']);
    }

    public function test_the_contribution_grid_starts_at_zero_and_includes_what_is_paid_now(): void
    {
        $plan = $this->plan();
        $this->account(['monthly_contribution' => 837]);

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);
        $axis = $curve['contribution'];

        $this->assertSame(0.0, $axis['points'][0]);
        $this->assertContains(837.0, $axis['points'], 'a printed figure must be an exact sample');
        $this->assertSame(837.0, $axis['current']);
        $this->assertSame(837.0, $axis['points'][$axis['selected']]);
        $this->assertLessThanOrEqual(64, count($axis['points']));
    }

    public function test_a_blind_capacity_draws_no_bands(): void
    {
        $plan = $this->plan();
        $this->account();

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        $this->assertSame([], $curve['contribution']['zones']);
        $this->assertTrue($curve['contribution']['capacity']['blind']);
    }

    public function test_bands_step_down_through_the_tiers(): void
    {
        $plan = $this->plan();
        $this->account(['monthly_contribution' => 500]);

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            collect(),
            $this->capacity(budgeted: 500, unallocated: 400, savings: 12000),
            collect(),
            $this->today,
        );

        $tiers = $curve['contribution']['tiers'];
        $points = $curve['contribution']['points'];

        // Up to what the budget line carries, then unallocated income to $900.
        $this->assertSame(PaymentTier::DebtBudget->value, $tiers[$this->indexOf($points, 500.0)]);
        $this->assertSame(PaymentTier::Unallocated->value, $tiers[$this->indexOf($points, 900.0)]);

        // The bands are contiguous runs, never striped.
        $seen = [];
        foreach ($curve['contribution']['zones'] as $zone) {
            $this->assertNotContains($zone['tier'], $seen, 'a tier must appear as one run');
            $seen[] = $zone['tier'];
        }
    }

    public function test_tier_labels_do_not_speak_of_debt(): void
    {
        $plan = $this->plan();
        $this->account();

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->capacity(), collect(), $this->today);

        $this->assertSame(
            'Budgeted for retirement',
            $curve['contribution']['tier_labels'][PaymentTier::DebtBudget->value],
        );
    }

    /**
     * An account on no budget line is paid from outside the budget, usually a
     * payroll deduction, so the axis must not say which pool the money uses.
     */
    public function test_an_unlinked_account_is_never_said_to_use_unallocated_income(): void
    {
        $plan = $this->plan();
        $this->account();
        $build = fn () => $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->capacity(), collect(), $this->today)['contribution'];
        $unallocated = PaymentTier::Unallocated->value;

        $none = $build();
        $this->assertSame(800.0, $none['unbudgeted_to']);
        $this->assertSame('Fits within unallocated income', $none['tier_labels'][$unallocated]);

        $line = Category::factory()->for($this->user)->create();
        $this->account(['name' => 'IRA', 'category_id' => $line->id]);
        $some = $build();
        $this->assertNull($some['unbudgeted_to']);
        $this->assertSame('Fits within unallocated income', $some['tier_labels'][$unallocated]);

        RetirementAccount::forUser()->update(['category_id' => $line->id]);
        $this->assertSame('Uses unallocated income', $build()['tier_labels'][$unallocated]);
    }

    /** Nothing saved is not a pot that ran out next January. */
    public function test_an_empty_plan_has_not_run_out_before_it_starts(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 3000]);
        $curve = $this->axis->build($plan, collect(), collect(), $this->capacity(), collect(), $this->today);
        $empty = $this->axis->compose($curve['series'][0], 0.0, 36000.0);

        $this->assertFalse($empty['funded']);
        $this->assertGreaterThanOrEqual(25, $empty['depleted_index'], 'not before the withdrawals begin');
        $outlook = app(RetirementProjector::class)->outlook($plan, collect(), collect(), $this->today);
        $this->assertFalse($outlook->funded);
        $this->assertSame($empty['depleted_index'], $outlook->depletedIndex);

        // Nothing saved and nothing drawn never runs out of anything.
        $this->assertNull($this->axis->compose($curve['series'][0], 0.0, 0.0)['depleted_index']);
    }

    /**
     * With nothing linked the budgeted band does not exist, and a band that
     * does not exist must not appear anywhere — not as the zero-width zone
     * tierAt() would otherwise answer at $0, and not in the tier array the
     * chip reads.
     */
    public function test_an_unlinked_capacity_draws_no_budgeted_band(): void
    {
        $plan = $this->plan();
        $this->account(['monthly_contribution' => 500]);

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            collect(),
            $this->capacity(budgeted: null, unallocated: 400, savings: 12000),
            collect(),
            $this->today,
        );

        $this->assertNotContains(
            PaymentTier::DebtBudget->value,
            array_column($curve['contribution']['zones'], 'tier'),
        );
        $this->assertNotContains(PaymentTier::DebtBudget->value, $curve['contribution']['tiers']);
        $this->assertSame(PaymentTier::Unallocated->value, $curve['contribution']['tiers'][0]);
    }

    /**
     * The axis is in today's money, so every marker on it has to be. The grown
     * figure survives as a factor for the readout beside the handle, which is a
     * statement about the plan rather than a place on the axis.
     */
    public function test_the_spend_axis_marks_only_figures_in_todays_money(): void
    {
        $plan = $this->plan();
        $this->account();
        $this->budgetExpense(60000); // $5,000/mo

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);
        $spend = $curve['spend'];

        $this->assertSame(5000.0, $spend['today_budget']);

        // Twenty-five years of 2.5% growth, shipped as the multiplier rather
        // than as a marker in a currency the slider does not measure.
        $this->assertEqualsWithDelta(pow(1.025, 25), $spend['inflation_factor'], 0.0001);

        $labels = array_column($spend['markers'], 'label');
        $this->assertContains("Today's budget", $labels);
        $this->assertNotContains('That budget at retirement', $labels);

        // Nothing on the axis may sit at the inflated figure.
        foreach ($spend['markers'] as $marker) {
            $this->assertLessThan(5000 * pow(1.025, 25), $marker['payment']);
        }
    }

    /**
     * The twin of the contribution axis's own tick, and in the same units as
     * the axis it sits on. The browser moves it as the contribution handle
     * moves; this is only where it starts.
     */
    public function test_the_spend_axis_marks_what_makes_the_money_last(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 3000]);
        $this->account(['balance' => 400000, 'monthly_contribution' => 500]);
        $this->budgetExpense(36000);

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        $marker = collect($curve['spend']['markers'])->firstWhere('key', 'sustainable');

        $this->assertNotNull($marker);
        $this->assertSame('Max funding supports', $marker['label']);
        $this->assertGreaterThan(0, $marker['payment']);
        $this->assertLessThanOrEqual($curve['spend']['top'], $marker['payment']);
    }

    /**
     * The handle opens on today's budget, **not** on that budget grown to the
     * retirement year.
     *
     * It used to open on the grown figure, which is in retirement-year dollars
     * while the axis and the stored column are in today's. One press of Save
     * then stored an already-inflated number that RetirementProjector inflated
     * a second time — $17,183 a month drawn where the reader meant $9,269 — and
     * the required pot, the health score, the deficit line and the depletion
     * nudge all inherited the 1.85x.
     */
    public function test_the_spend_handle_defaults_to_todays_budget_when_unset(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => null]);
        $this->account();
        $this->budgetExpense(48000); // $4,000/mo

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        $this->assertNull($curve['spend']['chosen']);
        $this->assertSame(4000.0, $curve['spend']['current']);

        // Named outright rather than left implied by the figure above: this is
        // the assertion whose failure means the double-inflation is back.
        $this->assertNotEqualsWithDelta(
            4000 * $curve['spend']['inflation_factor'],
            $curve['spend']['current'],
            1.0,
        );
    }

    public function test_a_stored_spend_wins_over_the_projection(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 3200]);
        $this->account();
        $this->budgetExpense(48000);

        $curve = $this->axis->build($plan, RetirementAccount::forUser()->get(), collect(), $this->blindCapacity(), collect(), $this->today);

        $this->assertSame(3200.0, $curve['spend']['chosen']);
        $this->assertSame(3200.0, $curve['spend']['current']);
        $this->assertContains(3200.0, $curve['spend']['points']);
    }

    public function test_a_strategy_suggestion_becomes_a_marker_not_a_lock(): void
    {
        $plan = $this->plan();
        $this->account(['monthly_contribution' => 500]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Push harder',
            'monthly_contribution' => 1400,
        ]);

        $curve = $this->axis->build(
            $plan,
            RetirementAccount::forUser()->get(),
            RetirementStrategy::forUser()->get(),
            $this->blindCapacity(500),
            collect(),
            $this->today,
        );

        $this->assertContains(1400.0, $curve['contribution']['points']);
        $this->assertContains('Push harder suggests', array_column($curve['contribution']['markers'], 'label'));

        // The handle stays where the user actually is, not where a strategy
        // wishes they were.
        $this->assertSame(500.0, $curve['contribution']['current']);
    }

    /** @param  array<int, float>  $points */
    private function indexOf(array $points, float $value): int
    {
        $index = array_search($value, $points, true);
        $this->assertNotFalse($index, "expected {$value} to be a sampled point");

        return $index;
    }

    private function budgetExpense(float $annual): void
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => 'Living',
            'cash_flow' => CashFlow::Expense,
        ]);

        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id,
            'year' => 2026,
            'amount' => $annual,
        ]);
    }
}
