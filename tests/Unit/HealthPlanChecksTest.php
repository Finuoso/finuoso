<?php

namespace Tests\Unit;

use App\Enums\FsaKind;
use App\Enums\PayFrequency;
use App\Models\HealthComparison;
use App\Models\HealthPlan;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthPlanChecks;
use Tests\TestCase;

class HealthPlanChecksTest extends TestCase
{
    private function comparison(int $year = 2026, bool $catchUp = false): HealthComparison
    {
        return (new HealthComparison)->forceFill([
            'id' => 1, 'plan_year' => $year, 'pay_periods' => PayFrequency::Monthly, 'hsa_catch_up' => $catchUp,
        ]);
    }

    private function hdhp(array $attributes = []): HealthPlan
    {
        return (new HealthPlan)->forceFill($attributes + [
            'id' => 1, 'premium_per_period' => 100, 'premium_family' => 300,
            'hsa_eligible' => true, 'deductible_individual' => 3500, 'deductible_family' => 7000,
            'deductible_embedded' => true, 'oop_max_individual' => 7000, 'oop_max_family' => 14000,
            'hsa_employee' => 0, 'hsa_employer' => 0, 'fsa_kind' => FsaKind::None, 'fsa_election' => 0,
            'fsa_employer' => 0, 'fsa_carryover' => 0, 'hra_amount' => 0,
        ]);
    }

    /** @return list<string> */
    private function codes(HealthPlan $plan, int $members = 2, ?HealthComparison $comparison = null): array
    {
        $comparison ??= $this->comparison();

        return array_map(fn ($w) => $w->code,
            HealthPlanChecks::for($comparison, $plan, $members, IrsHealthLimits::forYear($comparison->plan_year)));
    }

    public function test_a_plan_inside_every_limit_raises_nothing(): void
    {
        $this->assertSame([], $this->codes($this->hdhp(['hsa_employee' => 7000, 'hsa_employer' => 1000])));
    }

    public function test_hsa_money_over_the_limit_is_flagged_employer_money_included(): void
    {
        $plan = $this->hdhp(['hsa_employee' => 8000, 'hsa_employer' => 1000]);

        $this->assertSame(['hsa_over_limit'], $this->codes($plan));
        $this->assertSame([], $this->codes($plan, 2, $this->comparison(2026, true)));
    }

    public function test_an_hdhp_deductible_below_the_irs_minimum_is_flagged(): void
    {
        $this->assertContains('hdhp_deductible_low', $this->codes($this->hdhp(['deductible_individual' => 1000]), 1));
    }

    public function test_an_embedded_deductible_below_the_family_minimum_is_flagged(): void
    {
        // The spreadsheet's own HDHP: $3,000 embedded, under 2026's $3,400.
        $plan = $this->hdhp(['deductible_individual' => 3000, 'deductible_family' => 5600]);

        $this->assertSame(['hdhp_embedded_low'], $this->codes($plan));
        $this->assertSame([], $this->codes($plan->forceFill(['deductible_embedded' => false])));
    }

    public function test_a_stated_embedded_deductible_is_the_one_checked_against_the_family_minimum(): void
    {
        // "$2,000 individual, $4,000 family with an embedded $3,500 individual
        // deductible for family coverage" — compliant, since only the embedded
        // figure must reach 2027's $3,500 family minimum.
        $plan = $this->hdhp(['deductible_individual' => 2000, 'deductible_family' => 4000, 'deductible_embedded_individual' => 3500]);
        $comparison = $this->comparison(2027);

        $this->assertSame([], $this->codes($plan, 2, $comparison));
        $this->assertSame([], $this->codes($plan, 1, $comparison));
        $this->assertSame(['hdhp_embedded_low'], $this->codes($plan->forceFill(['deductible_embedded_individual' => null]), 2, $comparison));
    }

    public function test_an_hdhp_out_of_pocket_maximum_above_the_ceiling_is_flagged(): void
    {
        $this->assertSame(['hdhp_oop_high'], $this->codes($this->hdhp(['oop_max_family' => 20000])));
    }

    public function test_fsa_elections_and_carryovers_over_their_limits_are_flagged(): void
    {
        $plan = $this->hdhp(['hsa_eligible' => false, 'fsa_kind' => FsaKind::General, 'fsa_election' => 5000, 'fsa_carryover' => 1000]);

        $this->assertSame(['fsa_over_limit', 'fsa_carryover_over_limit'], $this->codes($plan));
    }

    public function test_an_hra_beside_an_hsa_is_flagged(): void
    {
        $this->assertSame(['hra_with_hsa'], $this->codes($this->hdhp(['hra_amount' => 500, 'hsa_employer' => 500])));
    }

    public function test_a_plan_covering_several_people_with_only_a_self_only_premium_is_flagged(): void
    {
        $plan = $this->hdhp(['premium_family' => null]);

        $this->assertSame(['premium_self_only'], $this->codes($plan, 2));
        $this->assertSame([], $this->codes($plan, 1));
        $this->assertSame([], $this->codes($plan->forceFill(['premium_employee_spouse' => 200]), 2));
    }

    public function test_a_year_with_no_limits_says_so_only_when_accounts_are_involved(): void
    {
        $later = $this->comparison(2040);

        $this->assertSame(['no_limits'], $this->codes($this->hdhp(), 2, $later));
        $this->assertSame([], $this->codes($this->hdhp(['hsa_eligible' => false]), 2, $later));
    }
}
