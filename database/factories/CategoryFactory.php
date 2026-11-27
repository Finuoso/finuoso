<?php

namespace Database\Factories;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class CategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'group_name' => fake()->randomElement(['Housing', 'Transportation', 'Food', 'Income', 'Insurance']),
            'cash_flow' => CashFlow::Expense,
            'show_as' => fake()->randomElement(SpendingStyle::cases()),
        ];
    }

    public function income(): static
    {
        return $this->state(['cash_flow' => CashFlow::Income, 'group_name' => 'Income']);
    }

    public function transfer(): static
    {
        return $this->state(['cash_flow' => CashFlow::Transfer, 'group_name' => 'Transfers']);
    }
}
