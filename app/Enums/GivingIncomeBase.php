<?php

namespace App\Enums;

/**
 * Which income a share-of-income pool is a share of. The budget's Income
 * section is what lands in the account for most people (take-home); a typed
 * gross figure is what giving norms such as a tithe are often stated against.
 * The user picks, and every reference point names the base it uses.
 */
enum GivingIncomeBase: string
{
    case Budget = 'budget';
    case Gross = 'gross';

    public function label(): string
    {
        return match ($this) {
            self::Budget => 'Budgeted income',
            self::Gross => 'Gross income (before tax)',
        };
    }
}
