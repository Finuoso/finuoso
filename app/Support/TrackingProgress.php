<?php

namespace App\Support;

use App\Models\Category;
use App\Models\TrackingEntry;
use Illuminate\Support\Collection;

/**
 * "18 of 24 entered" for one month — what makes a month feel finishable on the
 * worksheet, and what TrackLastMonthRule reads to decide whether a month is
 * worth nudging about.
 *
 * Two entry points because the two callers arrive with very different things in
 * hand, and only one definition of *entered* between them: a category counts
 * when a tracking row exists for it that month, which is the tracking rule's
 * "an explicit 0 is a stored amount" seen from the other side — a category
 * deliberately marked as nothing spent is entered, a blank one is not.
 *
 * The worksheet already loads the whole year to render the grid, so it counts
 * from what it has and pays nothing. The guidance rule holds nothing and asks
 * the database directly rather than loading a grid it will not draw.
 */
final class TrackingProgress
{
    /**
     * From collections the caller already has — the worksheet's path, no queries.
     *
     * @param  Collection<int, Category>  $categories
     * @param  Collection<string, TrackingEntry>  $entries  keyed "{categoryId}_{month}"
     * @return array{entered: int, total: int}
     */
    public static function fromLoaded(Collection $categories, Collection $entries, int $month): array
    {
        $entered = $categories->filter(
            fn (Category $category) => $entries->has($category->id.'_'.$month)
        )->count();

        return ['entered' => $entered, 'total' => $categories->count()];
    }

    /**
     * Straight from the database — the guidance rule's path, two counts.
     *
     * @return array{entered: int, total: int}
     */
    public static function forMonth(int $year, int $month): array
    {
        return [
            // Distinct is belt-and-braces against the (category, year, month)
            // unique key, and free: this is a COUNT either way.
            'entered' => TrackingEntry::forUser()
                ->where('year', $year)
                ->where('month', $month)
                ->distinct()
                ->count('category_id'),
            'total' => Category::forUser()->count(),
        ];
    }
}
