<?php

namespace App\Enums;

/**
 * How often a paycheck arrives — the multiplier that turns a per-paycheck
 * premium deduction into an annual cost. The spreadsheet this feature replaced
 * hard-coded 24.
 */
enum PayFrequency: int
{
    case Weekly = 52;
    case Biweekly = 26;
    case SemiMonthly = 24;
    case Monthly = 12;

    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'Weekly (52)',
            self::Biweekly => 'Every two weeks (26)',
            self::SemiMonthly => 'Twice a month (24)',
            self::Monthly => 'Monthly (12)',
        };
    }

    /** The phrase a sentence uses: "paid twice a month". */
    public function adverb(): string
    {
        return match ($this) {
            self::Weekly => 'weekly',
            self::Biweekly => 'every two weeks',
            self::SemiMonthly => 'twice a month',
            self::Monthly => 'monthly',
        };
    }
}
