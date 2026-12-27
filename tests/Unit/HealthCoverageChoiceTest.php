<?php

namespace Tests\Unit;

use App\Enums\HealthCoverageTier;
use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Services\HealthPlanCostCalculator;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthCoverageChoice;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

/**
 * Coverage choices: each plan for everyone, and stored mixes of plans. A mix's
 * year is the sum of its enrollments' years, which is only honest because
 * separate plans adjudicate separately — so the tests below pin that sum, the
 * one figure that crosses enrollments (the shared family HSA limit), and the
 * mixes the household could not actually make.
 */
class HealthCoverageChoiceTest extends TestCase
{
    use BuildsHealthModels;

    private HealthPlanCostCalculator $calculator;

    private HealthMember $alex;

    private HealthMember $sam;

    private HealthMember $kit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new HealthPlanCostCalculator;
        $this->alex = $this->member(0, 'Alex');
        $this->sam = $this->member(1, 'Sam');
        $this->kit = $this->member(2, 'Kit', 'child');
        foreach ([[$this->alex, 900, 2], [$this->sam, 4000, 1], [$this->kit, 150, 6]] as [$member, $cost, $count]) {
            $member->setRelation('needs', collect([$this->need($member, $cost, $count)]));
        }
    }

    /** @param array<int, int> $assignments member id => plan id */
    private function option(int $id, string $name, array $assignments): HealthCoverageOption
    {
        $option = (new HealthCoverageOption)->forceFill(['id' => $id, 'comparison_id' => 1, 'name' => $name]);
        $option->setRelation('assignments', collect($assignments)->map(
            fn (int $planId, int $memberId) => (new HealthCoverageAssignment)->forceFill(['member_id' => $memberId, 'plan_id' => $planId])
        )->values());

        return $option;
    }

    /** @param list<HealthPlan> $plans */
    private function household(array $plans, array $options = [], array $attributes = []): HealthComparison
    {
        $comparison = $this->comparison($attributes);
        $comparison->setRelation('members', collect([$this->alex, $this->sam, $this->kit]));
        $comparison->setRelation('plans', collect($plans));
        $comparison->setRelation('coverageOptions', collect($options));

        return $comparison;
    }

    private function needs(HealthComparison $comparison)
    {
        return $comparison->members->flatMap(fn ($member) => $member->needs)->values();
    }

    public function test_a_plan_for_everyone_costs_exactly_what_the_plan_does(): void
    {
        $plan = $this->plan(['premium_per_period' => 300, 'hsa_eligible' => true, 'hsa_employee' => 2000]);
        $comparison = $this->household([$plan], [], ['federal_rate_pct' => 22]);
        $limits = IrsHealthLimits::forYear(2026);

        $choice = HealthCoverageChoice::forComparison($comparison)[$plan->id];
        foreach ([...HealthUsageLevel::cases(), null] as $level) {
            $this->assertEquals(
                $this->calculator->estimate($comparison, $plan, $this->needs($comparison), 3, $level, $limits)->net(),
                $this->calculator->estimateChoice($comparison, $choice, $this->needs($comparison), $level, $limits)->net(),
            );
        }
    }

    public function test_a_split_costs_the_sum_of_each_plan_over_its_own_people_at_its_own_tier(): void
    {
        $acme = $this->plan(['name' => 'Acme', 'sponsor_member_id' => $this->alex->id, 'premium_per_period' => 100, 'premium_family' => 500]);
        $beta = $this->plan(['name' => 'Beta', 'sponsor_member_id' => $this->sam->id, 'premium_per_period' => 150,
            'premium_employee_children' => 300, 'premium_family' => 700, 'deductible_individual' => 3000, 'deductible_family' => 6000]);
        $split = $this->option(7, 'Split', [$this->alex->id => $acme->id, $this->sam->id => $beta->id, $this->kit->id => $beta->id]);
        $comparison = $this->household([$acme, $beta], [$split]);
        $limits = IrsHealthLimits::forYear(2026);

        $result = $this->calculator->compare($comparison);
        $mix = $result->estimate(-7, 'medium');

        // Alex alone on Acme's self-only premium; Sam and Kit on Beta's
        // self + children, each plan with its own deductible.
        $alone = $this->calculator->run($this->calculator->prepare($comparison, $acme, $this->alex->needs,
            HealthCoverageTier::Employee), 1, HealthUsageLevel::Medium, $limits);
        $rest = $this->calculator->run($this->calculator->prepare($comparison, $beta, $this->sam->needs->concat($this->kit->needs),
            HealthCoverageTier::EmployeeChildren), 2, HealthUsageLevel::Medium, $limits);

        $this->assertSame(1200.0 + 3600.0, $mix->premiums);
        $this->assertSame(round($alone->net() + $rest->net(), 2), $mix->net());
        $this->assertCount(2, $mix->parts);
        $this->assertSame(['Split'], [$result->choices[-7]->name]);
        $this->assertSame('Alex: Acme (self only) · Sam and Kit: Beta (self + children)', $result->choices[-7]->describe());
    }

    public function test_the_receipt_of_a_split_still_adds_up_to_its_net(): void
    {
        $a = $this->plan(['premium_per_period' => 100, 'hra_amount' => 500]);
        $b = $this->plan(['premium_per_period' => 200, 'fsa_kind' => 'general', 'fsa_election' => 1000]);
        $comparison = $this->household([$a, $b], [$this->option(3, 'Mix', [$this->alex->id => $a->id, $this->sam->id => $b->id, $this->kit->id => $b->id])]);

        foreach (['low', 'medium', 'high', 'worst'] as $column) {
            $estimate = $this->calculator->compare($comparison)->estimate(-3, $column);
            $this->assertEqualsWithDelta(array_sum(array_column($estimate->receiptRows(), 'amount')), $estimate->net(), 0.005);
        }
    }

    public function test_one_plans_fsa_pays_the_family_on_the_other_plan_before_anything_is_forfeited(): void
    {
        // Alex has no care at all; the FSA rides on Alex's plan. Sam and Kit
        // owe at least $1,000 on theirs, which the FSA pays rather than lose.
        $this->alex->setRelation('needs', collect());
        $fsa = $this->plan(['fsa_kind' => 'general', 'fsa_election' => 500, 'fsa_employer' => 200]);
        $other = $this->plan();
        $comparison = $this->household([$fsa, $other], [
            $this->option(1, 'Split', [$this->alex->id => $fsa->id, $this->sam->id => $other->id, $this->kit->id => $other->id]),
        ]);
        $alone = $this->calculator->run($this->calculator->prepare($comparison, $fsa, collect(), HealthCoverageTier::Employee), 1, HealthUsageLevel::Medium, IrsHealthLimits::forYear(2026));

        $mix = $this->calculator->compare($comparison)->estimate(-1, 'medium');

        $this->assertSame(500.0, $alone->fsaForfeitedEmployee);
        $this->assertSame(0.0, $mix->fsaForfeitedEmployee);
        $this->assertSame(200.0, $mix->employerFsa);
        $this->assertSame(700.0, $mix->fsaUsed);
        $this->assertEqualsWithDelta(array_sum(array_column($mix->receiptRows(), 'amount')), $mix->net(), 0.005);
    }

    public function test_a_limited_purpose_fsa_pays_only_the_other_plans_dental_and_vision(): void
    {
        $this->alex->setRelation('needs', collect());
        $this->sam->setRelation('needs', collect([
            $this->need($this->sam, 4000, 1),
            $this->need($this->sam, 120, 1, ['service' => HealthService::Vision]),
        ]));
        $fsa = $this->plan(['fsa_kind' => 'limited', 'fsa_election' => 500]);
        $other = $this->plan();
        $comparison = $this->household([$fsa, $other], [
            $this->option(1, 'Split', [$this->alex->id => $fsa->id, $this->sam->id => $other->id, $this->kit->id => $other->id]),
        ]);

        $mix = $this->calculator->compare($comparison)->estimate(-1, 'medium');

        $this->assertSame(120.0, $mix->fsaUsed);
        $this->assertSame(380.0, $mix->fsaForfeitedEmployee);
    }

    public function test_spouses_share_one_family_hsa_limit_once_either_has_family_coverage(): void
    {
        $family = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 6000, 'deductible_individual' => 3000, 'deductible_family' => 6000]);
        $self = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 4000, 'deductible_individual' => 3000, 'deductible_family' => 6000]);
        $comparison = $this->household([$family, $self], [
            $this->option(1, 'Split', [$this->alex->id => $self->id, $this->sam->id => $family->id, $this->kit->id => $family->id]),
        ], ['federal_rate_pct' => 10]);

        $mix = $this->calculator->compare($comparison)->estimate(-1, 'medium');

        // $6,000 + $4,000 against the 2026 family limit of $8,750: $1,250 too
        // much, which saved no tax at 10%.
        $this->assertSame(125.0, $mix->hsaSharedLimitLost);
        $this->assertContains('hsa_shared_limit', array_column($mix->receiptRows(), 'key'));
    }

    public function test_two_self_only_hsas_keep_a_limit_each(): void
    {
        $a = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 4000, 'deductible_individual' => 3000, 'deductible_family' => 6000]);
        $b = $this->plan(['hsa_eligible' => true, 'hsa_employee' => 4000, 'deductible_individual' => 3000, 'deductible_family' => 6000]);
        $comparison = $this->household([$a, $b], [], ['federal_rate_pct' => 10]);
        $comparison->setRelation('members', collect([$this->alex, $this->sam]));
        $comparison->setRelation('coverageOptions', collect([$this->option(1, 'Apart', [$this->alex->id => $a->id, $this->sam->id => $b->id])]));

        $mix = $this->calculator->compare($comparison)->estimate(-1, 'medium');

        $this->assertSame(0.0, $mix->hsaSharedLimitLost);
        $this->assertSame(800.0, $mix->contributionTaxSavings);
    }

    public function test_a_mix_that_leaves_someone_out_is_listed_but_never_cheapest(): void
    {
        $a = $this->plan(['premium_per_period' => 500]);
        $b = $this->plan(['premium_per_period' => 600]);
        $comparison = $this->household([$a, $b], [$this->option(4, 'Partial', [$this->alex->id => $a->id, $this->sam->id => $b->id])]);

        $result = $this->calculator->compare($comparison);

        $this->assertSame(['Kit is not on any plan in this option.'], $result->choices[-4]->problems);
        $this->assertArrayHasKey(-4, $result->estimates);
        $this->assertNotContains(-4, $result->cheapest('medium'));
        $this->assertFalse($result->isCheapest(-4, 'low'));
    }

    public function test_an_employer_plan_cannot_cover_others_without_its_employee(): void
    {
        $acme = $this->plan(['name' => 'Acme', 'sponsor_member_id' => $this->alex->id]);
        $beta = $this->plan(['name' => 'Beta']);
        $choice = HealthCoverageChoice::fromOption(
            $this->option(1, 'Wrong', [$this->alex->id => $beta->id, $this->sam->id => $acme->id, $this->kit->id => $acme->id]),
            [$acme->id => $acme, $beta->id => $beta], [$this->alex, $this->sam, $this->kit],
        );

        $this->assertSame(["Acme is offered through Alex's employer, so it can only cover others if Alex is on it too."], $choice->problems);
    }

    public function test_a_healthcare_fsa_rules_out_the_other_spouses_hsa(): void
    {
        $fsa = $this->plan(['name' => 'Acme', 'fsa_kind' => 'general', 'fsa_election' => 2000]);
        $hsa = $this->plan(['name' => 'Beta', 'hsa_eligible' => true, 'hsa_employee' => 3000]);
        $choice = HealthCoverageChoice::fromOption(
            $this->option(1, 'Mix', [$this->alex->id => $fsa->id, $this->sam->id => $hsa->id, $this->kit->id => $hsa->id]),
            [$fsa->id => $fsa, $hsa->id => $hsa], [$this->alex, $this->sam, $this->kit],
        );

        $this->assertFalse($choice->isValid());
        $this->assertStringContainsString('rules out the HSA on Beta', $choice->problems[0]);
    }

    /** "Add your household" names the reader "You", which takes no 's and no "is". */
    public function test_the_problems_speak_to_the_reader_when_the_person_is_you(): void
    {
        $this->alex->name = 'You';
        $acme = $this->plan(['name' => 'Acme', 'sponsor_member_id' => $this->alex->id]);
        $beta = $this->plan(['name' => 'Beta']);
        $problems = fn (array $on) => HealthCoverageChoice::fromOption(
            $this->option(1, 'Wrong', $on), [$acme->id => $acme, $beta->id => $beta], [$this->alex, $this->sam],
        )->problems;

        $this->assertSame(
            ['Acme is offered through your employer, so it can only cover others if you are on it too.'],
            $problems([$this->alex->id => $beta->id, $this->sam->id => $acme->id]),
        );
        $this->assertSame(['You are not on any plan in this option.'], $problems([$this->sam->id => $beta->id]));
    }
}
