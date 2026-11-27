<?php

namespace Database\Factories;

use App\Models\InsuranceLineItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class InsuranceYearOverrideFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'line_item_id' => InsuranceLineItem::factory(),
            'year' => (int) now()->year + fake()->numberBetween(0, 25),
            'amount' => fake()->randomFloat(2, 0, 100000),
            'note' => null,
        ];
    }
}
