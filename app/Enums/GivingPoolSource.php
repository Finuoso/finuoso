<?php

namespace App\Enums;

/**
 * How a year's giving pool was set. The pool figure is authoritative; this and
 * the plan's `pool_derivation` are the recipe beside it, which is what lets the
 * Overview say when the recipe would now give a different figure.
 */
enum GivingPoolSource: string
{
    /** A percentage of an income figure (the budget's, or a typed gross). */
    case IncomeShare = 'income_share';
    /** A typed amount. */
    case Fixed = 'fixed';
    /** Whatever the linked budget line says. */
    case Budget = 'budget';

    public function label(): string
    {
        return match ($this) {
            self::IncomeShare => 'A share of income',
            self::Fixed => 'A fixed amount',
            self::Budget => 'What my budget says',
        };
    }
}
