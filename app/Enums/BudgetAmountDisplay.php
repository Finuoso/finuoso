<?php

namespace App\Enums;

/**
 * How a page shows (and, on the planner, accepts) a dollar amount: full-year
 * or monthly average. The stored figure (`budgets.amount`) is always a full
 * year's total — every consumer of the stored value (BudgetSummaryService,
 * BudgetVarianceService, dashboard widgets) depends on that and is untouched
 * by this preference. Two independent view-preference keys use it:
 * `budget.amount_display` (the planner's input/display unit) and
 * `report.amount_display` (the budget report's display unit, applied
 * server-side by BudgetReportService before anything renders).
 */
enum BudgetAmountDisplay: string
{
    case Annual = 'annual';

    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Per year',
            self::Monthly => 'Per month',
        };
    }

    /**
     * Converts a stored (always-annual) amount into this unit for display.
     */
    public function fromStored(float $amount): float
    {
        return $this === self::Monthly ? $amount / 12 : $amount;
    }
}
