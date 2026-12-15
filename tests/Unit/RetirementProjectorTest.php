<?php

namespace Tests\Unit;

use App\Enums\RetirementTaxTreatment;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Services\RetirementProjector;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class RetirementProjectorTest extends TestCase
{
    private RetirementProjector $projector;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projector = new RetirementProjector;
        $this->today = Carbon::create(2026, 7, 6);
    }

    private function plan(array $attributes = []): RetirementPlan
    {
        return (new RetirementPlan)->forceFill($attributes + [
            'birth_date' => '1986-07-06', // exactly 40 on $this->today
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            // Null: the ordinary state, where the target is worked out from the
            // spend below rather than stated. A test wanting an override passes
            // one in.
            'target_amount' => null,
            'retirement_spend_monthly' => null,
            'spend_growth_pct' => 2.5,
            // Zero, so the hand-computed figures below stay plain compounding.
            // The retirement tax has its own tests at the end.
            'retirement_tax_rate_pct' => 0,
        ]);
    }

    private function assumptions(RetirementPlan $plan, Collection $accounts): RetirementAssumptions
    {
        return RetirementAssumptions::forCurrentCourse(
            $plan,
            $this->projector->monthsToRetirement($plan, $this->today),
            $this->projector->monthsToDeath($plan, $this->today),
            $this->projector->blendedReturn($accounts),
        );
    }

    private function account(array $attributes = []): RetirementAccount
    {
        return (new RetirementAccount)->forceFill($attributes + [
            'id' => 1,
            'name' => '401(k)',
            'balance' => 100000,
            'monthly_contribution' => 500,
            'employer_match_monthly' => 250,
            'expected_return_pct' => 6,
        ]);
    }

    public function test_future_value_matches_hand_computed_case(): void
    {
        // 25 years = 300 months, i = 0.005, growth = 1.005^300 ≈ 4.46497
        // FV = 100000×4.46497 + 750×((4.46497−1)/0.005) ≈ 446497 + 519745 ≈ 966242
        $result = $this->projector->project($this->plan(), collect([$this->account()]), $this->today);

        $this->assertSame(300, $result['months_to_retirement']);
        // Now the walk's own figure rather than the closed form's, and the two
        // still agree to the dollar on a plan with no milestones — which is the
        // point of asserting a hand-computed number here at all.
        $this->assertEqualsWithDelta(966242, $result['projected_total'], 100);
    }

    /**
     * Nobody has said what retirement costs, so there is no question to answer.
     *
     * The state this replaced was the defect: a target the user typed made
     * every plan scorable whether or not anything was known about the drawdown,
     * and a pot could read 200% healthy while running dry.
     */
    public function test_a_plan_with_no_spend_figure_has_no_score(): void
    {
        $result = $this->projector->project($this->plan(), collect([$this->account()]), $this->today);

        $this->assertNull($result['health_score']);
        $this->assertSame('unknown', $result['status']);
        $this->assertNull($result['target_amount']);
        $this->assertFalse($result['has_own_target']);
    }

    /**
     * The oracle for the whole feature: the contribution the planner names is
     * the one that lands the balance on zero at life expectancy.
     *
     * Asserted against simulate() — the money walk — rather than against a
     * number written here, so it proves the inverse agrees with the forward
     * model instead of proving that two copies of one formula match.
     */
    public function test_the_required_contribution_makes_the_money_last(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 6000]);
        $accounts = collect([$this->account()]);

        $outlook = $this->projector->outlook($plan, $accounts, null, $this->today);

        $this->assertNotNull($outlook->requiredContribution);
        $this->assertGreaterThan(0, $outlook->requiredContribution);

        $walk = $this->projector->simulate(
            $accounts,
            $this->assumptions($plan, $accounts),
            $outlook->requiredContribution,
            72000,
        );

        // Within a month's spending of zero. An exact zero is not available and
        // should not be asked for: the figure is quoted to the cent because it
        // is shown to a person, and a rounded cent per month compounds into a
        // few dollars across a 25-year drawdown.
        $this->assertLessThan(6000, abs(end($walk['years'])));
    }

    /** The same statement pulled through the other lever. */
    public function test_the_sustainable_spend_makes_the_money_last(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 6000]);
        $accounts = collect([$this->account()]);

        $outlook = $this->projector->outlook($plan, $accounts, null, $this->today);

        $this->assertNotNull($outlook->sustainableSpendMonthly);

        $walk = $this->projector->simulate(
            $accounts,
            $this->assumptions($plan, $accounts),
            // The contribution the outlook itself composed at: the account's
            // own $500. The $250 employer match rides along in `a` and is not
            // part of the figure either slider moves.
            500.0,
            $outlook->sustainableSpendMonthly * 12,
        );

        $this->assertLessThan($outlook->sustainableSpendMonthly, abs(end($walk['years'])));
    }

    /**
     * And the third: a pot of exactly the required size lasts exactly as long.
     *
     * This is the figure the situation form offers and the chart draws a line
     * at, so it is worth pinning independently of the two contribution levers.
     */
    public function test_the_required_pot_is_what_the_drawdown_consumes(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 6000]);
        $accounts = collect([$this->account()]);

        $outlook = $this->projector->outlook($plan, $accounts, null, $this->today);

        $this->assertNotNull($outlook->requiredPot);
        $this->assertGreaterThan(0, $outlook->requiredPot);

        // A pot short of the requirement runs out; one that meets it does not.
        $this->assertSame(
            $outlook->projectedPot < $outlook->requiredPot,
            $outlook->depletedIndex !== null,
        );
    }

    /** A figure of the reader's own replaces the derived one, and says so. */
    public function test_a_stated_target_overrides_the_derived_one(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 6000, 'target_amount' => 250000]);

        $result = $this->projector->project($plan, collect([$this->account()]), $this->today);

        $this->assertSame(250000.0, $result['target_amount']);
        $this->assertTrue($result['has_own_target']);
        // The need is still computed and still reported beside it — an override
        // moves the goalposts, it does not hide the field.
        $this->assertNotNull($result['required_pot']);
        $this->assertGreaterThan(250000.0, $result['required_pot']);
    }

    /**
     * The defect this whole shape exists to close, stated as a test: a target
     * small enough to clear cannot buy an on_track badge for a pot that empties.
     */
    public function test_a_pot_that_runs_dry_is_never_on_track(): void
    {
        $plan = $this->plan(['retirement_spend_monthly' => 9000, 'target_amount' => 1000]);

        $result = $this->projector->project($plan, collect([$this->account()]), $this->today);

        $this->assertSame(200, $result['health_score']);
        $this->assertNotNull($result['depleted_year']);
        $this->assertSame('at_risk', $result['status']);
    }

    public function test_zero_interest_is_linear(): void
    {
        $account = $this->account([
            'expected_return_pct' => 0, 'balance' => 1000,
            'monthly_contribution' => 100, 'employer_match_monthly' => 0,
        ]);

        $result = $this->projector->project($this->plan(), collect([$account]), $this->today);

        $this->assertSame(31000.0, $result['projected_total']); // 1000 + 100×300
    }

    /**
     * Past the retirement date there is no contribution lever left, which is
     * the one absence RetirementOutlook reports as null rather than as zero —
     * retirement-age-reached owns that case and says something useful about it.
     */
    public function test_already_at_retirement_age_projects_current_balance(): void
    {
        $plan = $this->plan([
            'birth_date' => '1950-01-01', // age 76 > 65
            'life_expectancy' => 95,
            'retirement_spend_monthly' => 4000,
        ]);

        $result = $this->projector->project($plan, collect([$this->account()]), $this->today);

        $this->assertSame(0, $result['months_to_retirement']);
        $this->assertSame(100000.0, $result['projected_total']);
        $this->assertNull($result['required_monthly_contribution']);
        // The pot is still measurable against what the drawdown needs, and on
        // these figures it is nowhere near it.
        $this->assertSame('off_track', $result['status']);
        $this->assertNotNull($result['required_pot']);
    }

    public function test_no_accounts_scores_zero(): void
    {
        $result = $this->projector->project(
            $this->plan(['retirement_spend_monthly' => 4000]),
            collect([]),
            $this->today,
        );

        $this->assertSame(0.0, $result['projected_total']);
        $this->assertSame(0, $result['health_score']);
        $this->assertSame('off_track', $result['status']);
        // And no contribution can close it, because there is nowhere to put
        // one: with no accounts the contribution slider funds nothing, so the
        // lever is reported as absent rather than as a figure that would not
        // work. retirement-no-accounts is the nudge that owns this state.
        $this->assertNull($result['required_monthly_contribution']);
    }

    public function test_on_track_when_the_pot_clears_what_the_drawdown_needs(): void
    {
        $result = $this->projector->project(
            $this->plan(['retirement_spend_monthly' => 1500]),
            collect([$this->account()]),
            $this->today,
        );

        $this->assertSame('on_track', $result['status']);
        $this->assertGreaterThanOrEqual(100, $result['health_score']);
        $this->assertNull($result['depleted_year']);
        // Over-funded: the required contribution sits below the $750/mo already
        // going in, and is floored at zero rather than reported negative.
        $this->assertLessThan(750, $result['required_monthly_contribution']);
    }

    public function test_health_score_caps_at_200(): void
    {
        $result = $this->projector->project(
            $this->plan(['retirement_spend_monthly' => 6000, 'target_amount' => 1000]),
            collect([$this->account()]),
            $this->today,
        );

        $this->assertSame(200, $result['health_score']);
    }

    public function test_retirement_date_is_derived_once(): void
    {
        // The insurance needs projector asks the same question, so both read it
        // from here rather than deriving a second answer.
        $this->assertSame(300, $this->projector->monthsToRetirement($this->plan(), $this->today)); // 25 years
        $this->assertSame(2051, $this->projector->retirementYear($this->plan(), $this->today));
    }

    public function test_months_to_retirement_floors_at_zero_past_the_target_age(): void
    {
        $plan = $this->plan(['target_retirement_age' => 30]);

        $this->assertSame(0, $this->projector->monthsToRetirement($plan, $this->today));
        $this->assertSame(2026, $this->projector->retirementYear($plan, $this->today));
    }

    public function test_value_at_stops_contributing_but_keeps_compounding(): void
    {
        $account = $this->account();

        // Twelve months of paying in, then twelve of growth alone.
        $atTwelve = $this->projector->valueAt($account, 12, 12);
        $coasted = $this->projector->valueAt($account, 24, 12);

        $this->assertEqualsWithDelta($atTwelve * 1.005 ** 12, $coasted, 0.01);
        // Strictly less than paying in for all 24 months
        $this->assertLessThan($this->projector->valueAt($account, 24, 24), $coasted);
    }

    public function test_future_value_is_value_at_with_no_contribution_cap(): void
    {
        // futureValue() delegates, so the retirement page's own numbers are
        // unchanged by the cap the insurance projector needs.
        $account = $this->account();

        foreach ([0, 6, 120, 300] as $months) {
            $this->assertSame(
                $this->projector->valueAt($account, $months, $months),
                $this->projector->futureValue($account, $months),
            );
        }
    }

    public function test_value_at_with_zero_return_pays_in_only_while_contributing(): void
    {
        $account = $this->account(['expected_return_pct' => 0]);

        // 100,000 + 750/mo for 12 of the 24 months, and no growth on the rest
        $this->assertSame(109000.0, $this->projector->valueAt($account, 24, 12));
    }

    /**
     * A pre-tax pot counts net of the retirement tax rate; a Roth one in full.
     *
     * Same account as the hand-computed case at the top (≈ $966,242), so the
     * two figures are that one × 0.85 and that one untouched.
     */
    public function test_a_pre_tax_pot_counts_after_the_retirement_tax(): void
    {
        $plan = $this->plan(['retirement_tax_rate_pct' => 15]);

        $preTax = $this->projector->project($plan, collect([
            $this->account(['tax_treatment' => RetirementTaxTreatment::PreTax]),
        ]), $this->today);
        $roth = $this->projector->project($plan, collect([
            $this->account(['tax_treatment' => RetirementTaxTreatment::Roth]),
        ]), $this->today);

        $this->assertEqualsWithDelta(966242 * 0.85, $preTax['projected_total'], 100);
        $this->assertEqualsWithDelta(966242, $roth['projected_total'], 100);
    }

    /** Only the pre-tax share is taxed: a mixed portfolio scales piece by piece. */
    public function test_a_mixed_portfolio_taxes_only_its_pre_tax_accounts(): void
    {
        $plan = $this->plan(['retirement_tax_rate_pct' => 20]);
        $pre = $this->account(['tax_treatment' => RetirementTaxTreatment::PreTax]);
        $taxable = $this->account([
            'id' => 2, 'name' => 'Brokerage', 'balance' => 50000, 'monthly_contribution' => 200,
            'employer_match_monthly' => 0, 'tax_treatment' => RetirementTaxTreatment::Taxable,
        ]);

        $result = $this->projector->project($plan, collect([$pre, $taxable]), $this->today);

        $expected = $this->projector->futureValue($pre, 300) * 0.8 + $this->projector->futureValue($taxable, 300);
        $this->assertEqualsWithDelta($expected, $result['projected_total'], 1);
    }

    /**
     * The pot is measured against the spend in the same after-tax dollars, so a
     * taxed plan needs more saved, and the required contribution it quotes
     * still makes the money last on the taxed walk.
     */
    public function test_the_required_contribution_covers_the_retirement_tax(): void
    {
        $accounts = collect([$this->account()]);
        $untaxed = $this->projector->outlook($this->plan(['retirement_spend_monthly' => 6000]), $accounts, null, $this->today);

        $plan = $this->plan(['retirement_spend_monthly' => 6000, 'retirement_tax_rate_pct' => 15]);
        $taxed = $this->projector->outlook($plan, $accounts, null, $this->today);

        $this->assertGreaterThan($untaxed->requiredContribution, $taxed->requiredContribution);

        $walk = $this->projector->simulate(
            $accounts,
            $this->assumptions($plan, $accounts),
            $taxed->requiredContribution,
            72000,
        );

        $this->assertLessThan(6000, abs(end($walk['years'])));
    }

    /** A new account with no stored treatment is pre-tax, as the column defaults. */
    public function test_an_account_is_pre_tax_unless_it_says_otherwise(): void
    {
        $this->assertSame(RetirementTaxTreatment::PreTax, (new RetirementAccount)->tax_treatment);
        $this->assertSame(0.85, (new RetirementAccount)->spendableShare($this->plan(['retirement_tax_rate_pct' => 15])));
        $this->assertSame(1.0, $this->account(['tax_treatment' => RetirementTaxTreatment::Roth])
            ->spendableShare($this->plan(['retirement_tax_rate_pct' => 15])));
    }
}
