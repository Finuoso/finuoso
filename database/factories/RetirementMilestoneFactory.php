<?php

namespace Database\Factories;

use App\Enums\MilestoneAnchor;
use App\Models\RetirementMilestone;
use App\Models\RetirementStrategy;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RetirementMilestone>
 */
class RetirementMilestoneFactory extends Factory
{
    protected $model = RetirementMilestone::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'strategy_id' => null,
            'type' => 'spend_change',
            'anchor' => MilestoneAnchor::Age,
            'anchor_offset' => 75,
            'sort_order' => 0,
            'params' => ['mode' => 'share', 'share_pct' => 85],
            'note' => null,
        ];
    }

    /** Belonging to a strategy — a proposal rather than a fact. */
    public function forStrategy(RetirementStrategy $strategy): static
    {
        return $this->state(fn () => [
            'user_id' => $strategy->user_id,
            'strategy_id' => $strategy->id,
        ]);
    }

    public function at(MilestoneAnchor $anchor, int $offset): static
    {
        return $this->state(fn () => ['anchor' => $anchor, 'anchor_offset' => $offset]);
    }

    public function ofType(string $type, array $params): static
    {
        return $this->state(fn () => ['type' => $type, 'params' => $params]);
    }

    public function allocationShift(int $fromId, int $toId, float $percent): static
    {
        return $this->ofType('allocation_shift', [
            'from_account_id' => $fromId,
            'to_account_id' => $toId,
            'percent' => $percent,
        ]);
    }

    public function income(float $monthly, float $growth = 0.0, ?MilestoneAnchor $endAnchor = null, ?int $endOffset = null): static
    {
        return $this->ofType('income_stream', array_filter([
            'monthly_amount' => $monthly,
            'growth_pct' => $growth,
            'end_anchor' => $endAnchor?->value,
            'end_offset' => $endOffset,
        ], fn ($v) => $v !== null));
    }

    public function oneOff(float $amount, bool $inflate = false, ?int $accountId = null): static
    {
        return $this->ofType('one_off', [
            'amount' => $amount,
            'inflate' => $inflate,
            'account_id' => $accountId,
        ]);
    }

    public function returnChange(float $pct, ?int $accountId = null): static
    {
        return $this->ofType('return_change', [
            'account_id' => $accountId,
            'return_pct' => $pct,
        ]);
    }
}
