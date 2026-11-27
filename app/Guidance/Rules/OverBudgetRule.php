<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetVarianceService;

/**
 * The threshold-driven case: something tracked this year has run far enough past
 * its budget that the worksheet is already tinting it red.
 *
 * The thresholds are deliberately not restated here. BudgetVarianceService owns
 * what "over" means and what counts as unfavorable — an expense over its share
 * is, an income under its share is — so this rule asks it and looks for cells at
 * its `alert` level. A second copy of that arithmetic would be a second thing to
 * keep in step with config('finuoso.budget_variance'), and the two would disagree
 * the first time either moved.
 *
 * requiresAccounts() stays false: this reads tracking entries, which the
 * worksheet writes by hand. It has nothing to do with the ledger, and a user who
 * has turned Accounts off should still hear about it.
 */
class OverBudgetRule extends GuidanceRule
{
    public function __construct(private BudgetVarianceService $variance) {}

    public function key(): string
    {
        return 'over-budget';
    }

    public function label(): string
    {
        return 'Categories running over budget';
    }

    public function helpKey(): ?string
    {
        return 'budget-report';
    }

    public function description(): string
    {
        return 'Tracked months that have run past their share of the budget in the direction that costs you.';
    }

    public function priority(): int
    {
        return 50;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    /**
     * Nothing budgeted is nothing to be over — not "you are within budget", which
     * is what the old null claimed. It is also the pre-gate this rule wants on its
     * own merits: three queries and the variance pass all hang off a budget
     * existing, so the exists() is the cheapest possible way to skip them.
     */
    public function dormantReason(User $user): ?string
    {
        $year = (int) now()->year;

        return Budget::forUser()->where('year', $year)->doesntExist()
            ? "once {$year} has a budget"
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $year = (int) now()->year;

        $budgets = Budget::forUser()->where('year', $year)->pluck('amount', 'category_id');
        $categories = Category::forUser()->get();
        $entries = TrackingEntry::forUser()->where('year', $year)->get()
            ->keyBy(fn (TrackingEntry $entry) => $entry->category_id.'_'.$entry->month);

        $states = $this->variance->cellStates($categories, $entries, $budgets);

        // Counted per category rather than per cell: three bad months in one
        // category is one thing to look at, not three, and "3 categories" is what
        // the report the CTA opens will actually show.
        $overIds = collect($states)
            ->filter(fn (array $state) => $state['level'] === 'alert')
            ->keys()
            ->map(fn (string $cell) => (int) explode('_', $cell)[0])
            ->unique();

        if ($overIds->isEmpty()) {
            return null;
        }

        $names = $categories->whereIn('id', $overIds)->pluck('name');
        $count = $names->count();

        // One line opens that line's own page, month by month. Several open
        // Where to Focus, which ranks them and links each to its own page.
        $ctaUrl = $count === 1
            ? route('reports.budget.category', ['year' => $year, 'category' => $overIds->first()])
            : route('reports.budget.focus', ['year' => $year]);

        return new Nudge(
            key: $this->key(),
            title: $count === 1
                ? "{$names->first()} is running over budget"
                : "{$count} categories are running over budget",
            body: $count === 1
                ? "At least one month of {$year} came in well past what you budgeted for "
                    ."{$names->first()}. The budget report shows which, and by how much."
                : 'At least one month of '.$year.' came in well past budget for '
                    .$names->take(3)->join(', ', ' and ')
                    .($count > 3 ? ' and others' : '').'.',
            ctaLabel: $count === 1 ? "See {$names->first()} month by month" : 'See where to focus',
            ctaUrl: $ctaUrl,
            severity: Severity::Warning,
            context: ['year' => $year, 'category_ids' => $overIds->values()->all()],
        );
    }
}
