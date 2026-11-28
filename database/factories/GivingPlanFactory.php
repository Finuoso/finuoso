<?php

namespace Database\Factories;

use App\Enums\GivingPoolSource;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class GivingPlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'year' => (int) now()->year,
            'pool_amount' => 1000,
            'pool_source' => GivingPoolSource::Fixed,
            'pool_derivation' => null,
        ];
    }
}
