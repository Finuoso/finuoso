<?php

namespace App\Services;

use App\Models\RetirementAccount;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the budget says about the retirement contributions, against what the
 * accounts actually take.
 *
 * The twin of DebtBudgetReconciler, and deliberately the same shape: it sums
 * budget over **distinct** categories, because one "To Retirement" transfer
 * routinely funds an IRA and a brokerage alike and counting it once per account
 * would double it; and the per-account link is only ever an input to this figure
 * and a label on a row — never a per-account contribution override, which would
 * become a second, competing definition of what goes in each month.
 *
 * The answer is *this year's* budget spread flat, for the reason the debt twin
 * gives: budgets are annual and per-year while a retirement plan runs for
 * decades, so this is a seed rather than a series.
 *
 * **The one place the two reconcilers differ is what an absent link means.** An
 * untagged debt is still paid out of cash the budget could have seen, so the
 * debt side nets its minimum out of unallocated income wherever it is not
 * covered. An unlinked retirement account is usually a *pre-tax payroll
 * deduction*, which never touches take-home pay and so is invisible to the
 * budget by construction. Netting it would understate spare income for the
 * commonest retirement account there is. So every figure here is scoped to the
 * linked accounts, and the unlinked ones are simply not this service's subject.
 */
class RetirementBudgetReconciler
{
    public function __construct(
        private BudgetSummaryService $budgets,
    ) {}

    /**
     * Null when no account names a category — there is nothing to reconcile,
     * and a row of zeroes would read as "your budget is empty" rather than "you
     * have not linked anything".
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<string, mixed>|null
     */
    public function forUser(Collection $accounts, ?int $year = null, ?Carbon $today = null): ?array
    {
        $today ??= UserClock::today();
        $year ??= $today->year;

        $linked = $accounts->filter(fn (RetirementAccount $a) => $a->category_id !== null);

        if ($linked->isEmpty()) {
            return null;
        }

        $rows = $this->budgets->ytdComparison($year, $today)->keyBy('category_id');
        $categoryIds = $linked->pluck('category_id')->unique()->values();

        $categories = $categoryIds
            ->map(function (int $id) use ($rows, $linked) {
                $row = $rows->get($id);
                $on = $linked->where('category_id', $id);
                $monthly = round((float) ($row->annual_budget ?? 0) / 12, 2);
                $puts = round($on->sum(fn (RetirementAccount $a) => (float) $a->monthly_contribution), 2);

                return [
                    'id' => $id,
                    'name' => $row->name ?? $on->first()?->category?->name ?? 'Category',
                    'monthly' => $monthly,
                    'accounts' => $on->pluck('name')->values()->all(),
                    'contributions' => $puts,
                    'headroom' => round($monthly - $puts, 2),
                ];
            })
            ->values();

        $budgeted = round($categories->sum('monthly'), 2);
        $contributions = round(
            $linked->sum(fn (RetirementAccount $a) => (float) $a->monthly_contribution),
            2,
        );

        return [
            'year' => $year,
            'categories' => $categories->all(),
            'budgeted' => $budgeted,
            'contributions' => $contributions,
            // The two sides of one subtraction, reported separately rather than
            // as a signed figure, because they are different states needing
            // different sentences — room left in the line, against a line that
            // does not cover what is already going out of it.
            'surplus' => round(max(0, $budgeted - $contributions), 2),
            'shortfall' => round(max(0, $contributions - $budgeted), 2),
        ];
    }
}
