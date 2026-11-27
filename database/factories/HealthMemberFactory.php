<?php

namespace Database\Factories;

use App\Models\HealthComparison;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthMemberFactory extends Factory
{
    public function definition(): array
    {
        // Parent first, so the owner can be read off it: a member belongs to
        // whoever owns its comparison, never to a second fabricated user.
        return [
            'comparison_id' => HealthComparison::factory(),
            'user_id' => fn (array $a) => HealthComparison::find($a['comparison_id'])->user_id,
            'name' => fake()->unique()->firstName(),
            'sort_order' => 0,
        ];
    }
}
