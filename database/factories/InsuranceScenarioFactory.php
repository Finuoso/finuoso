<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class InsuranceScenarioFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'If '.fake()->unique()->firstName().' dies',
            'start_year' => (int) now()->year,
            'end_year' => (int) now()->year + 25,
        ];
    }
}
