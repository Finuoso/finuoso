<?php

namespace Database\Factories;

use App\Enums\BillDateStatus;
use App\Models\Bill;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillDateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'bill_id' => Bill::factory(),
            'due_on' => now()->subMonth()->toDateString(),
            'status' => BillDateStatus::Paid,
            'amount' => fake()->randomFloat(2, 5, 900),
            'paid_on' => now()->subMonth()->toDateString(),
        ];
    }
}
