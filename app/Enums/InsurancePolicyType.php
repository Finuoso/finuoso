<?php

namespace App\Enums;

enum InsurancePolicyType: string
{
    /** Level coverage over a fixed start–end term. */
    case Term = 'term';

    /**
     * Permanent coverage with no end year. The carrier locks in a new
     * coverage amount annually, so the stored amount carries the year it
     * was read (coverage_as_of_year) and an expected annual increase rate
     * used to project years beyond it.
     */
    case WholeLife = 'whole_life';

    public function label(): string
    {
        return match ($this) {
            self::Term => 'Term',
            self::WholeLife => 'Whole life',
        };
    }
}
