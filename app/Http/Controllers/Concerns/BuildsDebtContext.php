<?php

namespace App\Http\Controllers\Concerns;

use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Services\DebtPlanProjector;
use App\Services\PaymentCapacityService;
use App\Support\CurrentUser;
use App\Support\PromoGoals;

/**
 * The payload every debt-advisor tab needs: the user's debts, their plan
 * library, the single settings row, the comparison of all of it, and what the
 * budget can actually fund.
 *
 * Fetched once per request for the same reason BuildsInsuranceContext fetches
 * its projection pools once — the Plans tab projects every plan the user owns,
 * and doing the lookups per plan would make the page cost grow with the
 * library it exists to display.
 */
trait BuildsDebtContext
{
    protected function debtContext(DebtPlanProjector $projector): array
    {
        $settings = DebtPlanSetting::forUser()->first()
            ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]);

        // open() is the single seam that takes a paid-off debt out of the whole
        // advisor at once. Every consumer below — the projector, the calculator,
        // DebtBudgetReconciler and PaymentCapacityService — reads this passed
        // collection rather than querying, so a closed debt stops claiming
        // budget, stops carrying its stale minimum into `committed` and stops
        // appearing in a projection, in one place. See the close-out rule in
        // docs/debt-rules.md.
        $debts = PromoGoals::onto(
            DebtAccount::forUser()->open()->with(['category', 'account'])->orderByDesc('apr_pct')->get(),
        );
        $plans = DebtPlan::forUser()->with('actions')->orderBy('name')->get();

        return [
            'settings' => $settings,
            'debts' => $debts,
            'plans' => $plans,
            // Nothing to project with no debts; every view guards on this
            'comparison' => $debts->isEmpty()
                ? null
                : $projector->compare($plans, $debts, $settings),
            // What the budget can fund, so a monthly figure can be checked
            // against it. Asked about the *whole* portfolio and never a subset:
            // the reconciler sums budget over distinct categories, so a
            // narrowed scope reports one shared "Credit Cards" line against one
            // card's minimum and invents a surplus. Resolved here rather than
            // taken as a parameter because all four call sites want the same
            // one and the trait already does its own lookups.
            'capacity' => $debts->isEmpty()
                ? null
                : app(PaymentCapacityService::class)->for($debts),
        ];
    }

    /**
     * A plan the signed-in user owns, or a 404. Mirrors the insurance
     * controllers' ownedScenario(): route-model binding does not scope by
     * user, so every plan-taking action has to ask.
     */
    protected function ownedPlan(?DebtPlan $plan): ?DebtPlan
    {
        if ($plan !== null && $plan->user_id !== CurrentUser::id()) {
            abort(404);
        }

        return $plan;
    }
}
