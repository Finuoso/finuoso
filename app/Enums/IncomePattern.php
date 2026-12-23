<?php

namespace App\Enums;

/** Whether pay is about the same each month. See docs/situation-rules.md. */
enum IncomePattern: string
{
    case Steady = 'steady';
    case Variable = 'variable';

    public function label(): string
    {
        return match ($this) {
            self::Steady => 'About the same every month',
            self::Variable => 'It goes up and down',
        };
    }
}
