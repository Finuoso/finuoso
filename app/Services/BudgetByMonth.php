<?php

namespace App\Services;

use App\Bills\BillMonths;
use App\Models\Budget;
use App\Support\BudgetMonths;

/**
 * The one place a year's budget is laid over its months, so that no two reports
 * can judge a month of one line against different figures (the budget-by-month
 * rule in docs/budget-planner-rules.md). Bills are the only dated amounts it
 * reads; a paycheck's would join them here.
 *
 * A reader that wants a monthly *rate*, what a line comes to in a typical month,
 * divides by twelve and does not ask here.
 */
class BudgetByMonth
{
    public function __construct(private BillMonths $bills) {}

    /**
     * @param  iterable<int, float|string>|null  $annual  category id => the year's figure, where the caller holds it
     */
    public function forYear(int $year, ?iterable $annual = null): BudgetMonths
    {
        return BudgetMonths::dated(
            $annual ?? Budget::forUser()->where('year', $year)->pluck('amount', 'category_id'),
            $this->bills->due($year),
        );
    }
}
