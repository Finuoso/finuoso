<?php

namespace App\Enums;

/**
 * Which income a share-of-income pool is a share of. The budget's Income
 * section is what lands in the account for most people (take-home); a typed
 * gross figure is what giving norms such as a tithe are often stated against.
 * A budget that holds pay before deductions has a third: that income less the
 * lines marked as coming out of a paycheck (App\Support\TakeHomePay). The user
 * picks, and every reference point names the base it uses.
 */
enum GivingIncomeBase: string
{
    case Budget = 'budget';
    case TakeHome = 'take_home';
    case Gross = 'gross';

    public function label(): string
    {
        return match ($this) {
            self::Budget => 'Budgeted income',
            self::TakeHome => 'Take-home pay',
            self::Gross => 'Gross income (before tax)',
        };
    }

    /** The base inside a sentence: "8% of your budgeted income". */
    public function phrase(): string
    {
        return match ($this) {
            self::Budget => 'budgeted income',
            self::TakeHome => 'take-home pay',
            self::Gross => 'gross income',
        };
    }
}
