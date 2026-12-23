<?php

namespace App\Support;

/**
 * The month the tracking worksheet's single-month mode opens on.
 *
 * YearParam's rules, applied to a smaller number and one page. An explicit
 * `?month=` is remembered for the rest of the session and a bare visit reads that
 * memory back, so the navbar's year-less /tracking link lands where the user was
 * rather than snapping to today every time.
 *
 * Both halves of the remembered-year rule hold here too. Only an *explicit* param
 * writes — had the null path persisted its own fallback, the first bare visit of
 * a month would pin the session there and a user who never touched the picker
 * would stop following the calendar. And the write endpoint (upsertCell) keeps
 * calling clamp(), aborting rather than clamping, so saving a cell can never move
 * the month the page opens on.
 *
 * Unlike the year, this is *not* shared across pages: only the worksheet has
 * months, so there is nothing to keep in step — see the view-preference rule for
 * the same distinction applied to display state.
 */
class MonthParam
{
    public const MIN = 1;

    public const MAX = 12;

    public const SESSION_KEY = 'tracking.month';

    public static function resolve(?int $month): int
    {
        if ($month !== null) {
            $month = static::clamp($month);
            session([static::SESSION_KEY => $month]);

            return $month;
        }

        $remembered = session(static::SESSION_KEY);

        return static::clamp(is_numeric($remembered) ? (int) $remembered : null);
    }

    public static function clamp(?int $month): int
    {
        if ($month === null || $month < self::MIN || $month > self::MAX) {
            return (int) UserClock::today()->month;
        }

        return $month;
    }

    /** @return list<int> */
    public static function all(): array
    {
        return range(self::MIN, self::MAX);
    }

    public static function label(int $month): string
    {
        return date('F', mktime(0, 0, 0, static::clamp($month), 1));
    }

    public static function abbreviation(int $month): string
    {
        return date('M', mktime(0, 0, 0, static::clamp($month), 1));
    }

    /**
     * A selection of months, in calendar order, as a sentence: "March",
     * "March and April", "March, April and May".
     *
     * Sorted rather than taken as given — a selection is built by clicking
     * column headings in whatever order the reader chose, and a flash reading
     * "cleared April, February and March" would read as a different set than
     * the one they picked.
     *
     * @param  array<int, int>  $months
     */
    public static function list(array $months): string
    {
        $names = collect($months)->map(fn ($m) => (int) $m)->unique()->sort()
            ->map(fn (int $m) => static::label($m))->values()->all();

        if (count($names) <= 1) {
            return $names[0] ?? '';
        }

        $last = array_pop($names);

        return implode(', ', $names).' and '.$last;
    }
}
