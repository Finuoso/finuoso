<?php

namespace Database\Factories;

use App\Enums\AssetKind;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AssetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Home', 'Car', 'Truck', 'Cabin']).' '.fake()->unique()->numberBetween(1, 99999),
            'kind' => fake()->randomElement(AssetKind::cases()),
            'value' => fake()->randomFloat(2, 5000, 500000),
            'valued_on' => now()->toDateString(),
        ];
    }
}
