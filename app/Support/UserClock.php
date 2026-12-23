<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The reader's calendar (the reader's-day rule in docs/architecture.md).
 *
 * `app.timezone` is UTC and every stored timestamp is read in it, so the
 * server's day turns over in the afternoon or evening for a reader in the
 * Americas and mid-morning for one in Australia. Anything that means "the day
 * this person is having" asks here instead of today().
 *
 * today() answers that calendar day **as a midnight in the app's own zone**, not
 * as the reader's midnight. A `date` column casts to an app-zone midnight, so a
 * real New York midnight (05:00 UTC) would make a promo ending today read as
 * already over. This shape compares with every date column and carries the right
 * year, month and day, which is all a caller wants from it.
 *
 * Never for an instant. A timestamp compared with another (an expiry, a
 * cool-down, `updated_at` against a cutoff) stays on now(): the same moment
 * everywhere, whatever the clock on the wall says.
 *
 * Tolerates no user, answering in the app's zone: console commands, guest pages
 * and views reach it too.
 */
final class UserClock
{
    /** The zone this user keeps, or the app's own while they have none. */
    public static function zone(?User $user = null): string
    {
        $user ??= auth()->user();
        $zone = $user?->settings->timezone;

        if ($zone === null) {
            return (string) config('app.timezone');
        }

        // Validated on the way in, but the list is the server's own and a zone
        // can leave it between images. A page is not worth losing to that.
        try {
            new DateTimeZone($zone);
        } catch (Throwable) {
            return (string) config('app.timezone');
        }

        return $zone;
    }

    /** The reader's calendar day, as a date column would hold it. */
    public static function today(?User $user = null): Carbon
    {
        return self::day(Carbon::now(), $user);
    }

    /** The calendar day an instant fell on for this reader, as a date column would hold it. */
    public static function day(CarbonInterface $instant, ?User $user = null): Carbon
    {
        return Carbon::parse($instant->copy()->setTimezone(self::zone($user))->toDateString());
    }

    /**
     * An instant on the reader's own clock, for printing. Never for a `date`
     * column, which has no time to convert and would move back a day.
     */
    public static function local(CarbonInterface $instant, ?User $user = null): Carbon
    {
        return Carbon::instance($instant)->setTimezone(self::zone($user));
    }

    /**
     * Every zone the picker offers, by region, in the order a reader looks for
     * them. $current is kept even when it is an older spelling: browsers still
     * report some ("Asia/Calcutta"), and a picker that cannot show the stored
     * value would silently change it on the next save.
     *
     * @return array<string, array<string, string>>
     */
    public static function choices(?string $current = null): array
    {
        $zones = DateTimeZone::listIdentifiers();
        if ($current !== null && ! in_array($current, $zones, true)) {
            $zones[] = $current;
        }

        $grouped = [];
        foreach ($zones as $zone) {
            [$region, $place] = array_pad(explode('/', $zone, 2), 2, null);
            $grouped[$place === null ? 'Other' : $region][$zone] = str_replace(['_', '/'], [' ', ' / '], $place ?? $zone);
        }

        return $grouped;
    }
}
