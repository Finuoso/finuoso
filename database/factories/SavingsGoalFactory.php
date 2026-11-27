<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class SavingsGoalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Emergency Fund', 'Vacation', 'New Car', 'Home Down Payment']),
            'target_amount' => fake()->randomFloat(2, 1000, 60000),
            'target_date' => fake()->dateTimeBetween('+6 months', '+5 years')->format('Y-m-d'),
            'current_amount' => fake()->randomFloat(2, 0, 20000),
            'started_on' => fake()->dateTimeBetween('-2 years', 'now')->format('Y-m-d'),
        ];
    }

    /** No target date: a goal that tracks a balance with no deadline. */
    public function ongoing(): static
    {
        return $this->state(fn () => ['target_date' => null]);
    }
}
