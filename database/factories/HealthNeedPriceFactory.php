<?php

namespace Database\Factories;

use App\Models\HealthCareNeed;
use App\Models\HealthPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthNeedPriceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'need_id' => HealthCareNeed::factory(),
            'user_id' => fn (array $a) => HealthCareNeed::find($a['need_id'])->user_id,
            'plan_id' => HealthPlan::factory(),
            'unit_cost' => 120,
        ];
    }
}
