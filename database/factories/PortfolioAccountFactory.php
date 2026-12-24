<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class PortfolioAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Brokerage '.fake()->unique()->numberBetween(1, 99999),
            'group_name' => null,
            'trade_threshold_pct' => 2,
            'cash' => 0,
            'sort_order' => 0,
        ];
    }
}
