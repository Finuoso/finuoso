<?php

namespace App\Enums;

/**
 * How often a dollar allocation is given. Only an amount carries a cadence: a
 * percentage is a share of the whole year's pool however it is paid out.
 */
enum GivingCadence: string
{
    case Once = 'once';
    case Monthly = 'monthly';
    case Annual = 'annual';

    /** How many times a year the stated amount is given. */
    public function timesPerYear(): int
    {
        return match ($this) {
            self::Monthly => 12,
            self::Once, self::Annual => 1,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Once => 'One-time',
            self::Monthly => 'Monthly',
            self::Annual => 'Yearly',
        };
    }
}
