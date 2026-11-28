<?php

namespace App\Enums;

/**
 * How a cause's share of the year is stated. A percentage is always a share of
 * the **pool**, never of income — the pool is the decision the user already
 * made, and a percentage of it is what "split my giving" means.
 */
enum GivingAllocationMode: string
{
    case Amount = 'amount';
    case Percent = 'percent';

    public function label(): string
    {
        return match ($this) {
            self::Amount => '$',
            self::Percent => '%',
        };
    }
}
