<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'year' => fake()->numberBetween(2020, 2027),
            'amount' => fake()->randomFloat(2, 0, 5000),
            'note' => null,
        ];
    }
}
