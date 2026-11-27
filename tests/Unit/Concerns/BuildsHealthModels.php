<?php

namespace Tests\Unit\Concerns;

use App\Enums\HealthService;
use App\Enums\PayFrequency;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;

/**
 * In-memory health comparisons for the query-free engine's unit tests: models
 * built with forceFill and their relations set by hand, never saved, which is
 * exactly what HealthPlanCostCalculator's query-free contract allows.
 */
trait BuildsHealthModels
{
    private int $nextId = 1;

    protected function comparison(array $attributes = []): HealthComparison
    {
        return (new HealthComparison)->forceFill($attributes + [
            'id' => 1, 'name' => 'Test', 'plan_year' => 2026, 'federal_rate_pct' => 0, 'state_rate_pct' => 0,
            'fica_applies' => false, 'pay_periods' => PayFrequency::Monthly, 'hsa_catch_up' => false,
        ]);
    }

    protected function plan(array $attributes = []): HealthPlan
    {
        return (new HealthPlan)->forceFill($attributes + [
            'id' => $this->nextId++, 'comparison_id' => 1, 'name' => 'Plan', 'plan_type' => 'ppo',
            'premium_per_period' => 0, 'premium_pre_tax' => true, 'hsa_eligible' => false,
            'deductible_individual' => 1000, 'deductible_family' => 2000, 'deductible_embedded' => true,
            'oop_max_individual' => 3000, 'oop_max_family' => 6000, 'coinsurance_pct' => 20,
            'hsa_employee' => 0, 'hsa_employer' => 0, 'hsa_via_payroll' => true,
            'fsa_kind' => 'none', 'fsa_election' => 0, 'fsa_employer' => 0, 'fsa_carryover' => 0,
            'hra_amount' => 0, 'benefits' => null,
        ]);
    }

    protected function member(int $sort = 0, string $name = 'Alex', string $role = 'adult'): HealthMember
    {
        return (new HealthMember)->forceFill(['id' => $this->nextId++, 'comparison_id' => 1, 'name' => $name, 'role' => $role, 'sort_order' => $sort]);
    }

    /** @param array<int, float> $prices plan id => billed amount under that plan */
    protected function need(HealthMember $member, float $unitCost, int|array $counts, array $attributes = [], array $prices = []): HealthCareNeed
    {
        [$low, $medium, $high] = is_array($counts) ? $counts : [$counts, $counts, $counts];
        $need = (new HealthCareNeed)->forceFill($attributes + [
            'id' => $this->nextId++, 'member_id' => $member->id, 'name' => 'Need', 'service' => HealthService::Specialist,
            'unit_cost' => $unitCost, 'low_count' => $low, 'medium_count' => $medium, 'high_count' => $high, 'sort_order' => 0,
        ]);
        $need->setRelation('member', $member);
        $need->setRelation('prices', collect($prices)->map(
            fn (float $amount, int $planId) => (new HealthNeedPrice)->forceFill(['plan_id' => $planId, 'unit_cost' => $amount])
        )->values());

        return $need;
    }
}
