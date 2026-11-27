<?php

namespace Database\Factories;

use App\Enums\InsurancePolicyType;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuredPerson;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class InsurancePolicyFactory extends Factory
{
    public function definition(): array
    {
        $startYear = (int) now()->year - fake()->numberBetween(0, 5);

        return [
            'user_id' => User::factory(),
            'plan_id' => InsurancePolicyPlan::factory(),
            'name' => fake()->randomElement(['Employer Group Term', 'Term 20', 'Term 30']),
            // A policy always names someone; tests that care whether it counts
            // for a scenario pass the *same* person to both factories.
            'insured_id' => InsuredPerson::factory(),
            'type' => InsurancePolicyType::Term,
            'coverage_amount' => fake()->randomElement([100000, 250000, 500000, 1000000]),
            'start_year' => $startYear,
            'end_year' => $startYear + fake()->numberBetween(10, 30),
            'annual_premium' => fake()->randomFloat(2, 300, 1500),
        ];
    }

    public function wholeLife(float $annualIncreasePct = 2.0, ?int $asOfYear = null): static
    {
        return $this->state(fn () => [
            'name' => 'Whole Life',
            'type' => InsurancePolicyType::WholeLife,
            'end_year' => null,
            'annual_increase_pct' => $annualIncreasePct,
            'coverage_as_of_year' => $asOfYear ?? (int) now()->year,
        ]);
    }
}
