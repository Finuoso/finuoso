<?php

namespace App\Support;

use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\TrackingEntry;

/**
 * How much of a *year* is tracked — App\Support\TrackingProgress asked of twelve
 * months instead of one.
 *
 * The same definition of *entered* carries over: a category counts when a row
 * exists for it, which is the tracking rule's "an explicit 0 is a stored amount"
 * seen from the other side. What is added is the honest half of a backfill —
 * `entered` against `total` is the figure that says a year holding six of
 * twenty-four categories will understate the stacked chart and the savings rate
 * without anything on screen admitting it.
 *
 * byYear() is one grouped query because the backfill hub draws every year at
 * once; forYear() reads through it rather than running a scoped query of its
 * own, since the group is one row per year — a handful — and a second query
 * would be a second definition of *entered* that could drift from the first.
 * `months` is distinct months rather than category-months deliberately —
 * against a twelve-month year, the latter runs into the hundreds and reads as a
 * bug (the same trap YearNavigationService::trackedCountsByYear() documents).
 */
final class TrackingCoverage
{
    /**
     * Every year holding tracking, newest first.
     *
     * @return array<int, array{entered: int, total: int, months: int, estimated: int}>
     */
    public static function byYear(): array
    {
        $total = Category::forUser()->count();

        $rows = TrackingEntry::forUser()
            ->groupBy('year')
            ->selectRaw('year, '
                .'COUNT(DISTINCT category_id) as entered, '
                .'COUNT(DISTINCT month) as months, '
                // A conditional SUM rather than a filtered COUNT, so it reads the
                // same on SQLite and the MySQL the suite also runs against in CI —
                // the convention YearNavigationService::totalsByYear() sets.
                .'SUM(CASE WHEN source = '.TrackingSource::Estimate->value.' THEN 1 ELSE 0 END) as estimated')
            ->orderByDesc('year')
            ->get();

        $coverage = [];

        foreach ($rows as $row) {
            $coverage[(int) $row->year] = [
                'entered' => (int) $row->entered,
                'total' => $total,
                'months' => (int) $row->months,
                'estimated' => (int) $row->estimated,
            ];
        }

        return $coverage;
    }

    /**
     * Every year holding tracking, and how many categories are entered for
     * *all twelve months* of it — the "fully entered" figure the hub's
     * sufficiency filter and the estimate wizard's per-row default both read.
     *
     * @return array<int, int> year => count of fully-entered categories
     */
    public static function fullyEnteredCounts(): array
    {
        return TrackingEntry::forUser()
            ->groupBy('year', 'category_id')
            ->selectRaw('year, category_id, COUNT(DISTINCT month) as months_count')
            ->get()
            ->groupBy('year')
            ->map(fn ($rows) => $rows->where('months_count', 12)->count())
            ->all();
    }

    /**
     * One year, straight from the database. A year holding nothing answers with
     * zeroes rather than being absent, since the caller asked about it by name.
     *
     * @return array{entered: int, total: int, months: int, estimated: int}
     */
    public static function forYear(int $year): array
    {
        return self::byYear()[$year] ?? self::none(Category::forUser()->count());
    }

    /**
     * The zero shape for a year byYear() has no row for, carrying the caller's
     * own category count.
     *
     * byYear() omits an untracked year entirely, so every consumer needs this
     * fallback — and it must carry the real denominator: a zero `total` reads as
     * "no categories at all", which is a different and much more alarming thing
     * to tell someone than "nothing recorded for this year".
     *
     * @return array{entered: int, total: int, months: int, estimated: int}
     */
    public static function none(int $total): array
    {
        return ['entered' => 0, 'total' => $total, 'months' => 0, 'estimated' => 0];
    }
}
