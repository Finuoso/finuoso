<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class PortfolioTargetFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'stocks_pct' => 80];
    }
}
