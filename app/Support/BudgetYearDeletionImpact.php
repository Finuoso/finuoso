<?php

namespace App\Support;

use App\Models\Budget;
use App\Models\TrackingEntry;

/**
 * Everything the delete-a-budget-year confirmation has to be honest about, in
 * one place so the endpoint and its tests read the same definition —
 * CategoryDeletionImpact's shape, for its reasons.
 *
 * The delete removes `budgets` rows and, by the DB cascade on
 * budget_items.budget_id, their sub-items. Both are counted, because an itemized
 * row's detail is destroyed with it and a count of "24 entries" says nothing
 * about the eleven line items underneath them.
 *
 * `tracked_months` is the opposite: it counts what *survives*. tracking_entries
 * has no foreign key to budgets and is deliberately left alone — the same scope
 * Reset Budget has always had. Quoting it is the point, since the consequence is
 * not obvious: the year leaves the picker while its figures remain. The key is
 * historical; the copy calls them **tracking worksheet entries**, because these
 * are category-months and the count runs well past twelve.
 *
 * Counted on demand rather than rendered onto every card, for the reason
 * CategoryDeletionImpact states: a count baked in at page render goes stale, and
 * it is about to be quoted as the scope of something irreversible.
 */
class BudgetYearDeletionImpact
{
    /**
     * @return array<string, mixed>
     */
    public static function make(int $year): array
    {
        $budgets = Budget::forUser()->where('year', $year)->withCount('items')->get();

        return [
            'year' => $year,
            // budgets is unique on (category_id, year), so this is one row per
            // category. Rows, not funded categories: a $0 placeholder and the
            // note it may carry are destroyed as surely as a $1,200 one, so this
            // deliberately reads higher than the "categories budgeted" count on
            // the same screen, which YearNavigationService::totalsByYear()
            // restricts to non-zero amounts.
            'budget_entries' => $budgets->count(),
            'itemized' => $budgets->where('items_count', '>', 0)->count(),
            'items' => (int) $budgets->sum('items_count'),
            'tracked_months' => TrackingEntry::forUser()->where('year', $year)->count(),
        ];
    }
}
