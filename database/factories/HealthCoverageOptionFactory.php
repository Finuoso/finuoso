<?php

namespace Database\Factories;

use App\Models\HealthComparison;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthCoverageOptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'comparison_id' => HealthComparison::factory(),
            'user_id' => fn (array $a) => HealthComparison::find($a['comparison_id'])->user_id,
            'name' => 'Option '.fake()->unique()->numberBetween(1, 99999),
            'sort_order' => 0,
        ];
    }
}
