<?php

namespace Database\Factories;

use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class TransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => Account::factory(),
            'date' => now()->subDays(fake()->numberBetween(0, 60))->toDateString(),
            'payee' => fake()->company(),
            'amount' => fake()->randomFloat(2, -400, -5),
            'status' => TransactionStatus::Uncleared,
            'source' => TransactionSource::Manual,
        ];
    }

    public function inflow(): static
    {
        return $this->state(fn () => ['amount' => fake()->randomFloat(2, 5, 3000)]);
    }

    public function outflow(): static
    {
        return $this->state(fn () => ['amount' => fake()->randomFloat(2, -400, -5)]);
    }

    public function cleared(): static
    {
        return $this->state(fn () => ['status' => TransactionStatus::Cleared]);
    }
}
