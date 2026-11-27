<?php

namespace Tests\Unit;

use App\Enums\FsaKind;
use App\Enums\HealthCoverageTier;
use App\Enums\HealthPremiumPeriod;
use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Enums\PayFrequency;
use App\Models\HealthComparison;
use App\Models\HealthPlan;
use App\Services\HealthPlanCostCalculator;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthPlanEstimate;
use Illuminate\Support\Collection;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

class HealthPlanCostCalculatorTest extends TestCase
{
    use BuildsHealthModels;

    private HealthPlanCostCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new HealthPlanCostCalculator;
    }

    private function estimate(HealthPlan $plan, array $needs, int $members = 1, ?HealthUsageLevel $level = HealthUsageLevel::Medium, ?HealthComparison $comparison = null): HealthPlanEstimate
    {
        $comparison ??= $this->comparison();

        return $this->calculator->estimate($comparison, $plan, new Collection($needs), $members, $level,
            IrsHealthLimits::forYear($comparison->plan_year));
    }

    private function rule(string $rule, ?float $copay = null, ?float $coinsurance = null): array
    {
        return ['rule' => $rule, 'copay' => $copay, 'coinsurance_pct' => $coinsurance];
    }

    // --- Placing claims in the year -------------------------------------

    public function test_claims_are_spread_evenly_and_centered_in_their_slots(): void
    {
        $this->assertSame([6], [HealthPlanCostCalculator::monthOf(0, 1)]);
        $this->assertSame([3, 9], array_map(fn ($k) => HealthPlanCostCalculator::monthOf($k, 2), [0, 1]));
        $this->assertSame([1, 4, 7, 10], array_map(fn ($k) => HealthPlanCostCalculator::monthOf($k, 4), range(0, 3)));
        $this->assertSame(range(0, 11), array_map(fn ($k) => HealthPlanCostCalculator::monthOf($k, 12), range(0, 11)));
    }

    // --- Each cost-share rule ------------------------------------------

    public function test_the_default_rule_is_deductible_then_the_plans_coinsurance(): void
    {
        $estimate = $this->estimate($this->plan(), [$this->need($this->member(), 1500, 1)]);

        // $1,000 deductible, then 20% of the remaining $500.
        $this->assertSame(1100.0, $estimate->medicalOop);
    }

    public function test_coinsurance_after_a_partly_met_deductible_charges_the_remainder_not_the_whole_deductible(): void
    {
        // The spreadsheet's sign error: it subtracted the met deductible a
        // second time. Claim one meets $600; claim two owes the last $400 of the
        // deductible and 20% of the other $200.
        $estimate = $this->estimate($this->plan(), [$this->need($this->member(), 600, 2)]);

        $this->assertSame(1040.0, $estimate->medicalOop);
    }

    public function test_a_copay_counts_toward_the_out_of_pocket_maximum_but_not_the_deductible(): void
    {
        $plan = $this->plan(['benefits' => ['specialist' => $this->rule('copay', 40)]]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 215, 3, ['sort_order' => 0]),
            $this->need($member, 1500, 1, ['service' => HealthService::OutpatientSurgery, 'sort_order' => 1]),
        ]);

        // 3 × $40, then the surgery still meets the whole $1,000 deductible.
        $this->assertSame(120.0 + 1100.0, $estimate->medicalOop);
    }

    public function test_a_copay_larger_than_the_bill_costs_only_the_bill(): void
    {
        $plan = $this->plan(['benefits' => ['specialist' => $this->rule('copay', 50)]]);

        $this->assertSame(30.0, $this->estimate($plan, [$this->need($this->member(), 30, 1)])->medicalOop);
    }

    public function test_preventive_care_costs_nothing_by_default(): void
    {
        $estimate = $this->estimate($this->plan(), [
            $this->need($this->member(), 300, 1, ['service' => HealthService::Preventive]),
        ]);

        $this->assertSame(0.0, $estimate->medicalOop);
    }

    public function test_coinsurance_without_a_deductible_uses_the_plans_rate_when_the_row_has_none(): void
    {
        $plan = $this->plan(['benefits' => ['specialist' => $this->rule('coinsurance')]]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 500, 1, ['sort_order' => 0]),
            $this->need($member, 1500, 1, ['service' => HealthService::Imaging, 'sort_order' => 1]),
        ]);

        // $100 coinsurance, and the imaging still meets the full deductible.
        $this->assertSame(100.0 + 1100.0, $estimate->medicalOop);
    }

    public function test_deductible_then_copay_switches_to_the_copay_once_the_deductible_is_met(): void
    {
        $plan = $this->plan(['benefits' => ['rx_tier1_retail' => $this->rule('deductible_then_copay', 10)]]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 100, 12, ['service' => HealthService::RxTier1Retail, 'sort_order' => 0]),
            $this->need($member, 1000, 1, ['service' => HealthService::OutpatientSurgery, 'sort_order' => 1]),
        ]);

        // Jan–Jun: six fills at $100 (deductible $600 met). July: the fill
        // pays $100 (→ $700), then the surgery pays the last $300 plus 20% of
        // $700. Aug–Dec: five fills at the $10 copay.
        $this->assertSame(600.0 + 100.0 + 440.0 + 50.0, $estimate->medicalOop);
        $this->assertSame(6, $estimate->deductibleMetMonth);
    }

    public function test_a_claim_that_straddles_the_deductible_pays_the_rest_of_it_and_then_the_copay(): void
    {
        $plan = $this->plan([
            'deductible_individual' => 250,
            'benefits' => ['rx_tier1_retail' => $this->rule('deductible_then_copay', 10)],
        ]);
        $estimate = $this->estimate($plan, [
            $this->need($this->member(), 100, 12, ['service' => HealthService::RxTier1Retail]),
        ]);

        // $100, $100, then $50 + $10, then nine $10 copays.
        $this->assertSame(350.0, $estimate->medicalOop);
    }

    public function test_uncovered_care_and_dental_are_paid_in_full_outside_the_out_of_pocket_maximum(): void
    {
        $plan = $this->plan([
            'oop_max_individual' => 100,
            'benefits' => ['rehab_therapy' => $this->rule('not_covered')],
        ]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 1000, 1, ['sort_order' => 0]),
            $this->need($member, 200, 2, ['service' => HealthService::RehabTherapy, 'sort_order' => 1]),
            $this->need($member, 150, 1, ['service' => HealthService::Dental, 'sort_order' => 2]),
        ]);

        $this->assertSame(100.0, $estimate->medicalOop);
        $this->assertSame(550.0, $estimate->outsidePlan);
        $this->assertSame(150.0, $estimate->outsideDentalVision);
    }

    // --- Deductibles and the coverage tier ----------------------------

    public function test_an_embedded_deductible_lets_one_person_reach_coinsurance_alone(): void
    {
        [$a, $b] = [$this->member(0, 'A'), $this->member(1, 'B')];
        $needs = [$this->need($a, 1500, 1), $this->need($b, 500, 1)];

        // A meets their own $1,000 and pays 20% of $500; B is still in theirs.
        $this->assertSame(1100.0 + 500.0, $this->estimate($this->plan(), $needs, 2)->medicalOop);
    }

    public function test_a_stated_embedded_deductible_applies_under_family_coverage_and_not_alone(): void
    {
        // "$1,000 individual, $3,000 family with an embedded $1,500 individual
        // deductible for family coverage": three figures, as an HSA plan states them.
        $plan = $this->plan(['deductible_family' => 3000, 'deductible_embedded_individual' => 1500]);
        $need = fn () => [$this->need($this->member(), 2000, 1)];

        // In a family A meets $1,500 of their own, then 20% of $500.
        $this->assertSame(1500.0 + 100.0, $this->estimate($plan, $need(), 2)->medicalOop);
        // Alone on the plan, the self-only $1,000 applies, then 20% of $1,000.
        $this->assertSame(1000.0 + 200.0, $this->estimate($plan, $need(), 1)->medicalOop);
        // Blank reads as the per-person deductible, as every plan did before.
        $blank = $this->plan(['deductible_family' => 3000]);
        $this->assertSame(1000.0 + 200.0, $this->estimate($blank, $need(), 2)->medicalOop);
    }

    public function test_an_aggregate_deductible_waits_for_the_family_figure(): void
    {
        [$a, $b] = [$this->member(0, 'A'), $this->member(1, 'B')];
        $needs = [$this->need($a, 1500, 1), $this->need($b, 500, 1)];
        $plan = $this->plan(['deductible_embedded' => false]);

        // Nobody reaches coinsurance until $2,000 is met between them.
        $this->assertSame(2000.0, $this->estimate($plan, $needs, 2)->medicalOop);
    }

    public function test_the_family_deductible_can_be_met_before_anyone_meets_their_own(): void
    {
        [$a, $b, $c] = [$this->member(0, 'A'), $this->member(1, 'B'), $this->member(2, 'C')];
        $needs = [$this->need($a, 800, 1), $this->need($b, 800, 1), $this->need($c, 800, 1)];

        // $800 + $800, then C owes only the family's last $400 plus 20% of $400.
        $this->assertSame(800.0 + 800.0 + 480.0, $this->estimate($this->plan(), $needs, 3)->medicalOop);
    }

    public function test_a_household_of_one_ignores_the_family_figures(): void
    {
        $estimate = $this->estimate($this->plan(), [$this->need($this->member(), 3000, 1)], 1);

        $this->assertFalse($estimate->family);
        $this->assertSame(1000.0 + 400.0, $estimate->medicalOop);
    }

    // --- Out-of-pocket caps -------------------------------------------

    public function test_the_per_person_cap_applies_under_family_coverage_even_with_an_aggregate_deductible(): void
    {
        [$a, $b] = [$this->member(0, 'A'), $this->member(1, 'B')];
        $plan = $this->plan([
            'deductible_embedded' => false, 'oop_max_individual' => 1500, 'oop_max_family' => 3000, 'coinsurance_pct' => 50,
        ]);

        // A would owe $6,000 and stops at their own $1,500 (all of it deductible).
        // B then owes the family's last $500 of deductible plus half of $500.
        $estimate = $this->estimate($plan, [$this->need($a, 10000, 1), $this->need($b, 1000, 1)], 2);

        $this->assertSame(1500.0 + 750.0, $estimate->medicalOop);
    }

    public function test_the_family_cap_applies_across_people(): void
    {
        [$a, $b, $c] = [$this->member(0, 'A'), $this->member(1, 'B'), $this->member(2, 'C')];
        $plan = $this->plan(['oop_max_individual' => 3000, 'oop_max_family' => 5000, 'coinsurance_pct' => 50]);
        $needs = [$this->need($a, 10000, 1), $this->need($b, 10000, 1), $this->need($c, 10000, 1)];

        $estimate = $this->estimate($plan, $needs, 3);

        $this->assertSame(5000.0, $estimate->medicalOop);
        $this->assertSame(6, $estimate->oopMaxMetMonth);
    }

    public function test_a_claim_that_straddles_the_cap_pays_only_what_is_left_under_it(): void
    {
        $plan = $this->plan(['deductible_individual' => 500, 'oop_max_individual' => 1000]);
        $estimate = $this->estimate($plan, [$this->need($this->member(), 2000, 2)]);

        // March: $500 + 20% of $1,500 = $800. September: only $200 is left.
        $this->assertSame(1000.0, $estimate->medicalOop);
        $this->assertSame(9, $estimate->oopMaxMetMonth);
    }

    public function test_a_plan_price_override_applies_to_that_plan_only(): void
    {
        $cheap = $this->plan();
        $other = $this->plan();
        $need = $this->need($this->member(), 200, 1, [], [$cheap->id => 100]);

        $this->assertSame(100.0, $this->estimate($cheap, [$need])->medicalOop);
        $this->assertSame(200.0, $this->estimate($other, [$need])->medicalOop);
    }

    // --- Accounts --------------------------------------------------------

    public function test_an_hra_pays_covered_care_up_to_its_amount_and_nothing_outside_the_plan(): void
    {
        $plan = $this->plan(['hra_amount' => 500]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 1500, 1),
            $this->need($member, 100, 1, ['service' => HealthService::Vision]),
        ]);

        $this->assertSame(500.0, $estimate->hraReimbursed);
        $this->assertSame(1100.0 + 100.0 - 500.0, $estimate->net());
    }

    public function test_an_fsa_carries_over_its_allowance_and_forfeits_employer_money_first(): void
    {
        $plan = $this->plan([
            'fsa_kind' => FsaKind::General, 'fsa_election' => 1000, 'fsa_employer' => 200, 'fsa_carryover' => 100,
        ]);
        $comparison = $this->comparison(['federal_rate_pct' => 20]);
        $estimate = $this->estimate($plan, [$this->need($this->member(), 500, 1)], 1, HealthUsageLevel::Medium, $comparison);

        // $1,200 in, $500 spent, $100 carried, $600 lost: the employer's $200
        // first, then $400 of the household's own.
        $this->assertSame(500.0, $estimate->fsaUsed);
        $this->assertSame(100.0, $estimate->fsaCarried);
        $this->assertSame(200.0, $estimate->fsaForfeitedEmployer);
        $this->assertSame(400.0, $estimate->fsaForfeitedEmployee);
        $this->assertSame(0.0, $estimate->employerFsa);
        $this->assertSame(200.0, $estimate->contributionTaxSavings);
        $this->assertSame(500.0 - 200.0 + 400.0, $estimate->net());
    }

    public function test_a_limited_purpose_fsa_pays_dental_and_vision_only(): void
    {
        $plan = $this->plan(['fsa_kind' => FsaKind::Limited, 'fsa_election' => 300]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 500, 1),
            $this->need($member, 200, 1, ['service' => HealthService::Dental]),
        ]);

        $this->assertSame(200.0, $estimate->fsaUsed);
        $this->assertSame(100.0, $estimate->fsaForfeitedEmployee);
    }

    public function test_hsa_contributions_through_payroll_also_escape_fica(): void
    {
        $comparison = $this->comparison(['federal_rate_pct' => 22, 'state_rate_pct' => 5, 'fica_applies' => true]);
        $payroll = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 1000, 'deductible_individual' => 2000]);
        $direct = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 1000, 'hsa_via_payroll' => false, 'deductible_individual' => 2000]);

        $this->assertSame(346.5, $this->estimate($payroll, [], 1, HealthUsageLevel::Medium, $comparison)->contributionTaxSavings);
        $this->assertSame(270.0, $this->estimate($direct, [], 1, HealthUsageLevel::Medium, $comparison)->contributionTaxSavings);
    }

    public function test_only_the_hsa_contribution_within_the_limit_saves_tax(): void
    {
        $comparison = $this->comparison(['federal_rate_pct' => 10]);
        $plan = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 4000, 'hsa_employer' => 1000]);

        // 2026 self-only: $4,400, of which the employer used $1,000.
        $this->assertSame(340.0, $this->estimate($plan, [], 1, HealthUsageLevel::Medium, $comparison)->contributionTaxSavings);

        // The age-55 catch-up adds $1,000 of room.
        $catchUp = $this->comparison(['federal_rate_pct' => 10, 'hsa_catch_up' => true]);
        $this->assertSame(400.0, $this->estimate($plan, [], 1, HealthUsageLevel::Medium, $catchUp)->contributionTaxSavings);

        // Two people covered: the $8,750 family limit.
        $this->assertSame(400.0, $this->estimate($plan, [], 2, HealthUsageLevel::Medium, $comparison)->contributionTaxSavings);
    }

    public function test_a_year_with_no_bundled_limits_caps_nothing(): void
    {
        $comparison = $this->comparison(['federal_rate_pct' => 10, 'plan_year' => 2040]);
        $plan = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 9000]);

        $this->assertSame(900.0, $this->estimate($plan, [], 1, HealthUsageLevel::Medium, $comparison)->contributionTaxSavings);
    }

    public function test_hsa_money_is_ignored_on_a_plan_that_cannot_carry_one(): void
    {
        $plan = $this->plan(['hsa_employee' => 1000, 'hsa_employer' => 500]);
        $estimate = $this->estimate($plan, [], 1, HealthUsageLevel::Medium, $this->comparison(['federal_rate_pct' => 20]));

        $this->assertSame(0.0, $estimate->employerHsa);
        $this->assertSame(0.0, $estimate->contributionTaxSavings);
    }

    public function test_an_unspent_hsa_balance_is_carried_forward_and_never_subtracted(): void
    {
        $plan = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 1000, 'hsa_employer' => 500]);
        $estimate = $this->estimate($plan, [$this->need($this->member(), 600, 1)]);

        $this->assertSame(900.0, $estimate->hsaCarriedForward);
        // Employer money counts; the household's own carried balance does not.
        $this->assertSame(600.0 - 500.0, $estimate->net());
    }

    // --- Premiums and tax -------------------------------------------------

    public function test_pre_tax_premiums_save_income_tax_and_fica(): void
    {
        $comparison = $this->comparison([
            'federal_rate_pct' => 22, 'state_rate_pct' => 0.35, 'fica_applies' => true, 'pay_periods' => PayFrequency::SemiMonthly,
        ]);
        $pre = $this->estimate($this->plan(['premium_per_period' => 100]), [], 1, HealthUsageLevel::Medium, $comparison);
        $post = $this->estimate($this->plan(['premium_per_period' => 100, 'premium_pre_tax' => false]), [], 1, HealthUsageLevel::Medium, $comparison);

        $this->assertSame(2400.0, $pre->premiums);
        $this->assertSame(720.0, $pre->premiumTaxSavings);
        $this->assertSame(0.0, $post->premiumTaxSavings);
    }

    public function test_a_premium_entered_per_month_is_charged_twelve_times_whatever_the_pay_frequency(): void
    {
        $biweekly = $this->comparison(['pay_periods' => PayFrequency::Biweekly]);
        $monthly = $this->plan(['premium_per_period' => 500, 'premium_family' => 1200, 'spousal_surcharge_per_period' => 50,
            'premium_period' => HealthPremiumPeriod::Month]);
        $perPaycheck = $this->plan(['premium_per_period' => 500]);

        $this->assertSame(6000.0, $this->estimate($monthly, [], 1, HealthUsageLevel::Medium, $biweekly)->premiums);
        // Family tier plus the surcharge, still twelve times.
        $this->assertSame(15000.0, $this->calculator->prepare($biweekly, $monthly, new Collection, HealthCoverageTier::Family)->premiums);
        $this->assertSame(13000.0, $this->estimate($perPaycheck, [], 1, HealthUsageLevel::Medium, $biweekly)->premiums);
    }

    // --- The worst case ---------------------------------------------------

    public function test_the_worst_case_reaches_the_applicable_out_of_pocket_maximum(): void
    {
        $plan = $this->plan(['premium_per_period' => 100]);
        $member = $this->member();
        $needs = [$this->need($member, 100, [0, 0, 2], ['service' => HealthService::Dental])];

        $single = $this->estimate($plan, $needs, 1, null);
        $family = $this->estimate($plan, $needs, 2, null);

        $this->assertSame(3000.0, $single->medicalOop);
        $this->assertSame(6000.0, $family->medicalOop);
        // Care outside the plan has no maximum to reach; it is read from High.
        $this->assertSame(200.0, $single->outsidePlan);
        $this->assertSame(1200.0 + 3000.0 + 200.0, $single->net());
    }

    // --- Per person ------------------------------------------------------

    public function test_the_care_cost_splits_by_person_and_adds_back_up(): void
    {
        // A family on an aggregate deductible: Alex's surgery meets most of
        // it, so Sam's visit is charged in full while Alex's follow-up is not.
        [$alex, $sam] = [$this->member(0, 'Alex'), $this->member(1, 'Sam')];
        $plan = $this->plan(['deductible_embedded' => false]);
        $estimate = $this->estimate($plan, [
            $this->need($alex, 1800, 1),
            $this->need($sam, 300, 1),
            $this->need($alex, 100, 1, ['service' => HealthService::Dental]),
        ], 2);

        $byMember = $estimate->byMember();
        $this->assertSame(array_sum($byMember), $estimate->careCost());
        $this->assertSame(1900.0, $byMember[$alex->id]); // 1,800 toward the deductible, plus dental at cost
        $this->assertSame(220.0, $byMember[$sam->id]);   // 200 finishes the family deductible, then 20% of the last 100
    }

    // --- The result ----------------------------------------------------------

    public function test_the_receipt_always_adds_up_to_the_net_cost(): void
    {
        $plan = $this->plan([
            'premium_per_period' => 250, 'hra_amount' => 300, 'fsa_kind' => FsaKind::General,
            'fsa_election' => 700, 'fsa_employer' => 100,
        ]);
        $comparison = $this->comparison(['federal_rate_pct' => 24, 'state_rate_pct' => 4.63, 'fica_applies' => true]);
        $member = $this->member();
        $estimate = $this->estimate($plan, [
            $this->need($member, 2500, 1),
            $this->need($member, 80, 1, ['service' => HealthService::Vision]),
        ], 1, HealthUsageLevel::High, $comparison);

        $this->assertEqualsWithDelta(
            array_sum(array_column($estimate->receiptRows(), 'amount')),
            $estimate->net(),
            0.001,
        );
    }

    public function test_the_comparison_marks_ties_as_cheapest_together(): void
    {
        $comparison = $this->comparison();
        $member = $this->member();
        $member->setRelation('needs', collect([$this->need($member, 400, 1)]));
        $a = $this->plan(['name' => 'A']);
        $b = $this->plan(['name' => 'B']);
        $c = $this->plan(['name' => 'C', 'deductible_individual' => 100]);
        $comparison->setRelation('members', collect([$member]));
        $comparison->setRelation('plans', collect([$a, $b, $c]));

        $result = $this->calculator->compare($comparison);

        $this->assertSame([$c->id], $result->cheapest('medium'));
        $this->assertSame([$a->id, $b->id, $c->id], $result->cheapest('worst'));
        $this->assertTrue($result->isCheapest($a->id, 'worst'));
    }

    /**
     * The sample in the user's HIC2023 spreadsheet, rebuilt with each plan's
     * terms entered once and the arithmetic corrected — 2023 limits, the
     * federal rate alone, as the sheet had it.
     *
     * Where the figures part from the sheet's, the sheet was wrong: the PPO's
     * lab and imaging now meet its deductible and 20% as its own Coverage tab
     * said (the estimator charged them $0), and the HDHP's prescriptions switch
     * to their copay once the deductible is met (the sheet charged full price
     * all year, which is why its High figure was $4,025.24).
     */
    public function test_the_spreadsheet_sample_with_its_arithmetic_corrected(): void
    {
        $comparison = $this->comparison(['plan_year' => 2023, 'federal_rate_pct' => 24, 'pay_periods' => PayFrequency::SemiMonthly]);
        [$owner, $partner, $child1, $child2] = [
            $this->member(0, 'Owner'), $this->member(1, 'Partner'), $this->member(2, 'Child 1'), $this->member(3, 'Child 2'),
        ];

        $partner->setRelation('needs', collect([
            $this->need($partner, 67.99, [12, 12, 12], ['service' => HealthService::RxTier1Retail, 'sort_order' => 0]),
            $this->need($partner, 58.59, [4, 4, 4], ['service' => HealthService::RxTier2Retail, 'sort_order' => 1]),
            $this->need($partner, 400, [0, 1, 1], ['service' => HealthService::DiagnosticTest, 'sort_order' => 2]),
            $this->need($partner, 1500, [0, 0, 1], ['service' => HealthService::Imaging, 'sort_order' => 3]),
            $this->need($partner, 215, [0, 1, 2], ['sort_order' => 4]),
        ]));
        $child1->setRelation('needs', collect([$this->need($child1, 215, [0, 2, 2])]));
        $child2->setRelation('needs', collect([$this->need($child2, 215, [0, 1, 1])]));
        $owner->setRelation('needs', collect());

        $ppo = $this->plan([
            'name' => 'PPO', 'premium_per_period' => 405,
            'deductible_individual' => 500, 'deductible_family' => 1000, 'oop_max_individual' => 3500, 'oop_max_family' => 7000,
            'coinsurance_pct' => 20, 'fsa_kind' => FsaKind::General, 'fsa_election' => 500,
            'benefits' => [
                'specialist' => $this->rule('copay', 40),
                'rx_tier1_retail' => $this->rule('copay', 15),
                'rx_tier2_retail' => $this->rule('copay', 45),
            ],
        ]);
        $hdhp = $this->plan([
            'name' => 'HDHP', 'premium_per_period' => 338, 'hsa_eligible' => true,
            'deductible_individual' => 3000, 'deductible_family' => 5600, 'oop_max_individual' => 3500, 'oop_max_family' => 7000,
            'coinsurance_pct' => 0, 'hsa_employee' => 6750, 'hsa_employer' => 1000,
            'benefits' => [
                'rx_tier1_retail' => $this->rule('deductible_then_copay', 10),
                'rx_tier2_retail' => $this->rule('deductible_then_copay', 35),
            ],
        ]);
        $comparison->setRelation('members', collect([$owner, $partner, $child1, $child2]));
        $comparison->setRelation('plans', collect([$ppo, $hdhp]));

        $result = $this->calculator->compare($comparison);
        $oop = fn (HealthPlan $plan, string $column) => $result->estimate($plan->id, $column)->medicalOop;

        // PPO: Rx copays $180 + $180 every year. Medium adds the $400 lab
        // (deductible) and four $40 visits; High adds the $1,500 imaging
        // ($100 deductible left, then 20% of $1,400) and five visits.
        $this->assertSame(360.0, $oop($ppo, 'low'));
        $this->assertSame(360.0 + 400.0 + 160.0, $oop($ppo, 'medium'));
        $this->assertSame(360.0 + 400.0 + 100.0 + 280.0 + 200.0, $oop($ppo, 'high'));

        // HDHP, low: nobody reaches $3,000, so every fill is full price.
        $this->assertSame(1050.24, $oop($hdhp, 'low'));
        // Medium: still under every deductible — full price throughout.
        $this->assertSame(1050.24 + 400.0 + 4 * 215.0, $oop($hdhp, 'medium'));
        // High: the partner's lab and imaging in July take them to $2,708.11;
        // fills carry on at full price until the October visit meets the last
        // $29.33 of their $3,000, and the last three fills (two monthly, one
        // quarterly) cost their copays. Partner $3,055, children $645.
        $this->assertSame(3700.0, $oop($hdhp, 'high'));
        $this->assertSame(9, $result->estimate($hdhp->id, 'high')->deductibleMetMonth);

        // The sheet had no worst case. Here it is premiums after tax, the
        // family maximum, and the FSA's tax saving. The HDHP adds the employer's $1,000 and the tax saved on
        // $6,750 — the 2023 family limit of $7,750 less the employer's share.
        $this->assertSame(14267.2, $result->estimate($ppo->id, 'worst')->net()); // 9,720 − 2,332.80 + 7,000 − 120
        $this->assertSame(10545.12, $result->estimate($hdhp->id, 'worst')->net()); // 8,112 − 1,946.88 + 7,000 − 1,000 − 1,620
    }
}
