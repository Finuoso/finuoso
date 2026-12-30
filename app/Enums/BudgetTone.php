<?php

namespace App\Enums;

/**
 * How spending reads against its budget: the color of the budget progress bar.
 *
 * The values are on the wire (`expense_tone_tracked` in `/api/v1/glance`), so
 * the phone colors its bar by this rule rather than by one of its own.
 * ApiContractTest pins them.
 */
enum BudgetTone: string
{
    case Good = 'good';
    case Warning = 'warning';
    case Danger = 'danger';

    /** Past this share of the budget, a little over becomes over. */
    private const WARN_UP_TO = 110;

    /** Decided on the whole percentage that is printed, so the color and the label cannot disagree. */
    public static function forPercent(int $percent): self
    {
        return match (true) {
            $percent <= 100 => self::Good,
            $percent <= self::WARN_UP_TO => self::Warning,
            default => self::Danger,
        };
    }

    public function barClass(): string
    {
        return match ($this) {
            self::Good => 'bg-success',
            self::Warning => 'bg-warning',
            self::Danger => 'bg-danger',
        };
    }
}
