<?php

namespace Database\Factories;

use App\Models\HealthMember;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthScenarioFactory extends Factory
{
    public function definition(): array
    {
        return [
            'member_id' => HealthMember::factory(),
            'comparison_id' => fn (array $a) => HealthMember::find($a['member_id'])->comparison_id,
            'user_id' => fn (array $a) => HealthMember::find($a['member_id'])->user_id,
            'name' => 'A broken arm',
            'items' => [
                ['name' => 'Emergency room', 'service' => 'emergency_room', 'unit_cost' => 2000, 'count' => 1],
                ['name' => 'Physical therapy', 'service' => 'rehab_therapy', 'unit_cost' => 150, 'count' => 6],
            ],
            'chance_pct' => null,
            'sort_order' => 0,
        ];
    }
}
