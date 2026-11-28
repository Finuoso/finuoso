<?php

namespace App\Http\Controllers;

use App\Enums\GivingPoolSource;
use App\Giving\GivingPoolAdvisor;
use App\Models\Budget;
use App\Models\GivingPlan;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;

/**
 * "Set as my budget": the one place the giving tool writes outside itself, and
 * only on an explicit, confirmed press (the budget-write rule in
 * docs/giving-rules.md). Everywhere else the plan and the budget line are
 * *reconciled* — shown side by side — and neither recomputes from the other.
 *
 * An itemized line is refused for the reason BudgetEntryController refuses it:
 * its amount is the sum of its items, and overwriting it would leave the two
 * disagreeing. The Overview sends the reader to the itemize popup instead.
 */
class GivingBudgetController extends Controller
{
    public function update(GivingPoolAdvisor $advisor, int $year): RedirectResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
        $plan = GivingPlan::forUser()->where('year', $year)->with('category')->firstOrFail();
        $category = $plan->category;

        abort_if($category === null || $plan->pool_source === GivingPoolSource::Budget, 404);

        if ($advisor->isItemized($category, $year)) {
            return redirect()->back()->withErrors([
                'budget' => "{$category->name} is itemized in your {$year} budget, so its amount is the sum of its items. Change the items instead.",
            ]);
        }

        $budget = Budget::query()->where('category_id', $category->id)->where('year', $year)->first();

        Budget::query()->updateOrCreate(
            ['category_id' => $category->id, 'year' => $year],
            ['amount' => $plan->pool_amount, 'note' => $budget?->note],
        );

        return redirect()->back()->with('status', "{$category->name} in your {$year} budget is now your giving plan.");
    }
}
