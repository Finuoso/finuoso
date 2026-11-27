<?php

namespace Tests\Unit;

use App\Enums\HealthCoverageTier;
use App\Enums\HealthUsageLevel;
use App\Services\HealthPlanCostCalculator;
use App\Support\Data\IrsHealthLimits;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

class HealthCoverageTierTest extends TestCase
{
    use BuildsHealthModels;

    public function test_the_tier_is_read_from_who_is_on_the_plan(): void
    {
        $alex = $this->member(0, 'Alex');
        $sam = $this->member(1, 'Sam');
        $kid = $this->member(2, 'Kid', 'child');
        $plan = $this->plan(['sponsor_member_id' => $alex->id]);

        $this->assertSame(HealthCoverageTier::Employee, HealthCoverageTier::for($plan, [$alex]));
        $this->assertSame(HealthCoverageTier::EmployeeSpouse, HealthCoverageTier::for($plan, [$alex, $sam]));
        $this->assertSame(HealthCoverageTier::EmployeeChildren, HealthCoverageTier::for($plan, [$alex, $kid]));
        $this->assertSame(HealthCoverageTier::Family, HealthCoverageTier::for($plan, [$alex, $sam, $kid]));
    }

    public function test_the_sponsor_is_the_subscriber_wherever_they_sit_in_the_list(): void
    {
        $alex = $this->member(0, 'Alex');
        $sam = $this->member(1, 'Sam');
        $plan = $this->plan(['sponsor_member_id' => $sam->id]);

        $this->assertSame($sam, HealthCoverageTier::subscriber($plan, [$alex, $sam]));
    }

    public function test_a_plan_without_a_sponsor_hangs_the_others_off_its_first_adult(): void
    {
        $kid = $this->member(0, 'Kid', 'child');
        $sam = $this->member(1, 'Sam');
        $plan = $this->plan();

        $this->assertSame($sam, HealthCoverageTier::subscriber($plan, [$kid, $sam]));
        $this->assertSame(HealthCoverageTier::EmployeeChildren, HealthCoverageTier::for($plan, [$kid, $sam]));
        $this->assertSame(HealthCoverageTier::Employee, HealthCoverageTier::for($plan, [$kid]));
    }

    public function test_a_blank_tier_reads_the_next_one_up(): void
    {
        $one = $this->plan(['premium_per_period' => 100]);
        foreach (HealthCoverageTier::cases() as $tier) {
            $this->assertSame(100.0, $tier->premiumFor($one), $tier->value);
        }

        $tiered = $this->plan(['premium_per_period' => 100, 'premium_family' => 400, 'premium_employee_spouse' => 250]);
        $this->assertSame(100.0, HealthCoverageTier::Employee->premiumFor($tiered));
        $this->assertSame(250.0, HealthCoverageTier::EmployeeSpouse->premiumFor($tiered));
        $this->assertSame(400.0, HealthCoverageTier::EmployeeChildren->premiumFor($tiered));
        $this->assertSame(400.0, HealthCoverageTier::Family->premiumFor($tiered));
    }

    public function test_the_calculator_charges_the_tier_and_the_surcharge_only_with_a_second_adult(): void
    {
        $calculator = new HealthPlanCostCalculator;
        $comparison = $this->comparison();
        $limits = IrsHealthLimits::forYear(2026);
        $plan = $this->plan(['premium_per_period' => 100, 'premium_family' => 400, 'premium_employee_children' => 250, 'spousal_surcharge_per_period' => 50]);
        $premiums = fn (HealthCoverageTier $tier) => $calculator->run(
            $calculator->prepare($comparison, $plan, collect(), $tier), 1, HealthUsageLevel::Medium, $limits,
        )->premiums;

        // Monthly pay periods: twelve of each.
        $this->assertSame(1200.0, $premiums(HealthCoverageTier::Employee));
        $this->assertSame(3000.0, $premiums(HealthCoverageTier::EmployeeChildren));
        $this->assertSame((400.0 + 50) * 12, $premiums(HealthCoverageTier::EmployeeSpouse));
        $this->assertSame((400.0 + 50) * 12, $premiums(HealthCoverageTier::Family));
    }

    public function test_the_whole_household_is_the_default_tier(): void
    {
        $calculator = new HealthPlanCostCalculator;
        $alex = $this->member(0, 'Alex');
        $kid = $this->member(1, 'Kid', 'child');
        $comparison = $this->comparison();
        $comparison->setRelation('members', collect([$alex, $kid]));
        $plan = $this->plan(['premium_per_period' => 100, 'premium_employee_children' => 250]);

        $year = $calculator->prepare($comparison, $plan, collect());

        $this->assertSame(3000.0, $year->premiums);
    }
}
