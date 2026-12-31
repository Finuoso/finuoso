<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;

/**
 * A span of whole days over a `date` column, both ends included (the day-range
 * rule in docs/architecture.md).
 *
 * SQLite keeps such a column as text with a time on the end, and compares it as
 * text: '2026-12-31 00:00:00' is past '2026-12-31', so `<=` or a whereBetween()
 * against a plain day leaves that day out, and `=` never matches. MySQL holds a
 * real date and has neither trouble. Asking for everything before the *next* day
 * reads the same on both, and leaves the column bare for an index.
 */
final class DayRange
{
    /** What MySQL's DATE stops at. A filter's "no end" date must not run past it. */
    private const LAST = '9999-12-31';

    /**
     * For `$query->where(DayRange::between('date', $from, $to))`. Either end may
     * be null for none.
     */
    public static function between(string $column, DateTimeInterface|string|null $from, DateTimeInterface|string|null $to): Closure
    {
        return function ($query) use ($column, $from, $to): void {
            if ($from !== null) {
                $query->where($column, '>=', CarbonImmutable::parse($from)->toDateString());
            }

            if ($to !== null) {
                $query->where($column, '<', CarbonImmutable::parse($to)->addDay()->min(self::LAST)->toDateString());
            }
        };
    }

    public static function on(string $column, DateTimeInterface|string $day): Closure
    {
        return self::between($column, $day, $day);
    }
}
