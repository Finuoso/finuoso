<?php

namespace App\Giving;

use App\Enums\CashFlow;
use App\Enums\GivingIncomeBase;
use App\Enums\GivingLineSource;
use App\Enums\GivingPoolSource;
use App\Models\Budget;
use App\Models\GivingPlan;
use App\Models\TrackingEntry;
use App\Services\BudgetSummaryService;
use App\Support\BudgetRemaining;
use App\Support\TakeHomePay;
use Illuminate\Support\Collection;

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

    /**
     * The same income less what comes out of a paycheck. Null when nothing does,
     * and when nothing is left. With the last mark taken off, the budget's
     * income is take-home pay again, so a plan based on this reads that rather
     * than losing its figure.
     */
    public function takeHome(int $year): ?float
    {
        $pay = TakeHomePay::budgeted($year) ?? $this->budgetIncome($year);

        return $pay !== null && $pay > 0 ? $pay : null;
    }

    /** The planner's Budget Remaining for the year, through the planner's own arithmetic. */
    public function budgetRemaining(int $year): float
    {
        return BudgetRemaining::of($this->summary->totalsForYear($year)['cashFlows']);
    }

    /**
     * Budget Remaining once the pool is given. Whatever the plan's budget lines
     * already hold is giving the budget has already counted, so only the
     * difference moves the figure; with no line, the whole pool is new money
     * leaving the budget.
     *
     * @param  list<int>  $lineIds
     */
    public function remainingAfter(int $year, float $pool, array $lineIds): float
    {
        return round($this->budgetRemaining($year) + ($this->budgeted($lineIds, $year) ?? 0.0) - $pool, 2);
    }

    /**
     * The budget rows of the plan's lines for a year, keyed by category id, each
     * with `items_exists`. A line with no row that year is absent.
     *
     * @param  list<int>  $lineIds
     * @return Collection<int, Budget>
     */
    public function budgetRows(array $lineIds, int $year): Collection
    {
        return Budget::forUser()->whereIn('category_id', $lineIds)->where('year', $year)
            ->withExists('items')->get()->keyBy('category_id');
    }

    /**
     * What the lines are budgeted together, or null when none has a row.
     *
     * @param  list<int>  $lineIds
     */
    public function budgeted(array $lineIds, int $year): ?float
    {
        $rows = $this->budgetRows($lineIds, $year);

        return $rows->isEmpty() ? null : round((float) $rows->sum('amount'), 2);
    }

    /**
     * What the worksheet says went to the plan's lines in a year, beside that
     * year's tracked Cash In, so "you gave 6.1% last year" is a share of what
     * actually came in rather than of a budget. Null when either side is empty.
     *
     * @param  list<int>  $lineIds
     * @return array{given: float, income: float, share: float}|null
     */
    public function trackedYear(array $lineIds, int $year): ?array
    {
        if ($lineIds === []) {
            return null;
        }

        $given = (float) TrackingEntry::forUser()->whereIn('category_id', $lineIds)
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
     * read: a share of a budget income that is empty, or budget lines that hold
     * nothing. A fixed pool has no recipe to re-read and answers its own figure.
     *
     * @param  list<int>  $lineIds
     */
    public function resolve(GivingPoolSource $source, array $derivation, array $lineIds, int $year, ?float $fixed = null): ?float
    {
        return match ($source) {
            GivingPoolSource::Fixed => $fixed,
            GivingPoolSource::Budget => $this->budgeted($lineIds, $year),
            GivingPoolSource::IncomeShare => $this->shareOf((float) ($derivation['pct'] ?? 0), $derivation, $year),
        };
    }

    /** What the plan's recipe gives today, or null when it is fixed or cannot be read. */
    public function drift(GivingPlan $plan): ?float
    {
        if ($plan->pool_source === GivingPoolSource::Fixed) {
            return null;
        }

        $now = $this->resolve($plan->pool_source, $plan->pool_derivation ?? [], $plan->lineIds(), $plan->year);

        return ($now !== null && abs($now - (float) $plan->pool_amount) >= 0.01) ? $now : null;
    }

    /**
     * One line's recipe turned back into its amount, from the same income the
     * plan names. Null when it cannot be read, and for those with nothing to read:
     * a typed amount, and the two that move with the plan.
     */
    public function lineAmount(GivingLineSource $source, ?float $pct, int $categoryId, array $derivation, int $year): ?float
    {
        return match ($source) {
            GivingLineSource::IncomeShare => $this->shareOf($pct ?? 0.0, $derivation, $year),
            GivingLineSource::Budget => $this->budgeted([$categoryId], $year),
            GivingLineSource::Rest, GivingLineSource::Fixed, GivingLineSource::PlanShare => null,
        };
    }

    /**
     * What each line's recipe gives today, for the lines where that has moved.
     *
     * @return array<int, float> category id => amount
     */
    public function lineDrift(GivingPlan $plan): array
    {
        $moved = [];
        foreach ($plan->lines as $line) {
            $now = $this->lineAmount($line->source, $line->pct === null ? null : (float) $line->pct,
                $line->category_id, $plan->pool_derivation ?? [], $plan->year);
            if ($now !== null && abs($now - (float) $line->amount) >= 0.01) {
                $moved[$line->category_id] = $now;
            }
        }

        return $moved;
    }

    private function shareOf(float $pct, array $derivation, int $year): ?float
    {
        $base = GivingIncomeBase::tryFrom($derivation['base'] ?? '') ?? GivingIncomeBase::Budget;
        $income = match ($base) {
            GivingIncomeBase::Gross => isset($derivation['gross']) ? (float) $derivation['gross'] : null,
            GivingIncomeBase::TakeHome => $this->takeHome($year),
            GivingIncomeBase::Budget => $this->budgetIncome($year),
        };

        return $income === null ? null : round($income * $pct / 100, 2);
    }
}
