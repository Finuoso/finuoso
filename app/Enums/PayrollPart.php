<?php

namespace App\Enums;

/**
 * What a budget line is when it comes out of a paycheck before the reader is
 * paid. Most people budget the pay that lands in their account and mark
 * nothing; this is for a budget that holds pay before deductions.
 *
 * The two are kept apart because they stop differently. Tax stops when the pay
 * does, so planning for a month without a paycheck leaves it out. A deduction
 * may well carry on: health insurance has to be bought some other way.
 *
 * See the paycheck rule in docs/budget-planner-rules.md.
 */
enum PayrollPart: string
{
    case Tax = 'tax';
    case Deduction = 'deduction';

    public function label(): string
    {
        return match ($this) {
            self::Tax => 'Tax',
            self::Deduction => 'Another deduction',
        };
    }

    /**
     * The parts a line in this section can be. Pay itself is neither. A
     * transfer is money the reader still has, which tax is not, and the savings
     * rate would count it as saved.
     *
     * @return list<self>
     */
    public static function for(CashFlow $flow): array
    {
        return match ($flow) {
            CashFlow::Income => [],
            CashFlow::Expense => [self::Tax, self::Deduction],
            CashFlow::Transfer => [self::Deduction],
        };
    }
}
