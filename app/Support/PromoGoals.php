<?php

namespace App\Support;

use App\Enums\GoalTargetSource;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Services\DebtPayoffCalculator;
use App\Services\GoalBudgetReconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Savings goals the reader set up to clear a promotional card, read as that
 * card's payoff plan: the one place a debt projection looks at savings, and it
 * only reads. The promo deadline rule in docs/debt-rules.md says why this is
 * narrower than the debt-goal link that stays declined.
 *
 * Three limits keep it from promising money nobody planned. Only a goal that
 * *names* the card counts; "every debt" says nothing about this one. Only what
 * the goal holds and what its own budget line adds by the deadline counts. And
 * a goal naming several cards pays the earliest deadline first, each dollar
 * once.
 *
 * Every caller that projects the reader's own debts passes them through onto(),
 * or its debt-free date would differ from the Overview's.
 */
final class PromoGoals
{
    /**
     * The same debts, each promotional one carrying the goal that will pay it.
     * No query at all unless a promotion is running.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return Collection<int, DebtAccount>
     */
    public static function onto(Collection $debts, ?Carbon $today = null): Collection
    {
        $today ??= UserClock::today();
        $calculator = app(DebtPayoffCalculator::class);

        $promos = $debts
            ->filter(fn (DebtAccount $d) => $d->hasPromo() && ! $d->promoExpired($today->copy())
                && (float) $d->apr_pct > (float) $d->promo_apr_pct)
            ->sortBy('promo_ends_on');

        if ($promos->isEmpty()) {
            return $debts;
        }

        $open = SavingsGoal::forUser()->open()->with('accounts')->ordered()->get();
        $naming = $open->filter(fn (SavingsGoal $goal) => $goal->target_source === GoalTargetSource::DebtBalances
            && array_intersect(self::named($goal), $promos->pluck('id')->all()) !== []);

        if ($naming->isEmpty()) {
            return $debts;
        }

        // Every open goal, so a line two goals share is not counted whole for each.
        $funding = app(GoalBudgetReconciler::class)->forGoals($open, $today);
        $spent = [];

        foreach ($promos as $debt) {
            $goals = $naming->filter(fn (SavingsGoal $goal) => in_array($debt->id, self::named($goal), true));

            if ($goals->isEmpty()) {
                continue;
            }

            $months = $calculator->payByRequirement($debt, $today)['promo_months'];
            $left = max(0.0, $calculator->balanceAfterMonths($debt, $today, max(1, $months)) - (float) ($debt->balance_target ?? 0));
            $held = $monthly = $amount = 0.0;

            foreach ($goals as $goal) {
                $adds = self::monthly($funding->get($goal->id));
                $has = max(0.0, $goal->currentAmount());
                $used = $spent[$goal->id] ?? 0.0;
                $there = max(0.0, $has + $adds * $months - $used);

                $held += max(0.0, $has - $used);
                $monthly += $adds;
                $amount += $there;
                $spent[$goal->id] = $used + min($there, $left);
                $left = max(0.0, $left - $there);
            }

            $debt->promoGoal = new PromoGoal(
                $goals->pluck('name')->join(', ', ' and '),
                round($held, 2),
                round($monthly, 2),
                round($amount, 2),
                $left <= 0.005,
            );
        }

        return $debts;
    }

    /** @return list<int> */
    private static function named(SavingsGoal $goal): array
    {
        return array_map('intval', $goal->targetDerivation()->params['debt_ids'] ?? []);
    }

    /**
     * This goal's part of its budget line. A line of its own is all of it. On a
     * shared one it is its share of what the goals there need, and nothing when
     * it has no monthly need to share by.
     */
    private static function monthly(?GoalFunding $funding): float
    {
        if ($funding === null) {
            return 0.0;
        }

        if ($funding->others === [] && $funding->unpriced === []) {
            return $funding->budgeted;
        }

        if ($funding->goalNeeds === null || $funding->needed <= 0) {
            return 0.0;
        }

        $share = $funding->budgeted * $funding->goalNeeds / $funding->needed;

        // With a goal on the line nobody can price, the most this one can claim is its need.
        return $funding->unpriced === [] ? $share : min($share, $funding->goalNeeds);
    }
}
