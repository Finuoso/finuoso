<?php

namespace App\Support;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Services\BudgetByMonth;
use App\Services\BudgetVarianceService;

/**
 * The JSON shape a tracking-cell save hands back. It carries the whole row's
 * variance, not just the edited cell's: an amount change moves the running
 * year-to-date figure every later month's hint quotes, so repainting one cell
 * would leave the rest of the row quietly stale.
 *
 * Keeping the variance math server-side is the point — the ledger ghost hint is
 * already implemented twice (Blade + inline JS) and the two have to be kept in
 * step by hand. This one has a single implementation.
 */
class TrackingPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function make(Category $category, int $year, ?string $amount, ?string $note, BudgetVarianceService $variance): array
    {
        $entries = TrackingEntry::query()
            ->where(['category_id' => $category->id, 'year' => $year])
            ->get()
            ->keyBy(fn (TrackingEntry $e) => $e->category_id.'_'.$e->month);

        $budgets = Budget::query()
            ->where(['category_id' => $category->id, 'year' => $year])
            ->pluck('amount', 'category_id');

        $states = $variance->cellStates(
            collect([$category]), $entries, app(BudgetByMonth::class)->forYear($year, $budgets),
        );

        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[$month] = $states[$category->id.'_'.$month] ?? null;
        }

        return ['amount' => $amount, 'note' => $note, 'variance' => $months];
    }
}
