<?php

namespace App\Support;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\TrackingEntry;

/**
 * The lines whose figures for a year rest partly on estimates: worksheet rows
 * stored as `TrackingSource::Estimate` by the backfill wizard, Fill from budget
 * or Copy a month.
 *
 * Every report adds an estimate up as if it were spending, which is what lets a
 * year be compared before it is fully known. What none of them may do is let
 * the reader take that figure for a measured one, so the reports that print a
 * year's figures name these lines beside them. It reads; it never leaves an
 * estimate out (Plan Accuracy does that for its own reason) and never ranks.
 *
 * Only months up to `$throughMonth` count, the window the calling report reads,
 * so an estimate typed ahead is not named on a report it does not feed.
 */
class EstimatedLines
{
    /**
     * Line names in the reports' row order.
     *
     * @return list<string>
     */
    public static function names(int $year, int $throughMonth, ?CashFlow $flow = null): array
    {
        if ($throughMonth < 1) {
            return [];
        }

        $ids = TrackingEntry::forUser()
            ->where('year', $year)
            ->where('month', '<=', $throughMonth)
            ->where('source', TrackingSource::Estimate)
            ->distinct()
            ->pluck('category_id');

        if ($ids->isEmpty()) {
            return [];
        }

        return Category::forUser()
            ->whereIn('id', $ids)
            ->when($flow !== null, fn ($query) => $query->where('cash_flow', $flow))
            ->orderBy('cash_flow')->orderBy('group_name')->orderBy('sort_order')->orderBy('name')
            ->pluck('name')->values()->all();
    }
}
