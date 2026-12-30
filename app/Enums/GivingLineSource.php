<?php

namespace App\Enums;

/**
 * How one budget line's share of a giving plan is set (the lines rule in
 * docs/giving-rules.md).
 */
enum GivingLineSource: string
{
    /** Whatever the other lines leave. One line at most, and what a plan's first line starts as. */
    case Rest = 'rest';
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
            self::Rest => 'The rest of the plan',
            self::PlanShare => 'A share of the plan',
            self::IncomeShare => 'A share of income',
            self::Fixed => 'A fixed amount',
            self::Budget => 'What its budget holds',
        };
    }

    /** Whether the reader types a percentage. */
    public function isPercent(): bool
    {
        return $this === self::PlanShare || $this === self::IncomeShare;
    }

    /** Whether the reader types a figure at all, a percentage or dollars. */
    public function takesFigure(): bool
    {
        return $this->isPercent() || $this === self::Fixed;
    }
}
