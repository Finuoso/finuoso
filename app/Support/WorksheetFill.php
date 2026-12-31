<?php

namespace App\Support;

use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\TrackingEntry;
use App\Services\BudgetByMonth;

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
 * ledger's totals, and alone may also replace estimates and refresh its own
 * earlier figures (ledgerPlan()); Fill from budget
 * (TrackingController::fillFromBudget()) offers each month's share of the
 * year's budget. Both apply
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
     * What Fill from ledger may write: the empty cells, as for any fill, and
     * two kinds of figure the worksheet holds but nobody typed. An `Estimate`
     * cell is replaced, because bank data for that month is better than a
     * share of the budget or a copied month. A `Ledger` cell is refreshed when
     * the ledger now says something else, because it was a summed figure to
     * begin with and later postings, splits or recategorizations moved the
     * sum. A `Manual` or `Import` cell is never touched: a figure the user
     * typed or brought in outranks one we summed, which is the rule this
     * widens and does not break.
     *
     * A `Ledger` cell the ledger no longer has a total for is **cleared**: its
     * transactions were moved to another line, and the line they moved to is
     * filled by this same plan, so keeping both counts the money twice. Only in
     * a month the ledger still has some total for. A month with none at all is
     * a ledger that was deleted or never reached back that far, which says
     * nothing about a figure it once gave.
     *
     * @param  array<string, string>  $cells  the ledger's cells, "{categoryId}_{month}" => plain amount
     * @return array{write: array<string, string>, estimates: array<string, string>, refresh: array<string, string>, cleared: array<string, ?string>} cleared holds each cell's note
     */
    public static function ledgerPlan(array $cells, int $year): array
    {
        $held = TrackingEntry::forUser()->where('year', $year)->get(['category_id', 'month', 'amount', 'source', 'note'])
            ->mapWithKeys(fn (TrackingEntry $entry) => [$entry->category_id.'_'.$entry->month => $entry])
            ->all();

        $plan = ['write' => [], 'estimates' => [], 'refresh' => [], 'cleared' => []];
        $known = [];

        foreach ($cells as $key => $amount) {
            $entry = $held[$key] ?? null;
            $known[(int) explode('_', $key)[1]] = true;

            if ($entry === null) {
                $plan['write'][$key] = $amount;
            } elseif ($entry->source === TrackingSource::Estimate) {
                $plan['estimates'][$key] = $amount;
            } elseif ($entry->source === TrackingSource::Ledger && Money::plain((float) $entry->amount) !== $amount) {
                $plan['refresh'][$key] = $amount;
            }
        }

        foreach (array_diff_key($held, $cells) as $key => $entry) {
            if ($entry->source === TrackingSource::Ledger && isset($known[$entry->month])) {
                $plan['cleared'][$key] = $entry->note;
            }
        }

        return $plan;
    }

    /**
     * Fill from ledger's confirm: impact()'s shape, with the replaced
     * estimates and refreshed ledger figures counted apart from the empty
     * cells, since each is a different thing to agree to. `cleared` is the
     * cells the ledger no longer has a total for, and `notes` how many of those
     * carry a note, which goes with its cell. `occupied` is what is left alone:
     * typed or imported figures, and ledger figures that already match.
     * `changes` is all of it together, what the confirm button asks: any one
     * kind alone is still something to do.
     *
     * @param  array<int, int>|null  $months
     * @param  array<string, string>  $scoped
     * @param  array{write: array<string, string>, estimates: array<string, string>, refresh: array<string, string>, cleared: array<string, ?string>}  $plan
     * @return array{year: int, months: ?array<int, int>, cells: int, estimates: int, refreshed: int, cleared: int, notes: int, changes: int, categories: int, occupied: int}
     */
    public static function ledgerImpact(int $year, ?array $months, array $scoped, array $plan): array
    {
        $filled = $plan['write'] + $plan['estimates'] + $plan['refresh'];
        $changed = $filled + $plan['cleared'];

        return [
            'year' => $year,
            'months' => $months,
            'cells' => count($plan['write']),
            'estimates' => count($plan['estimates']),
            'refreshed' => count($plan['refresh']),
            'cleared' => count($plan['cleared']),
            'notes' => count(array_filter($plan['cleared'], fn (?string $note) => $note !== null)),
            'changes' => count($changed),
            'categories' => count(array_unique(array_map(
                fn (string $key) => explode('_', $key)[0],
                array_keys($changed),
            ))),
            'occupied' => count($scoped) - count($filled),
        ];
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
     * Each month's share of the year's budget, as worksheet cells: what
     * BudgetByMonth gives it, in cents, so twelve filled months sum to the
     * budget the planner shows and a filled month is never over it. The backfill
     * wizard spreads flat instead (BackfillEstimator::months()): an estimate of
     * a past year has no monthly shape to claim.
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
            ->pluck('amount', 'category_id');
        $budget = app(BudgetByMonth::class)->forYear($year, $annual);

        $cells = [];

        foreach ($annual->keys() as $categoryId) {
            foreach ($budget->cents($categoryId) as $month => $amount) {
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
