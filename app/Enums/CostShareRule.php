<?php

namespace App\Enums;

/**
 * How a plan splits the cost of one service with its member. These are the
 * phrasings a Summary of Benefits and Coverage uses ("$20 copay", "20%
 * coinsurance", "Deductible then 20%"), so each row of that document maps
 * onto exactly one case.
 */
enum CostShareRule: string
{
    case NoCharge = 'no_charge';
    case Copay = 'copay';
    case Coinsurance = 'coinsurance';
    case DeductibleThenCopay = 'deductible_then_copay';
    case DeductibleThenCoinsurance = 'deductible_then_coinsurance';
    case NotCovered = 'not_covered';

    public function label(): string
    {
        return match ($this) {
            self::NoCharge => 'No charge',
            self::Copay => 'Copay',
            self::Coinsurance => 'Coinsurance',
            self::DeductibleThenCopay => 'Deductible, then copay',
            self::DeductibleThenCoinsurance => 'Deductible, then coinsurance',
            self::NotCovered => 'Not covered',
        };
    }

    public function usesCopay(): bool
    {
        return $this === self::Copay || $this === self::DeductibleThenCopay;
    }

    public function usesCoinsurance(): bool
    {
        return $this === self::Coinsurance || $this === self::DeductibleThenCoinsurance;
    }

    public function hitsDeductible(): bool
    {
        return $this === self::DeductibleThenCopay || $this === self::DeductibleThenCoinsurance;
    }
}
