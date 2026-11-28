<?php

namespace App\Modules;

use App\Enums\GoalTargetSource;
use App\Models\SavingsGoal;
use App\Models\User;

class LifeInsuranceModule extends Module
{
    public const KEY = 'life-insurance';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Life Insurance';
    }

    public function description(): string
    {
        return 'Work out how much cover your household would need in every future year, and compare it against the policies you hold.';
    }

    public function helpKey(): string
    {
        return 'life-insurance';
    }

    public function homeRoute(): string
    {
        return 'life-insurance.index';
    }

    public function routePatterns(): array
    {
        return ['life-insurance.*', 'insurance.*'];
    }

    /**
     * A savings goal whose target is worked out from a coverage gap is the one
     * core record that reads this module. Its `target_amount` is authoritative and
     * the recipe sits beside it (the derived-target rule), so releasing one is
     * dropping the recipe: the goal keeps the figure it shows today.
     */
    public function linkedRecords(User $user): array
    {
        return $this->derivedGoals($user)
            ->map(fn (SavingsGoal $goal) => "Savings goal \u{201C}{$goal->name}\u{201D} works out its target from your coverage gap; it will keep its current target.")
            ->all();
    }

    public function releaseLinks(User $user): void
    {
        SavingsGoal::query()
            ->where('user_id', $user->id)
            ->where('target_source', GoalTargetSource::InsuranceGap)
            ->update(['target_source' => null, 'target_derivation' => null]);
    }

    private function derivedGoals(User $user)
    {
        return SavingsGoal::query()
            ->where('user_id', $user->id)
            ->where('target_source', GoalTargetSource::InsuranceGap)
            ->orderBy('name')
            ->get();
    }
}
