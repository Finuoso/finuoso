<?php

namespace App\Support;

use App\Dashboard\WidgetRegistry;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;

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
        // The calendar reading, not the one the widget draws: v1 has always
        // published calendar-prorated figures under these names, and the API
        // compatibility rule forbids changing what a field means. See
        // BudgetTrackingWidget::data().
        $budget = $this->registry->get('budget-tracking')->data($unsaved)['calendar'];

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
                'top_over_budget' => $budget['top_over_budget']->map(fn ($row) => [
                    'category_id' => $row->category_id,
                    'name' => $row->name,
                    'actual' => Money::plain($row->actual_ytd),
                    'expected' => Money::plain($row->expected_ytd),
                ])->all(),
            ],
            'savings_goals' => SavingsGoal::forUser()->open()->with('accounts')->ordered()->get()
                ->map(fn (SavingsGoal $goal) => [
                    'id' => $goal->id,
                    'name' => $goal->name,
                    'target' => Money::plain($goal->target_amount),
                    'saved' => Money::plain($goal->currentAmount()),
                    'target_date' => $goal->target_date?->toDateString(),
                    'status' => $goal->status()->value,
                    'status_label' => $goal->status()->label(),
                ])->values()->all(),
        ];
    }
}
