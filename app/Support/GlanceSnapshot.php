<?php

namespace App\Support;

use App\Dashboard\WidgetRegistry;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;
use Illuminate\Support\Collection;

/**
 * The glance: net worth, the budget year so far, and the open savings goals,
 * for the signed-in user — the phone's first screen (`GET /api/v1/glance`) and
 * the assistant's `financial_snapshot` tool, one field list for both.
 *
 * **It asks the widgets for their figures and restates every one.** A widget's
 * data() is shaped for its Blade partial, not as a contract: the savings-goals
 * widget hands its partial whole SavingsGoal models, every column with them,
 * and passing that through would publish whatever the partial happens to need
 * next year. So the arithmetic is the widgets' own — one definition of net
 * worth, one of "over budget" — and the field list is this class's.
 *
 * Fixed rather than following `dashboard_widgets` because a layout is how a
 * page draws itself (the view-preference rule's reasoning, one level up): the
 * web dashboard's twelve-column grid is neither the phone's first screen nor
 * an assistant's question. Shared, so the two callers can never disagree about
 * what a figure is; `ApiContractTest` pins the phone's half.
 */
class GlanceSnapshot
{
    public function __construct(private WidgetRegistry $registry) {}

    /**
     * @return array{net_worth: ?array<string, ?string>, budget: ?array<string, mixed>, savings_goals: list<array<string, mixed>>}
     */
    public function data(): array
    {
        $unsaved = new DashboardWidget;

        $worth = $this->registry->get('net-worth')->data($unsaved);
        // Every reading of BudgetTrackingWidget::data(). v1 shipped the calendar
        // one (months elapsed) under the first names and the tracked one, at an
        // even twelfth a month, under `_tracked`. The API compatibility rule
        // forbids changing what a field means, so both keep them, and what the
        // widget draws now goes out as `_by_month`.
        ['calendar' => $budget, 'tracked' => $tracked, 'budget' => $byMonth] = $this->registry->get('budget-tracking')->data($unsaved);
        $spending = $tracked === null ? null : BudgetProgress::of($tracked['expense_actual'], $tracked['expense_expected']);
        $drawn = $byMonth === null ? null : BudgetProgress::of($byMonth['expense_actual'], $byMonth['expense_expected']);

        return [
            'net_worth' => $worth['has_data'] ? [
                'total' => Money::plain($worth['net_worth']),
                'accounts' => $worth['has_accounts'] ? Money::plain($worth['account_total']) : null,
                'retirement' => Money::plain($worth['retirement_total']),
                // Added after v1 shipped, additively. Null while the reader
                // keeps property out of net worth, matching the widget.
                'assets' => $worth['asset_total'] === null ? null : Money::plain($worth['asset_total']),
                'debts' => Money::plain($worth['debt_total']),
            ] : null,
            'budget' => $budget === null ? null : [
                'year' => $budget['year'],
                'months_elapsed' => $budget['months'],
                'expense_actual' => Money::plain($budget['expense_actual']),
                'expense_expected' => Money::plain($budget['expense_expected']),
                'income_actual' => Money::plain($budget['income_actual']),
                'income_expected' => Money::plain($budget['income_expected']),
                'top_over_budget' => $this->overBudget($budget['top_over_budget']),
                // Added after v1 shipped, additively: the same year measured over
                // the months that carry tracking, at a twelfth each. Actuals are
                // shared, since every entry is in a tracked month.
                'months_tracked' => $tracked['months'],
                'untracked_months' => $byMonth['untracked_months'],
                'expense_expected_tracked' => Money::plain($tracked['expense_expected']),
                'income_expected_tracked' => Money::plain($tracked['income_expected']),
                'top_over_budget_tracked' => $this->overBudget($tracked['top_over_budget']),
                // The bar for it, so no client has a rule of its own.
                'expense_percent_tracked' => $spending->percent,
                'expense_tone_tracked' => $spending->tone->value,
                // Added in 0.6, additively: those months against their own
                // budgets, bills in the months they fall due. What the web draws.
                'expense_expected_by_month' => Money::plain($byMonth['expense_expected']),
                'income_expected_by_month' => Money::plain($byMonth['income_expected']),
                'top_over_budget_by_month' => $this->overBudget($byMonth['top_over_budget']),
                'expense_percent_by_month' => $drawn->percent,
                'expense_tone_by_month' => $drawn->tone->value,
            ],
            'savings_goals' => SavingsGoal::forUser()->open()->with('accounts')->ordered()->get()
                ->map(fn (SavingsGoal $goal) => [
                    'id' => $goal->id,
                    'name' => $goal->name,
                    'target' => Money::plain($goal->target_amount),
                    'saved' => Money::plain($goal->currentAmount()),
                    'remaining' => Money::plain($goal->remainingAmount()),
                    'percent' => $goal->progressSegments()['percent'],
                    'target_date' => $goal->target_date?->toDateString(),
                    'status' => $goal->status()->value,
                    'status_label' => $goal->status()->label(),
                ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function overBudget(Collection $rows): array
    {
        return $rows->map(fn ($row) => [
            'category_id' => $row->category_id,
            'name' => $row->name,
            'actual' => Money::plain($row->actual_ytd),
            'expected' => Money::plain($row->expected_ytd),
        ])->values()->all();
    }
}
