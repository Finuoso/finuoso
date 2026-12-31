<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Support\Facades\DB;

/**
 * Ports legacy/year_navigation.inc: year discovery and creating a new
 * budget year from a prior year or from scratch.
 */
class YearNavigationService
{
    /** All years with budget data, newest first. */
    public function yearsWithBudget(): array
    {
        return Budget::forUser()
            ->distinct()->orderByDesc('year')->pluck('year')->all();
    }

    public function budgetExistsFor(int $year): bool
    {
        return Budget::forUser()->where('year', $year)->exists();
    }

    /**
     * How many budget entries each year holds, keyed by year.
     *
     * Feeds the reset confirmation, which has to quote what is actually about to
     * be destroyed rather than a guess — the rule CategoryDeletionImpact already
     * follows. One grouped query for every year, since the modal's year picker
     * can move before the user confirms.
     *
     * @return array<int, int>
     */
    public function budgetCountsByYear(): array
    {
        return Budget::forUser()
            ->groupBy('year')
            ->selectRaw('year, COUNT(*) as total')
            ->pluck('total', 'year')
            ->all();
    }

    /**
     * How many tracking entries each year holds, keyed by year.
     *
     * budgetCountsByYear's twin, and read alongside it: /budget/manage names the
     * tracking worksheet entries a year carries, because deleting that year's
     * budget deliberately leaves them behind (see the Manage Budgets rule).
     * Category-months, not months — the figure runs into the hundreds, so the
     * copy must never call them "tracked months" against a twelve-month year.
     *
     * @return array<int, int>
     */
    public function trackedCountsByYear(): array
    {
        return TrackingEntry::forUser()
            ->groupBy('year')
            ->selectRaw('year, COUNT(*) as total')
            ->pluck('total', 'year')
            ->all();
    }

    /**
     * Every budget year's budgeted-category count and per-cash-flow totals,
     * newest first.
     *
     * `entries` counts categories carrying a **non-zero** amount, not rows. A $0
     * row and no row at all are the same figure everywhere money is added up, so
     * counting the placeholder would let a card read "9 categories budgeted"
     * beside the em dash BudgetRemaining::budgeted() correctly prints for a year
     * holding nothing. Deliberately *not* the same figure as
     * BudgetYearDeletionImpact::budget_entries, which counts rows because rows —
     * and any note riding on them — are what the delete destroys.
     *
     * A year of nothing but $0 rows is still a budget year (it is in the picker,
     * and POST /budget/{year} 422s on it), so it stays in this list with
     * `entries` at 0 and the view renders its "nothing yet" form.
     *
     * One grouped query for the whole list rather than
     * BudgetSummaryService::totalsForYear() once per year — /budget/manage
     * renders every year at once and that method is scoped to one.
     *
     * Note the join. scopeForUser qualifies its column, so forUser() resolves to
     * budgets.user_id and `categories` bringing a user_id of its own along is
     * not ambiguous; rewrite the query and that is the thing to preserve. A cash
     * flow with no budgeted category has no key at all, the same `cashFlows`
     * convention BudgetSummaryService sets — every read is `?? 0`.
     *
     * @return array<int, array{entries: int, cashFlows: array<int, float>}>
     */
    public function totalsByYear(): array
    {
        $rows = Budget::forUser()
            ->join('categories', 'categories.id', '=', 'budgets.category_id')
            ->groupBy('budgets.year', 'categories.cash_flow')
            ->orderByDesc('budgets.year')
            // A conditional SUM rather than COUNT(*) — see the docblock. Written
            // this way rather than as a filtered COUNT so it reads the same on
            // SQLite and the MySQL the suite also runs against in CI.
            ->selectRaw('budgets.year as year, categories.cash_flow as cash_flow, '
                .'SUM(CASE WHEN budgets.amount <> 0 THEN 1 ELSE 0 END) as entries, '
                .'SUM(budgets.amount) as total')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $year = (int) $row->year;
            $totals[$year] ??= ['entries' => 0, 'cashFlows' => []];
            $totals[$year]['entries'] += (int) $row->entries;
            $totals[$year]['cashFlows'][(int) $row->cash_flow] = (float) $row->total;
        }

