<?php

namespace App\Support;

/**
 * Shared year handling (ports the duplicated block atop legacy
 * budget.php/tracking.php): default to the current year, clamp to a
 * sane window ending two years out.
 */
class YearParam
{
    public const MIN = 1900;

    public const SESSION_KEY = 'budget.year';

    /**
     * The year a {year?} page should open on. The planner, the worksheet and the
     * report are three views of one year and the navbar links to all three with
     * bare, year-less URLs, so a missing param means "wherever the user was",
     * not "today": an explicit year is remembered for the rest of the session
     * and a bare URL reads that memory back.
     *
     * Two rules hold this together. Only an *explicit* param writes — if the
     * null path persisted its own fallback, the first bare visit of the year
     * would pin the session to that year and a user who never touches the
     * picker would stop following the calendar. And what is remembered is the
     * *clamped* value, not the raw param, because that is the year on screen.
     *
     * Write endpoints keep calling clamp() directly (they abort on an
     * out-of-range year rather than clamping), so saving a cell can never move
     * the year the pages open on.
     */
    public static function resolve(?int $year): int
    {
        if ($year !== null) {
            $year = static::clamp($year);
            session([static::SESSION_KEY => $year]);

            return $year;
        }

        $remembered = session(static::SESSION_KEY);

        return static::clamp(is_numeric($remembered) ? (int) $remembered : null);
    }

    public static function clamp(?int $year): int
    {
        $current = (int) UserClock::today()->year;

        if ($year === null || $year < self::MIN || $year > $current + 2) {
            return $current;
        }

        return $year;
    }

    public static function max(): int
    {
        return (int) UserClock::today()->year + 2;
    }
}
