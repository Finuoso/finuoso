<?php

namespace App\Services;

use App\Models\SavingsGoal;
use App\Support\GoalFunding;
use App\Support\GoalPace;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the budget sets aside for a savings goal, against what the goal needs
 * each month to finish on time.
 *
 * The third twin of DebtBudgetReconciler and RetirementBudgetReconciler, and
 * the same shape down to their two standing rules: the budget is summed over
 * **distinct** categories, because one "Transfer to Savings" line routinely
 * funds two goals and counting it once per goal would double it; and the link
 * is only an input to this figure and a label on a card, never an override of
 * what the goal needs, which stays GoalPace's answer.
 *
 * The budget is *this year's* line spread flat, as the twins read it. An
 * unlinked goal is not this service's subject: nothing says which line pays
 * into it, and guessing from a name would invent the link.
 */
class GoalBudgetReconciler
{
    public function __construct(private BudgetSummaryService $budgets) {}

    /**
     * Keyed by goal id, for the linked open goals among those given. Pass
     * every open goal on the lines in question, or a shared line will read as
     * funding fewer goals than it does.
     *
     * @param  Collection<int, SavingsGoal>  $goals
     * @return Collection<int, GoalFunding>
     */
    public function forGoals(Collection $goals, ?Carbon $today = null): Collection
    {
        $today ??= UserClock::today();
        $linked = $goals->filter(fn (SavingsGoal $g) => $g->category_id !== null && ! $g->isClosed());

        if ($linked->isEmpty()) {
            return collect();
        }

        $rows = $this->budgets->ytdComparison($today->year, $today)->keyBy('category_id');
        $paces = $linked->mapWithKeys(fn (SavingsGoal $g) => [$g->id => GoalPace::for($g, $today)?->monthly]);

        return $linked->mapWithKeys(function (SavingsGoal $goal) use ($linked, $rows, $paces, $today) {
            $onLine = $linked->where('category_id', $goal->category_id);
            $row = $rows->get($goal->category_id);

            return [$goal->id => new GoalFunding(
                line: $row->name ?? $goal->fundingLine?->name ?? 'Category',
                year: $today->year,
                budgeted: round((float) ($row->annual_budget ?? 0) / 12, 2),
                goalNeeds: $paces[$goal->id],
                needed: round((float) $onLine->sum(fn (SavingsGoal $g) => $paces[$g->id] ?? 0), 2),
                others: $onLine->reject(fn (SavingsGoal $g) => $g->id === $goal->id || $paces[$g->id] === null)
                    ->pluck('name')->values()->all(),
                unpriced: $onLine->reject(fn (SavingsGoal $g) => $g->id === $goal->id || $paces[$g->id] !== null)
                    ->pluck('name')->values()->all(),
            )];
        });
    }

    /** One goal, read against every open goal sharing its line. */
    public function forGoal(SavingsGoal $goal, ?Carbon $today = null): ?GoalFunding
    {
        if ($goal->category_id === null) {
            return null;
        }

        $sharing = SavingsGoal::forUser()->open()->with('accounts')
            ->where('category_id', $goal->category_id)->get();

        return $this->forGoals($sharing, $today)->get($goal->id);
    }
}
