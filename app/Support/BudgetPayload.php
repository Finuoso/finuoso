<?php

namespace App\Support;

use App\Bills\BillBudget;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Services\BudgetSummaryService;
use Illuminate\Support\Number;

/**
 * The one JSON shape every budget-entry mutation hands back. The planner
 * repaints a row from this payload alone — inline amount save, item mutation,
 * note save and remove-itemization all go through the same client function, so
 * they all have to return the same keys.
 */
class BudgetPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function make(Budget $budget, BudgetSummaryService $summary): array
    {
        $budget->refresh()->load(['items.bill.lines', 'items.bill.dates', 'items.budget', 'category']);
        $totals = $summary->totalsForYear($budget->year);
        $category = $budget->category;

        return [
            'items' => $budget->items->map(fn (BudgetItem $item) => self::item($item))->values(),
            'itemized' => $budget->items->isNotEmpty(),
            'amount' => Number::currency((float) $budget->amount),
            'amount_raw' => number_format((float) $budget->amount, 2, '.', ''),
            'note' => $budget->note,
            'category_id' => $category->id,
            'group' => $category->group_name,
            // Nested by cash flow: two sections may hold a group of the same name.
            'group_total' => Number::currency(
                $totals['groups'][$category->cash_flow->value][$category->group_name] ?? 0
            ),
            'cash_flow' => $category->cash_flow->value,
            'cash_flow_total' => Number::currency($totals['cashFlows'][$category->cash_flow->value] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(BudgetItem $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'amount' => number_format((float) $item->amount, 2, '.', ''),
            'note' => $item->note,
            'bill' => $item->bill === null ? null : [
                'name' => $item->bill->name,
                // A year of it now, where that is not what the item says.
                'new_amount' => ($new = BillBudget::newFigure($item)) === null ? null : Money::plain($new),
            ],
        ];
    }
}
