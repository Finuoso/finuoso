<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Enums\CashFlow;
use App\Models\DashboardWidget;
use App\Services\BudgetSummaryService;

class BudgetTrackingWidget extends WidgetType
{
    public function __construct(private BudgetSummaryService $summary) {}

    public function key(): string
    {
        return 'budget-tracking';
    }

    public function label(): string
    {
        return 'Tracking to Budget';
    }

    public function description(): string
    {
        return 'Year-to-date spending and income against your budget, with the most over-budget categories.';
    }

    public function data(DashboardWidget $widget): array
    {
        $year = (int) now()->year;
        $comparison = $this->summary->ytdComparison($year);
        $expenses = $comparison->where('cash_flow', CashFlow::Expense);
        $income = $comparison->where('cash_flow', CashFlow::Income);

        return ['budget' => $comparison->isEmpty() ? null : [
            'year' => $year,
            'months_elapsed' => $this->summary->monthsElapsed($year),
            'expense_actual' => round($expenses->sum('actual_ytd'), 2),
            'expense_expected' => round($expenses->sum('expected_ytd'), 2),
            'income_actual' => round($income->sum('actual_ytd'), 2),
            'income_expected' => round($income->sum('expected_ytd'), 2),
            'top_over_budget' => $expenses
                ->filter(fn ($row) => $row->expected_ytd > 0 && $row->actual_ytd > $row->expected_ytd)
                ->sortByDesc(fn ($row) => $row->actual_ytd / $row->expected_ytd)
                ->take(3)
                ->values(),
        ]];
    }
}
