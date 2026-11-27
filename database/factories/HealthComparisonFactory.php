<?php

namespace Database\Factories;

use App\Enums\PayFrequency;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthComparisonFactory extends Factory
{
    public function definition(): array
    {
        $year = (int) now()->year + 1;

        return [
            'user_id' => User::factory(),
            'name' => $year.' Open Enrollment '.fake()->unique()->numberBetween(1, 99999),
            'plan_year' => $year,
            'federal_rate_pct' => 22,
            'state_rate_pct' => 0,
            'fica_applies' => true,
            'pay_periods' => PayFrequency::SemiMonthly,
            'hsa_catch_up' => false,
        ];
    }
}
