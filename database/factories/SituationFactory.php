<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** Says nothing by default, the state a new account is in: a test states the facts it is about. */
class SituationFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory()];
    }
}
