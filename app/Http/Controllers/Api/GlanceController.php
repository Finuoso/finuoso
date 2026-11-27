<?php

namespace App\Http\Controllers\Api;

use App\Dashboard\WidgetRegistry;
use App\Http\Controllers\Controller;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

/**
 * The phone's glance: net worth, the budget year so far, and the open savings
 * goals — a fixed set, not the user's dashboard layout.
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
 * web dashboard's twelve-column grid is not the phone's first screen.
 */
class GlanceController extends Controller
{
    public function __invoke(WidgetRegistry $registry): JsonResponse
    {
        $unsaved = new DashboardWidget;

        $worth = $registry->get('net-worth')->data($unsaved);
        $budget = $registry->get('budget-tracking')->data($unsaved)['budget'];

        return response()->json(['data' => [
            'net_worth' => $worth['has_data'] ? [
                'total' => Money::plain($worth['net_worth']),
                'accounts' => $worth['has_accounts'] ? Money::plain($worth['account_total']) : null,
                'retirement' => Money::plain($worth['retirement_total']),
                'debts' => Money::plain($worth['debt_total']),
            ] : null,
            'budget' => $budget === null ? null : [
                'year' => $budget['year'],
                'months_elapsed' => $budget['months_elapsed'],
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
                ])->all(),
        ]]);
    }
}
