<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\DebtAccount;
use App\Models\User;
use App\Services\DebtBudgetReconciler;
use Illuminate\Support\Number;

/**
 * The budget funds less than the debts' minimums require.
 *
 * The mirror of DebtBudgetSurplusRule, reading the other half of the same
 * reconciliation: DebtBudgetReconciler::forUser() already returns a
 * `shortfall` figure (max(0, minimums - budgeted)) alongside `surplus`
 * (max(0, budgeted - minimums)) — the two are mutually exclusive by
 * construction, so at most one of these two rules ever fires for a given user.
 * Where the surplus case makes the payoff projection needlessly pessimistic,
 * this case makes it needlessly optimistic: the plan is assuming payments the
 * budget does not actually cover.
 */
class DebtPaymentUnderbudgetedRule extends GuidanceRule
{
    public function __construct(private DebtBudgetReconciler $reconciler) {}

    public function key(): string
    {
        return 'debt-payment-underbudgeted';
    }

    public function label(): string
    {
        return 'Debt budget short of the minimums';
    }

    public function description(): string
    {
        return 'A debt budget that does not cover the minimums your payoff plan assumes.';
    }

    public function priority(): int
    {
        return 45;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->whereNotNull('category_id')->doesntExist()
            ? 'once a debt is linked to the budget category that pays it'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $reconciliation = $this->reconciler->forUser(DebtAccount::forUser()->open()->get());

        if ($reconciliation === null || $reconciliation['shortfall'] < DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: Number::currency($reconciliation['shortfall']).'/mo short of your debts\' minimums',
            body: 'You budget '.Number::currency($reconciliation['budgeted']).' a month across the '
                .'categories that pay your debts, but the minimums come to '
                .Number::currency($reconciliation['minimums']).'. Your payoff projection assumes the '
                .'minimums get paid regardless, so it is telling you the debt takes less time and money '
                .'than your budget can actually deliver.',
            ctaLabel: 'Review your debt budget',
            ctaUrl: route('debt-advisor.debts'),
            severity: Severity::Warning,
            context: [
                'budgeted' => $reconciliation['budgeted'],
                'minimums' => $reconciliation['minimums'],
                'shortfall' => $reconciliation['shortfall'],
            ],
        );
    }
}
