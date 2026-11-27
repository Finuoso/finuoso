<?php

namespace App\Support;

use App\Models\SavingsGoal;

/**
 * Savings balances offered as a lump sum, as name-and-amount pairs.
 *
 * One of the two places debt and savings touch, and deliberately the weaker
 * kind of touch: the number is **captured** into an action's params when the
 * user clicks it and never read again. There is no column on either model, no
 * link and nothing owed to AccountLinkReleaser, because nothing here is a live
 * value — see the debt-savings contact rule in docs/debt-rules.md for why a
 * bidirectional link was declined.
 *
 * It lives here rather than on a controller because two pages now offer the
 * same buttons — the Plans tab's lump-sum action modal and the offer analyzer —
 * and two copies of "which goals have money in them" would eventually disagree
 * about the ordering or the zero filter.
 */
final class GoalSeeds
{
    /** @return list<array{name: string, amount: float}> */
    public static function forUser(): array
    {
        return SavingsGoal::forUser()->open()->with('accounts')->ordered()->get()
            ->map(fn (SavingsGoal $goal) => [
                'name' => $goal->name,
                'amount' => round($goal->currentAmount(), 2),
            ])
            ->filter(fn (array $seed) => $seed['amount'] > 0)
            ->values()
            ->all();
    }
}
