<?php

namespace App\BudgetPlanning;

/**
 * The screens of the first-run setup (StarterSetup), in the order a new
 * account needs them: the rows of the budget, where the money is kept, what
 * each row is expected to carry, and last the optional planning tools — the
 * money questions first, the extras after.
 */
enum StarterStep: string
{
    case Categories = 'categories';
    case Accounts = 'accounts';
    case Budget = 'budget';
    case Tools = 'tools';

    /** How the Next button names the step ("Next: your accounts"). */
    public function label(): string
    {
        return match ($this) {
            self::Categories => 'your categories',
            self::Accounts => 'your accounts',
            self::Budget => 'a first budget',
            self::Tools => 'your planning tools',
        };
    }
}
