<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtBudgetReconciler;
use Illuminate\Support\Number;

/**
 * The user budgets more for debt than their plan is spending.
 *
 * Both halves of this were already stored and nothing put them side by side:
 * the budget says $600 a month, the minimums come to $210, and the payoff plan
 * quietly assumes $210 because nobody typed anything into "extra payment". The
 * projection is then pessimistic by a third for no reason at all, which is a
 * worse failure than an over-optimistic one — it is the app telling someone
 * their situation is worse than it is.
 */
class DebtBudgetSurplusRule extends GuidanceRule
{
    public function __construct(private DebtBudgetReconciler $reconciler) {}

    public function key(): string
    {
        return 'debt-budget-surplus';
    }

    public function label(): string
    {
        return 'Budgeted debt money not in the plan';
    }

    public function description(): string
    {
        return 'A debt budget that exceeds the minimums, where the payoff plan is not using the difference.';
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

        if ($reconciliation === null || $reconciliation['surplus'] < DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS) {
            return null;
        }

        $settings = DebtPlanSetting::forUser()->first();
        $committed = max(
            (float) ($settings->extra_payment ?? 0),
            (float) ($settings->monthly_pool ?? 0) - ($reconciliation['minimums'] - $reconciliation['kept']),
        );

        // Already spending it: nothing to say.
        if ($committed >= $reconciliation['surplus'] - 0.005) {
            return null;
        }

        $unused = round($reconciliation['surplus'] - max(0, $committed), 2);

        return new Nudge(
            key: $this->key(),
            title: Number::currency($unused).'/mo of your debt budget is not in the plan',
            body: 'You budget '.Number::currency($reconciliation['budgeted']).' a month across the '
                .'categories that pay your debts, and the minimums only come to '
                .Number::currency($reconciliation['minimums']).'. Your payoff projection is not counting '
                .'the difference, so it is telling you the debt takes longer than it needs to.',
            ctaLabel: 'Put it in the plan',
            ctaUrl: route('debt-advisor.debts'),
            context: [
                'budgeted' => $reconciliation['budgeted'],
                'minimums' => $reconciliation['minimums'],
                'unused' => $unused,
            ],
        );
    }
}