        return $totals;
    }

    /**
     * All years with tracking data, ascending. Deliberately a separate method:
     * navigableYears() stays budget-derived for all three year-nav pages (the
     * year-navigation rule); this feeds the budget report's multi-year charts,
     * which follow the tracked history instead.
     *
     * @return list<int>
     */
    public function yearsWithTracking(): array
    {
        return TrackingEntry::forUser()
            ->distinct()->orderBy('year')->pluck('year')->all();
    }

    /**
     * Every year the user has data for — budgeted, tracked, or both — descending.
     *
     * The union rather than the budget list alone, because a year can hold a
     * tracked history and no budget: the backfill wizard produces exactly that,
     * and deleting a year from /budget/manage does too (its confirmation says so
     * out loud). Left budget-derived, such a year was reachable only by typing
     * its URL.
     *
     * The one definition all three navigation answers read — the picker and the
     * «/» arrows — so a year the picker offers is never one the arrows skip.
     * totalsByYear() and /budget/manage deliberately stay budget-derived: a
     * screen about budgets lists budgets.
     *
     * @return list<int>
     */
    public function yearsWithData(): array
    {
        $years = array_unique([...$this->yearsWithBudget(), ...$this->yearsWithTracking()]);
        rsort($years);

        return array_values($years);
    }

    public function previousYearWithData(int $year): ?int
    {
        $earlier = array_filter($this->yearsWithData(), fn (int $candidate) => $candidate < $year);

        return $earlier === [] ? null : max($earlier);
    }

    public function nextYearWithData(int $year): ?int
    {
        $later = array_filter($this->yearsWithData(), fn (int $candidate) => $candidate > $year);

        return $later === [] ? null : min($later);
    }

    /**
     * The newest year holding a budget — deliberately *not* yearsWithData()'s
     * newest. Both callers are about copying a budget forward (the Add Budget
     * modal's default year and its "copy from latest available year"), and a
     * year that holds only tracking has no budget to copy.
     */
    public function latestBudgetYear(): ?int
    {
        return Budget::forUser()->max('year');
    }

    /**
     * The years <x-year-nav>'s picker offers, newest first.
     *
     * Every year holding data, plus the year being viewed and the current one —
     * so the picker always contains where you are and where "this year" is, even
     * before either has anything in it. Reads yearsWithData(), the same source
     * the prev/next buttons use on all three pages that carry the nav.
     *
     * @return list<int>
     */
    public function navigableYears(int $viewing): array
    {
        $years = array_unique([
            ...$this->yearsWithData(),
            $viewing,
            UserClock::today()->year,
        ]);
        $years = array_filter($years, fn (int $year) => $year >= YearParam::MIN && $year <= YearParam::max());
        rsort($years);

        return array_values($years);
    }

    /**
     * Copy all budget entries (and their items) from one year to another.
     * Categories that already have a non-zero entry in the target year are left
     * alone; categories with no entry, or a $0 placeholder entry, are (re)filled
     * from the source year.
     */
    public function copyBudgetFromYear(int $fromYear, int $toYear): bool
    {
        if (! $this->budgetExistsFor($fromYear)) {
            return false;
        }

        DB::transaction(function () use ($fromYear, $toYear) {
            $source = Budget::forUser()->where('year', $fromYear)->with('items')->get();
            $existing = Budget::forUser()->where('year', $toYear)->get()->keyBy('category_id');

            foreach ($source as $budget) {
                $target = $existing->get($budget->category_id);

                if ($target && (float) $target->amount !== 0.0) {
                    continue;
                }

                if ($target) {
                    $target->items()->delete();
                    $target->update(['amount' => $budget->amount, 'note' => $budget->note]);
                    $copy = $target;
                } else {
                    $copy = Budget::query()->create([
                        'category_id' => $budget->category_id,
                        'year' => $toYear,
                        'amount' => $budget->amount,
                        'note' => $budget->note,
                    ]);
                }

                foreach ($budget->items as $item) {
                    BudgetItem::query()->create([
                        'budget_id' => $copy->id,
                        'bill_id' => $item->bill_id,
                        'name' => $item->name,
                        'amount' => $item->amount,
                        'note' => $item->note,
                        'sort_order' => $item->sort_order,
                    ]);
                }
            }
        });

        return true;
    }

    /** Delete every budget entry (and its items, via cascade) for the year. */
    public function purgeYear(int $year): void
    {
        Budget::forUser()->where('year', $year)->delete();
    }

    /** Create $0 budget entries for every category that lacks one in the year. */
    public function createBlankBudget(int $year): bool
    {
        DB::transaction(function () use ($year) {
            $existing = Budget::forUser()->where('year', $year)->pluck('category_id')->all();

            Category::forUser()->whereNotIn('id', $existing)->pluck('id')
                ->each(fn (int $categoryId) => Budget::query()->create([
                    'category_id' => $categoryId,
                    'year' => $year,
                    'amount' => 0,
                ]));
        });

        return true;
    }
}
