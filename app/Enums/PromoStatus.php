<?php

namespace App\Enums;

/** Whether a promotional balance is gone by the day its rate ends, and how. See App\Services\PromoOutlook. */
enum PromoStatus: string
{
    case Clears = 'clears';
    case Misses = 'misses';
    case GoalCovers = 'goal-covers';
    case GoalShort = 'goal-short';

    public function onTrack(): bool
    {
        return $this === self::Clears || $this === self::GoalCovers;
    }

    public function badge(): string
    {
        return match ($this) {
            self::Clears => 'On track',
            self::GoalCovers => 'Savings on track',
            self::Misses => 'Misses the date',
            self::GoalShort => 'Savings fall short',
        };
    }
}
