<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class DebtAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Visa', 'Car Loan', 'Student Loan', 'Store Card']),
            'balance' => fake()->randomFloat(2, 500, 40000),
            'apr_pct' => fake()->randomFloat(2, 3, 28),
            'minimum_payment' => fake()->randomFloat(2, 25, 600),
        ];
    }
}
