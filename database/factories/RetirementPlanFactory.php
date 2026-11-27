<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class RetirementPlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'birth_date' => fake()->dateTimeBetween('-60 years', '-25 years')->format('Y-m-d'),
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            // Null rather than a figure, for the same reason the spend below is:
            // *derive it for me* is the ordinary state, and a factory handing
            // out a random target would put every test back on the unsourced
            // number the derivation replaced. A test wanting an override sets
            // one.
            'target_amount' => null,
            // Null rather than a figure: never estimated is the state a new
            // user is actually in, and it is the one a guidance rule watches
            // for. A factory that quietly supplied one would hide the nudge
            // from every test that did not think to unset it.
            'retirement_spend_monthly' => null,
            'spend_growth_pct' => 2.5,
            'spend_derivation' => null,
        ];
    }
}
