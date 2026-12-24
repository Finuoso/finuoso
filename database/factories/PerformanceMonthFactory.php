<?php

namespace Database\Factories;

use App\Models\PerformanceAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

class PerformanceMonthFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => fn (array $attributes) => PerformanceAccount::query()->find($attributes['performance_account_id'])?->user_id,
            'performance_account_id' => PerformanceAccount::factory(),
            'year' => (int) now()->year,
            'month' => 1,
            'starting_balance' => null,
            'contributions' => 0,
            'fees' => 0,
            'withdrawals' => 0,
            'ending_balance' => 10000,
        ];
    }
}
