<?php

namespace App\Giving;

use App\Enums\CashFlow;
use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\GivingPlan;
use App\Models\TrackingEntry;
use App\Services\BudgetSummaryService;
use App\Support\BudgetRemaining;

/**
 * What the "how much" step is seeded from, and the one place a pool recipe is
 * turned back into a figure. Every number here is read from the user's own
 * budget and worksheet; nothing is invented, and a figure that cannot be read
 * is null rather than zero (docs/giving-rules.md).
 */
final class GivingPoolAdvisor
{
    public function __construct(private BudgetSummaryService $summary) {}

    /** The year's budgeted Cash In. Null when nothing is budgeted as income. */
    public function budgetIncome(int $year): ?float
    {
        $income = (float) ($this->summary->totalsForYear($year)['cashFlows'][CashFlow::Income->value] ?? 0);

        return $income > 0 ? round($income, 2) : null;
    }

    /** The planner's Budget Remaining for the year, through the planner's own arithmetic. */
    public function budgetRemaining(int $year): float
    {
        return BudgetRemaining::of($this->summary->totalsForYear($year)['cashFlows']);
    }

    /**
     * Budget Remaining once the pool is given. When the plan is linked to a
     * budget line, whatever that line already holds is giving the budget has
     * already counted, so only the difference moves the figure; otherwise the
     * whole pool is new money leaving the budget.
     */
    public function remainingAfter(int $year, float $pool, ?Category $category): float
    {
        $alreadyBudgeted = $category ? ($this->budgetAmount($category, $year) ?? 0.0) : 0.0;

        return round($this->budgetRemaining($year) + $alreadyBudgeted - $pool, 2);
    }

    /** One budget line's amount for a year, or null when the year has no row for it. */
    public function budgetAmount(Category $category, int $year): ?float
    {
        $budget = Budget::query()->where('category_id', $category->id)->where('year', $year)->first();

        return $budget === null ? null : (float) $budget->amount;
    }

    public function isItemized(Category $category, int $year): bool
    {
        return (bool) Budget::query()->where('category_id', $category->id)->where('year', $year)
            ->first()?->isItemized();
    }

    /**
     * What the worksheet says went to the linked line in a year, beside that
     * year's tracked Cash In, so "you gave 6.1% last year" is a share of what
     * actually came in rather than of a budget. Null when either side is empty.
     *
     * @return array{given: float, income: float, share: float}|null
     */
    public function trackedYear(?Category $category, int $year): ?array
    {
        if ($category === null) {
            return null;
        }

        $given = (float) TrackingEntry::forUser()->where('category_id', $category->id)
            ->where('year', $year)->sum('amount');

        $income = (float) TrackingEntry::forUser()->where('tracking_entries.year', $year)
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Income->value)
            ->sum('tracking_entries.amount');

        if ($given <= 0 || $income <= 0) {
            return null;
        }

        return ['given' => round($given, 2), 'income' => round($income, 2), 'share' => round($given / $income * 100, 1)];
    }

    /**
     * Turn a recipe back into a pool figure for a year. Null when it cannot be
     * read: a share of a budget income that is empty, or a budget line that does
     * not exist. A fixed pool has no recipe to re-read and answers its own figure.
     */
    public function resolve(GivingPoolSource $source, array $derivation, ?Category $category, int $year, ?float $fixed = null): ?float
    {
        return match ($source) {
            GivingPoolSource::Fixed => $fixed,
            GivingPoolSource::Budget => $category ? $this->budgetAmount($category, $year) : null,
            GivingPoolSource::IncomeShare => $this->shareOf($derivation, $year),
        };
    }

    /** What the plan's recipe gives today, or null when it is fixed or cannot be read. */
    public function drift(GivingPlan $plan): ?float
    {
        if ($plan->pool_source === GivingPoolSource::Fixed) {
            return null;
        }

        $now = $this->resolve($plan->pool_source, $plan->pool_derivation ?? [], $plan->category, $plan->year);

        return ($now !== null && abs($now - (float) $plan->pool_amount) >= 0.01) ? $now : null;
    }

    private function shareOf(array $derivation, int $year): ?float
    {
        $pct = (float) ($derivation['pct'] ?? 0);
        $base = GivingIncomeBase::tryFrom($derivation['base'] ?? '') ?? GivingIncomeBase::Budget;
        $income = $base === GivingIncomeBase::Gross
            ? (isset($derivation['gross']) ? (float) $derivation['gross'] : null)
            : $this->budgetIncome($year);

        return $income === null ? null : round($income * $pct / 100, 2);
    }
}
