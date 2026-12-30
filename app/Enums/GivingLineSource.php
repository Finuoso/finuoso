<?php

namespace App\Enums;

/**
 * How one budget line's share of a giving plan is set (the lines rule in
 * docs/giving-rules.md). The main line taking whatever the others leave is not a
 * case: it is the default, and it is stored as no row at all.
 */
enum GivingLineSource: string
{
    /** A percentage of the plan. It moves with the plan, so its dollars are never stored. */
    case PlanShare = 'plan_share';
    /** A percentage of the income the plan names (the budget's, or a typed gross). */
    case IncomeShare = 'income_share';
    /** A typed amount. */
    case Fixed = 'fixed';
    /** No more than the line's own budget holds. */
    case Budget = 'budget';

    public function label(): string
    {
        return match ($this) {
            self::PlanShare => 'A share of the plan',
            self::IncomeShare => 'A share of income',
            self::Fixed => 'A fixed amount',
            self::Budget => 'What its budget holds',
        };
    }

    /** Whether the reader types a percentage. A fixed amount types dollars, and a budget types nothing. */
    public function isPercent(): bool
    {
        return $this === self::PlanShare || $this === self::IncomeShare;
    }
}
