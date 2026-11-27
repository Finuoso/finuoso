<?php

namespace Database\Factories;

use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

class HealthCoverageAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'option_id' => HealthCoverageOption::factory(),
            'user_id' => fn (array $a) => HealthCoverageOption::find($a['option_id'])->user_id,
            'member_id' => HealthMember::factory(),
            'plan_id' => HealthPlan::factory(),
        ];
    }
}
