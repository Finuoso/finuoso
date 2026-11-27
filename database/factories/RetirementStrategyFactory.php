<?php

namespace Database\Factories;

use App\Enums\RiskProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class RetirementStrategyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->words(2, true),
            'risk_profile' => RiskProfile::Moderate,
            'expected_return_pct' => null,
            'allocation' => null,
            'post_retirement_allocation' => null,
            'post_retirement_return_pct' => null,
            'retirement_age' => null,
            'monthly_contribution' => null,
            'note' => null,
            'applied_at' => null,
        ];
    }

    public function conservative(): static
    {
        return $this->state(['risk_profile' => RiskProfile::Conservative]);
    }

    public function aggressive(): static
    {
        return $this->state(['risk_profile' => RiskProfile::Aggressive]);
    }

    /**
     * A strategy stating its own rate rather than inheriting a preset's, and
     * saying nothing about how that rate is reached.
     *
     * σ falls to RiskProfile::volatilityForReturn() at that rate, which is the
     * state a Custom strategy created before allocations is left in.
     */
    public function custom(float $expected): static
    {
        return $this->state([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => $expected,
        ]);
    }

    /**
     * A strategy stating what it *holds*, with both its return and its σ
     * following from that mix. The ordinary shape of a Custom strategy now.
     *
     * @param  list<float>  $drawdown  an optional after-retirement mix
     */
    public function mix(float $stocks, float $bonds, float $cash, ?array $drawdown = null): static
    {
        return $this->state([
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => $stocks, 'bonds' => $bonds, 'cash' => $cash],
            'post_retirement_allocation' => $drawdown === null ? null : [
                'stocks' => $drawdown[0], 'bonds' => $drawdown[1], 'cash' => $drawdown[2],
            ],
        ]);
    }

    public function applied(): static
    {
        return $this->state(['applied_at' => now()]);
    }
}
