<?php

namespace Database\Factories;

use App\Enums\HealthService;
use App\Models\HealthMember;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthCareNeedFactory extends Factory
{
    public function definition(): array
    {
        return [
            'member_id' => HealthMember::factory(),
            'user_id' => fn (array $a) => HealthMember::find($a['member_id'])->user_id,
            'name' => 'Office visit',
            'service' => HealthService::PrimaryCare,
            'unit_cost' => 150,
            'low_count' => 1,
            'medium_count' => 2,
            'high_count' => 4,
            'sort_order' => 0,
        ];
    }
}
