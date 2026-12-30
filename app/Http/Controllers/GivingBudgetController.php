<?php

namespace App\Http\Controllers;

use App\Enums\GivingLineSource;
use App\Enums\GivingPoolSource;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingYear;
use App\Models\Budget;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Set as my budget": the one place the giving tool writes outside itself, and
 * only on an explicit, confirmed press (the budget-write rule in
 * docs/giving-rules.md). Everywhere else the plan and its budget lines are
 * *reconciled* — shown side by side — and neither recomputes from the other.
 *
 * It writes one line at a time: `category_id`, or the main line without one. A
 * line that is read off its own budget has nothing to write back.
 *
 * An itemized line is refused for the reason BudgetEntryController refuses it:
 * its amount is the sum of its items, and overwriting it would leave the two
 * disagreeing. The Overview sends the reader to the itemize popup instead.
 */
class GivingBudgetController extends Controller
{
    public function update(Request $request, GivingPoolAdvisor $advisor, int $year): RedirectResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
        $giving = GivingYear::load($year);
        $line = $request->filled('category_id')
            ? $giving->lines->find((int) $request->input('category_id'))
            : $giving->lines->main();

        abort_if($line === null || $giving->plan->pool_source === GivingPoolSource::Budget
            || $line->setting?->source === GivingLineSource::Budget, 404);

        $category = $line->category;
        $budget = $advisor->budgetRows([$category->id], $year)->first();

        if ($budget?->items_exists) {
            return redirect()->back()->withErrors([
                'budget' => "{$category->name} is itemized in your {$year} budget, so its amount is the sum of its items. Change the items instead.",
            ]);
        }

        Budget::query()->updateOrCreate(
            ['category_id' => $category->id, 'year' => $year],
            ['amount' => $line->planned, 'note' => $budget?->note],
        );

        return redirect()->back()->with('status', "{$category->name} in your {$year} budget now matches your giving plan.");
    }
}
