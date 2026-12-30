<?php

namespace Database\Factories;

use App\Enums\GivingLineSource;
use App\Models\Category;
use App\Models\GivingPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

class GivingPlanLineFactory extends Factory
{
    public function definition(): array
    {
        // Parent first, so the owner is read off the plan rather than fabricated.
        return [
            'giving_plan_id' => GivingPlan::factory(),
            'user_id' => fn (array $a) => GivingPlan::find($a['giving_plan_id'])->user_id,
            'category_id' => fn (array $a) => Category::factory()->create(['user_id' => $a['user_id']])->id,
            'source' => GivingLineSource::Fixed,
            'pct' => null,
            'amount' => 100,
        ];
    }
}
