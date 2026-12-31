<?php

namespace App\Enums;

/**
 * Which income the budget report's savings rate is a share of. The money saved
 * is the same either way; only what it is measured against changes.
 *
 * Offered once a tracked year holds a line marked as paycheck tax
 * (App\Enums\PayrollPart), since without one the two rates are the same.
 * Stored as the `report.savings_rate_basis` view preference.
 */
enum SavingsRateBasis: string
{
    case AfterTax = 'after_tax';
    case BeforeTax = 'before_tax';

    public function label(): string
    {
        return match ($this) {
            self::AfterTax => 'After tax',
            self::BeforeTax => 'Before tax',
        };
    }
}
