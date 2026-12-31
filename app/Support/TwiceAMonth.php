<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The two days of the month a run of dates keeps landing on, or null when it
 * keeps to none. Dates are moved off weekends and holidays, so each may land a
 * few days from its own.
 */
final class TwiceAMonth
{
    /** Days a date may land from the day it belongs to. */
    private const SLACK = 3;

    /** The share of the dates that must keep to the two days. */
    private const KEPT = 0.8;

    /**
     * @param  list<Carbon>  $dates
     * @return array{0: int, 1: int}|null the mid-month day, then the one near its turn (31 for the last)
     */
    public static function days(array $dates): ?array
    {
        $days = array_map(fn (Carbon $date) => $date->isLastOfMonth() ? 31 : $date->day, $dates);
        $middle = array_filter($days, fn (int $day) => $day >= 8 && $day <= 22);
        $turn = array_diff_key($days, $middle);
        if ($middle === [] || $turn === []) {
            return null;
        }

        $pair = [self::usual($middle), self::usual($turn)];
        $kept = array_filter($days, fn (int $day) => min(self::apart($day, $pair[0]), self::apart($day, $pair[1])) <= self::SLACK);

        return count($kept) >= self::KEPT * count($days) ? $pair : null;
    }

    /** @param  array<int, int>  $days */
    private static function usual(array $days): int
    {
        $counts = array_count_values($days);
        arsort($counts);

        return (int) array_key_first($counts);
    }

    /** Days between two days of the month, going round its end the short way. */
    private static function apart(int $a, int $b): int
    {
        $apart = abs($a - $b);

        return min($apart, 31 - $apart);
    }
}
