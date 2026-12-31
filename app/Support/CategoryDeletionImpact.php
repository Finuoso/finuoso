<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\DashboardWidget;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Everything the delete-a-category confirmation has to be honest about, in one
 * place so the endpoint and its tests read the same definition.
 *
 * A category has more hanging off it than the planner shows: budgets (and their
 * items, by a second-level cascade), the whole tracking history, ledger
 * transactions, remembered import names, bills, and any Category Spotlight widget —
 * which is the one that no foreign key protects, because dashboard_widgets
 * stores its subject in JSON.
 *
 * Counted on demand rather than rendered onto every row of the planner: this is
 * six counts for a modal that opens on almost no page loads, and a count baked
 * in at page render goes stale during a long Edit Categories session — exactly
 * when it is about to be quoted as the scope of an irreversible delete.
 */
class CategoryDeletionImpact
{
    /**
     * @return array<string, mixed>
     */
    public static function make(Category $category): array
    {
        return [
            'category' => [
                'id' => $category->id,
                'name' => $category->name,
                'group_name' => $category->group_name,
                'cash_flow' => $category->cash_flow->value,
            ],
            // budgets is unique on (category_id, year) and tracking_entries on
            // (category_id, year, month), so the row counts *are* years and months.
            'budget_years' => Budget::forUser()->where('category_id', $category->id)->count(),
            'tracked_months' => TrackingEntry::forUser()->where('category_id', $category->id)->count(),
            'transactions' => self::transactions($category)->count(),
            'aliases' => CategoryAlias::forUser()->where('category_id', $category->id)->count(),
            'widgets' => self::spotlights($category)->count(),
            'bills' => Bill::forUser()->where(fn ($either) => $either
                ->where('category_id', $category->id)
                ->orWhereHas('lines', fn ($lines) => $lines->where('category_id', $category->id)))->count(),
            'replacements' => self::replacements($category),
        ];
    }

    /**
     * The ledger transactions filed under this category, one for each however
     * many of a split's lines name it.
     *
     * @return Builder<Transaction>
     */
    public static function transactions(Category $category): Builder
    {
        return Transaction::forUser()->where(fn (Builder $either) => $either
            ->where('category_id', $category->id)
            ->orWhereHas('splits', fn (Builder $lines) => $lines->where('category_id', $category->id)));
    }

    /**
     * Category Spotlight widgets pointed at this category. No foreign key exists
     * to do this in SQL, and a JSON-path query would be dialect-specific, so the
     * user's widget rows are filtered in PHP — there are only ever a handful.
     *
     * @return Collection<int, DashboardWidget>
     */
    public static function spotlights(Category $category): Collection
    {
        return DashboardWidget::forUser()
            ->where('type', 'category-spotlight')
            ->get()
            ->filter(fn (DashboardWidget $widget) => (int) $widget->setting('category_id') === $category->id)
            ->values();
    }

    /**
     * Categories the transactions may be moved to: same cash flow only. A
     * transaction's sign is read through its category's cash_flow
     * (TransactionSummaryService), so moving Cash Out rows onto a Cash In
     * category would invert them — the same reason cash_flow is immutable on
     * edit.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function replacements(Category $category): array
    {
        return Category::forUser()
            ->where('cash_flow', $category->cash_flow->value)
            ->whereKeyNot($category->id)
            ->ordered()
            ->get()
            ->map(fn (Category $other) => [
                'id' => $other->id,
                'group_name' => $other->group_name,
                'name' => $other->name,
            ])
            ->all();
    }
}
