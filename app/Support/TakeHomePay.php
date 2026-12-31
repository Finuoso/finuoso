<?php

namespace App\Support;

use App\Enums\CashFlow;
use App\Models\Category;

/**
 * A year's budgeted Cash In less the lines marked as coming out of a paycheck:
 * what is left to decide about (the paycheck rule in
 * docs/budget-planner-rules.md).
 *
 * Null when no marked line is budgeted that year. The budget then holds pay as
 * it lands, and restating Cash In under a second name would suggest a
 * difference there is not.
 *
 * The planner recomputes it after every autosave, in recomputeBudgetRemaining()
 * in budget/index.blade.php, and the two move together.
 */
final class TakeHomePay
{
    public static function budgeted(int $year): ?float
    {
        $rows = Category::forUser()
            ->join('budgets', 'budgets.category_id', '=', 'categories.id')
            ->where('budgets.year', $year)
            ->where(fn ($query) => $query
                ->where('categories.cash_flow', CashFlow::Income)
                ->orWhereNotNull('categories.payroll_part'))
            ->toBase()
            ->get(['categories.cash_flow', 'budgets.amount']);

        [$income, $taken] = $rows->partition(fn (object $row) => (int) $row->cash_flow === CashFlow::Income->value);
        $taken = round((float) $taken->sum(fn (object $row) => (float) $row->amount), 2);

        return $taken === 0.0
            ? null
            : round((float) $income->sum(fn (object $row) => (float) $row->amount) - $taken, 2);
    }
}
