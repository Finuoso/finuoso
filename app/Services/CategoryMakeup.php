<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Support\RecurringCharge;
use Illuminate\Support\Carbon;

/**
 * What a budget line is made of: the items its budget already lists, and the
 * repeating charges its ledger shows.
 *
 * A reading, never a verdict. It puts the merchants and the date each was last
 * charged beside the line, and the reader — who knows whether a quiet gym is
 * cancelled or merely annual — does the telling. Shared by the Next-Year
 * Planner (on its questioned rows) and the Category Detail report, so the two
 * can never describe the same line differently.
 *
 * With Accounts off the observer answers nothing, the same as a user with no
 * ledger at all, so `recurring` is simply empty.
 */
class CategoryMakeup
{
    public function __construct(private RecurringChargeObserver $recurring) {}

    /**
     * Keyed by every id asked about, present even when both lists are empty.
     *
     * @param  list<int>  $categoryIds
     * @return array<int, array{items: list<array{name:string, amount:float}>, recurring: list<RecurringCharge>}>
     */
    public function forCategories(array $categoryIds, int $year, ?Carbon $today = null): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $charges = $this->recurring->forCategories($categoryIds, RecurringChargeObserver::asOfFor($year, $today));
        $budgets = Budget::forUser()->where('year', $year)->whereIn('category_id', $categoryIds)
            ->with('items')->get()->keyBy('category_id');

        $makeup = [];
        foreach ($categoryIds as $id) {
            $makeup[$id] = [
                'items' => $budgets->get($id)?->items
                    ->map(fn (BudgetItem $item) => ['name' => $item->name, 'amount' => (float) $item->amount])
                    ->values()->all() ?? [],
                'recurring' => $charges[$id] ?? [],
            ];
        }

        return $makeup;
    }
}
