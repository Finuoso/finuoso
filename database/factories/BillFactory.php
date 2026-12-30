<?php

namespace Database\Factories;

use App\Enums\BillFrequency;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->randomElement(['Rent', 'Internet', 'Car insurance', 'Streaming']),
            'amount' => fake()->randomFloat(2, 5, 900),
            'frequency' => BillFrequency::Monthly,
            'anchor_on' => now()->addWeek()->toDateString(),
        ];
    }
}
