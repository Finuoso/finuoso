<?php

namespace App\Services;

use App\Enums\AuthEventKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Counts authentication events per day, and stores nothing else about them.
 * See the counts-never-rows rule in docs/status-reporting.md.
 *
 * The write side is one driver-portable upsert, and the unique index on
 * (on_date, kind) is what makes it safe under concurrent logins: two requests
 * incrementing the same row conflict and merge, rather than racing two rows
 * into existence. `total + 1` is left unqualified deliberately — SQLite and
 * MySQL both read a bare column reference in the update clause as the existing
 * row's value, and qualifying it is what differs between them.
 *
 * "Today" is **UTC**, because config/app.php is hardcoded UTC and this app has
 * no timezone concept yet (ROADMAP tracks a users.timezone column). Every
 * surface reading these counts says so rather than inventing a second answer.
 */
class AuthEventCounter
{
    public function record(AuthEventKind $kind, ?CarbonImmutable $at = null): void
    {
        $now = $at ?? CarbonImmutable::now();
        $date = $now->toDateString();

        DB::table('auth_event_counts')->upsert(
            [[
                'on_date' => $date,
                'kind' => $kind->value,
                'total' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['on_date', 'kind'],
            ['total' => DB::raw('total + 1'), 'updated_at' => $now],
        );
    }

    /** How many of one kind happened on one day. */
    public function forDate(AuthEventKind $kind, ?CarbonImmutable $date = null): int
    {
        $date ??= CarbonImmutable::now();

        return (int) DB::table('auth_event_counts')
            ->where('on_date', $date->toDateString())
            ->where('kind', $kind->value)
            ->value('total');
    }

    /**
     * How many of one kind happened over the last $days days, today included.
     * A 7-day figure is `since(AuthEventKind::Login, 7)`.
     */
    public function since(AuthEventKind $kind, int $days): int
    {
        return (int) DB::table('auth_event_counts')
            ->where('kind', $kind->value)
            ->where('on_date', '>=', CarbonImmutable::now()->subDays($days - 1)->toDateString())
            ->sum('total');
    }

    /**
     * A date-keyed series for the sparkline, oldest first.
     *
     * **Gaps are filled with zero rather than skipped**, and that is the whole
     * reason this is not a plain query. A day on which nobody signed in writes
     * no row, so the raw rows would draw a flat line across a quiet week
     * instead of a line at the floor — which reads as "no data" when it in fact
     * means "no logins", the opposite conclusion.
     *
     * @return array<string, int> 'Y-m-d' => total
     */
    public function series(AuthEventKind $kind, int $days): array
    {
        $start = CarbonImmutable::now()->subDays($days - 1)->startOfDay();

        $rows = DB::table('auth_event_counts')
            ->where('kind', $kind->value)
            ->where('on_date', '>=', $start->toDateString())
            ->pluck('total', 'on_date');

        $series = [];

        for ($i = 0; $i < $days; $i++) {
            $date = $start->addDays($i)->toDateString();
            // The key may come back as a date-time string on some drivers, so
            // normalize by prefix rather than trusting an exact match.
            $series[$date] = (int) ($rows[$date] ?? $rows[$date.' 00:00:00'] ?? 0);
        }

        return $series;
    }
}
