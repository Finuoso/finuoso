<?php

namespace Database\Factories;

use App\Models\Budget;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'budget_id' => Budget::factory(),
            'name' => fake()->words(2, true),
            'amount' => fake()->randomFloat(2, 0, 1000),
            'note' => null,
            'sort_order' => 0,
        ];
    }
}
