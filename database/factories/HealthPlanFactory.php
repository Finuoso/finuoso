<?php

namespace Database\Factories;

use App\Enums\FsaKind;
use App\Enums\HealthPlanType;
use App\Models\HealthComparison;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthPlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'comparison_id' => HealthComparison::factory(),
            'user_id' => fn (array $a) => HealthComparison::find($a['comparison_id'])->user_id,
            'name' => 'Plan '.fake()->unique()->numberBetween(1, 99999),
            'plan_type' => HealthPlanType::Ppo,
            'premium_per_period' => 200,
            'premium_pre_tax' => true,
            'hsa_eligible' => false,
            'deductible_individual' => 500,
            'deductible_family' => 1000,
            'deductible_embedded' => true,
            'oop_max_individual' => 3500,
            'oop_max_family' => 7000,
            'coinsurance_pct' => 20,
            'hsa_employee' => 0,
            'hsa_employer' => 0,
            'hsa_via_payroll' => true,
            'fsa_kind' => FsaKind::None,
            'fsa_election' => 0,
            'fsa_employer' => 0,
            'fsa_carryover' => 0,
            'hra_amount' => 0,
            'benefits' => null,
            'sort_order' => 0,
        ];
    }

    public function hdhp(): static
    {
        return $this->state([
            'plan_type' => HealthPlanType::Hdhp,
            'hsa_eligible' => true,
            'deductible_individual' => 3000,
            'deductible_family' => 6000,
            'coinsurance_pct' => 0,
        ]);
    }
}
