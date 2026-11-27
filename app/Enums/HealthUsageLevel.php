<?php

namespace App\Enums;

/**
 * The three guesses at next year's care. Fixed at three on purpose: next year
 * is unknowable, and a low, a likely and a bad year is enough to show whether
 * the answer changes with it. The worst case is not a fourth level — it reads
 * no counts at all — and lives on the result instead.
 */
enum HealthUsageLevel: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Low',
            self::Medium => 'Medium',
            self::High => 'High',
        };
    }

    /** The column on health_care_needs holding this level's count. */
    public function countColumn(): string
    {
        return $this->value.'_count';
    }
}
