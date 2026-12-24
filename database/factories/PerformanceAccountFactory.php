<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class PerformanceAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Brokerage '.fake()->unique()->randomLetter().fake()->unique()->numberBetween(1, 9999),
            'strategy' => 'Index funds',
            'is_benchmark' => false,
            'sort_order' => 0,
        ];
    }

    public function benchmark(): static
    {
        return $this->state(['name' => 'Benchmark '.fake()->unique()->numberBetween(1, 9999), 'strategy' => null, 'is_benchmark' => true]);
    }
}
