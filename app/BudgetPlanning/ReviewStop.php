<?php

namespace App\BudgetPlanning;

/**
 * The three stops of the budget review walk-through, in the order a review
 * reads: how the month went, where the year is running over, and what that
 * means for next year. Each is one of the budget report's own reports
 * (App\Enums\BudgetReport), condensed; see BudgetWalkthrough.
 */
enum ReviewStop: string
{
    case Month = 'month';
    case Focus = 'focus';
    case Planner = 'planner';

    /** How the Next button names the stop ("Next: where to focus"). */
    public function label(): string
    {
        return match ($this) {
            self::Month => 'the month',
            self::Focus => 'where to focus',
            self::Planner => 'next year',
        };
    }
}
