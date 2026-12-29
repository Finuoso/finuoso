<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->randomElement([
                'Everyday Checking', 'High-Yield Savings', 'Rewards Card', 'Wallet Cash',
            ]).' '.fake()->numberBetween(1, 999),
            'type' => AccountType::Checking,
            'starting_balance' => fake()->randomFloat(2, 0, 5000),
            'started_on' => now()->subYear()->toDateString(),
            'balance_as_of' => fn (array $attributes) => $attributes['started_on'],
            'active' => true,
        ];
    }
}
