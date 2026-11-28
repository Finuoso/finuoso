<?php

namespace Database\Factories;

use App\Enums\GivingCauseKind;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class GivingCauseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->company(),
            'kind' => GivingCauseKind::Charity,
            'sort_order' => 0,
        ];
    }
}
