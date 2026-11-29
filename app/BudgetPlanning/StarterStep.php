<?php

namespace App\BudgetPlanning;

/**
 * The screens of the first-run setup (StarterSetup), in the order a new
 * account needs them: the rows of the budget, where the money is kept, then
 * what each row is expected to carry.
 */
enum StarterStep: string
{
    case Categories = 'categories';
    case Accounts = 'accounts';
    case Budget = 'budget';

    /** How the Next button names the step ("Next: your accounts"). */
    public function label(): string
    {
        return match ($this) {
            self::Categories => 'your categories',
            self::Accounts => 'your accounts',
            self::Budget => 'a first budget',
        };
    }
}
