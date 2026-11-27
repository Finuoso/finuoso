<?php

namespace App\Enums;

/**
 * Which debt the discretionary money goes to first.
 *
 * The two have always been the calculator's `$strategy` string; naming them
 * here makes the enum class the whitelist a plan's validation reads, the way
 * SavingsGoalStatus and CashFlow already work, and puts the labels and the
 * one-line explanations in one place instead of in every view that offers a
 * choice between them.
 */
enum PayoffStrategy: string
{
    case Avalanche = 'avalanche';
    case Snowball = 'snowball';

    public function label(): string
    {
        return match ($this) {
            self::Avalanche => 'Avalanche',
            self::Snowball => 'Snowball',
        };
    }

    /** What the strategy does, for the picker's help text. */
    public function description(): string
    {
        return match ($this) {
            self::Avalanche => 'Pay the highest rate first. Costs the least interest.',
            self::Snowball => 'Pay the smallest balance first. Clears individual debts sooner.',
        };
    }
}
