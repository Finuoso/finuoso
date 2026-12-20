<?php

namespace App\Support;

use App\Models\Budget;
use App\Models\TrackingEntry;
use App\Services\BackfillEstimator;

/**
 * The worksheet's fill actions' one rule and one preview: a source of figures
 * keyed "{categoryId}_{month}" is written into **empty cells only**, and the
 * confirm counts what that would do before it does it.
 *
 * Copy a month (TrackingController::copyMonth()) shares the preview's shape
 * but not the rule: it may overwrite, so it partitions rather than filters.
 *
 * Two sources share it. Fill from ledger (BackfillController::adoptLedger(),
 * the backfill hub's adoption, scoped to months by the worksheet) offers the
 * ledger's totals; Fill from budget (TrackingController::fillFromBudget())
 * offers each month's share of the year's budget. Both apply
 * MonthKeys::only() before emptyOnly(), on the same line in the impact and the
 * write, so a preview and its write stay one computation, which is the property
 * most easily lost by teaching a second caller a copy of the filter.
 */
class WorksheetFill
{
    /**
     * The cells with no worksheet entry behind them. Both arrays speak the
     * worksheet's own key, so the filter is one array_diff_key. Only empty
     * cells: the worksheet is the source of truth, and a figure the user typed
     * outranks one we summed or prorated.
     *
     * @template T
     *
     * @param  array<string, T>  $cells
     * @return array<string, T>
     */
    public static function emptyOnly(array $cells, int $year): array
    {
        $occupied = TrackingEntry::forUser()->where('year', $year)
            ->get(['category_id', 'month'])
            ->mapWithKeys(fn (TrackingEntry $entry) => [$entry->category_id.'_'.$entry->month => true])
            ->all();

        return array_diff_key($cells, $occupied);
    }

    /**
     * What a fill would write, for its confirm: the cells, the categories they
     * fall in, and the cells left alone because they already hold a figure,
     * which is named out loud because it is the whole safety story.
     *
     * @param  array<int, int>|null  $months
     * @param  array<string, mixed>  $scoped  the source's cells for those months
     * @param  array<string, mixed>  $fillable  emptyOnly($scoped)
     * @return array{year: int, months: ?array<int, int>, cells: int, categories: int, occupied: int}
     */
    public static function impact(int $year, ?array $months, array $scoped, array $fillable): array
    {
        return [
            'year' => $year,
            'months' => $months,
            'cells' => count($fillable),
            'categories' => count(array_unique(array_map(
                fn (string $key) => explode('_', $key)[0],
                array_keys($fillable),
            ))),
            'occupied' => count($scoped) - count($fillable),
        ];
    }

    /**
     * Each month's share of the year's budget, as worksheet cells: the year
     * spread flat with December carrying the rounding remainder, exactly as
     * the backfill wizard spreads an estimate (BackfillEstimator::months()), so
     * twelve filled months sum to the budget the planner shows.
     *
     * A line with no budget, and a month whose share rounds to nothing, offer
     * no cell: a $0.00 row would be a claim that nothing happened, and would
     * count toward TrackingCoverage on nothing (the ledger's exact-zero rule).
     *
     * @return array<string, string> "{categoryId}_{month}" => plain amount
     */
    public static function budgetCells(int $year): array
    {
        $annual = Budget::forUser()->where('year', $year)->where('amount', '>', 0)
            ->pluck('amount', 'category_id')
            ->map(fn ($amount) => (float) $amount)
            ->all();

        $cells = [];

        foreach (app(BackfillEstimator::class)->months($annual) as $categoryId => $months) {
            foreach ($months as $month => $amount) {
                if ($amount > 0) {
                    $cells[$categoryId.'_'.$month] = Money::plain($amount);
                }
            }
        }

        return $cells;
    }

    /**
     * One month's figures laid onto other months, as worksheet cells: what
     * Copy a month offers. Every entry in the source month, an explicit 0
     * included (it is a stored figure, the tracking rule), becomes a cell in
     * each target. A line with nothing in the source month offers nothing, so
     * a copy never clears a cell.
     *
     * Unlike the two fills this one may overwrite, which is the point of it on
     * a partly tracked year: partition() splits its cells into the empty ones
     * it writes and the figures it would replace, so the confirm can name
     * the two apart.
     *
     * @param  array<int, int>  $targets  never containing $from
     * @return array<string, string> "{categoryId}_{month}" => plain amount
     */
    public static function copyCells(int $year, int $from, array $targets): array
    {
        $source = TrackingEntry::forUser()->where('year', $year)->where('month', $from)
            ->pluck('amount', 'category_id');

        $cells = [];

        foreach ($targets as $month) {
            foreach ($source as $categoryId => $amount) {
                $cells[$categoryId.'_'.$month] = Money::plain((float) $amount);
            }
        }

        return $cells;
    }

    /**
     * A copy's cells split three ways against what the worksheet holds: empty
     * (written), different (replaced) and already equal (left alone, and
     * counted nowhere, since nothing happens to them).
     *
     * @param  array<string, string>  $cells
     * @return array{write: array<string, string>, replace: array<string, string>}
     */
    public static function partition(array $cells, int $year): array
    {
        $held = TrackingEntry::forUser()->where('year', $year)->get(['category_id', 'month', 'amount'])
            ->mapWithKeys(fn (TrackingEntry $entry) => [$entry->category_id.'_'.$entry->month => Money::plain((float) $entry->amount)])
            ->all();

        $write = array_diff_key($cells, $held);
        $replace = array_filter(
            array_intersect_key($cells, $held),
            fn (string $amount, string $key) => $held[$key] !== $amount,
            ARRAY_FILTER_USE_BOTH,
        );

        return ['write' => $write, 'replace' => $replace];
    }
}
