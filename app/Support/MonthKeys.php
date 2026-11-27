<?php

namespace App\Support;

/**
 * The "{categoryId}_{month}" key the worksheet grain is expressed in.
 *
 * TransactionSummaryService::totalsForYear(), TrackingController::index()'s
 * $entries and BackfillController::withoutOccupiedCells() all speak it, which is
 * what lets the last of those filter one against the other with a single
 * array_diff_key. This is the one operation that has to *read* the key rather
 * than only match it, and it now has two callers in two namespaces — the ledger
 * adoption scoped to a set of months, and TrackingClearImpact's count of what
 * would come back as ghosts. One definition rather than two explode()s.
 */
class MonthKeys
{
    /**
     * The entries of a keyed array whose month is one of $months.
     *
     * A null $months means "every month" and returns the array untouched, which
     * is what keeps the unscoped whole-year callers byte-for-byte unchanged.
     *
     * @template T
     *
     * @param  array<string, T>  $keyed
     * @param  array<int, int>|null  $months
     * @return array<string, T>
     */
    public static function only(array $keyed, ?array $months): array
    {
        if ($months === null) {
            return $keyed;
        }

        $wanted = array_flip(array_map('intval', $months));

        return array_filter(
            $keyed,
            fn (string $key) => isset($wanted[(int) explode('_', $key)[1]]),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
