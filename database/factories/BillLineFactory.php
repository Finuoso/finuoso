<?php

namespace Database\Factories;

use App\Models\Bill;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillLineFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'bill_id' => Bill::factory(),
            'amount' => fake()->randomFloat(2, 5, 900),
            'sort_order' => 0,
        ];
    }
}
