<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The first month a reader is expected to have tracked: the month their
 * account was made. Nothing earlier is ever called missing, so a December
 * newcomer is not asked for November, nor shown eleven untracked months.
 *
 * Deliberately narrow (the tracking-start rule in
 * docs/tracking-worksheet-rules.md): no setting, and only the two places that
 * *name* a month as untracked read it, TrackLastMonthRule and the Tracking to
 * Budget widget's gap line. Months tracked from before it still count
 * everywhere, since the reader chose to fill them in (the first-run setup's
 * "last month" step is the usual one), and the reports' tracked-month counts
 * are unchanged.
 *
 * A clock reading earlier than the account's creation sets no start at all.
 * No reader meets that, but a restored backup or a test travelling back in
 * time does, and there the start would hide every month asked about.
 */
final class TrackingStart
{
    public static function for(User $user): ?CarbonImmutable
    {
        $created = $user->created_at;

        if ($created === null || $created->greaterThan(now())) {
            return null;
        }

        return UserClock::day($created, $user)->toImmutable()->startOfMonth();
    }

    /** Whether this month is one the reader could be expected to have tracked. */
    public static function expects(User $user, int $year, int $month): bool
    {
        $start = self::for($user);

        return $start === null || ($year * 12 + $month) >= ($start->year * 12 + $start->month);
    }
}
