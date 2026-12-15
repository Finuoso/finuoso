<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class RetirementAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['401(k)', 'Roth IRA', 'Traditional IRA', 'Brokerage']),
            'balance' => fake()->randomFloat(2, 0, 400000),
            'monthly_contribution' => fake()->randomFloat(2, 0, 2000),
            'employer_match_monthly' => fake()->randomFloat(2, 0, 500),
            'employer_match_rate_pct' => 100,
            'expected_return_pct' => fake()->randomFloat(2, 3, 9),
            'allocation' => null,
        ];
    }
}
