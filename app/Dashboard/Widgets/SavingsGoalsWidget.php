<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;

class SavingsGoalsWidget extends WidgetType
{
    public function key(): string
    {
        return 'savings-goals';
    }

    public function label(): string
    {
        return 'Savings Planner';
    }

    public function description(): string
    {
        return 'Where each savings goal stands, with a progress bar per goal.';
    }

    public function data(DashboardWidget $widget): array
    {
        // ordered(), not orderBy('target_date'): NULLs sort first in both drivers,
        // which would float every ongoing goal above the dated ones. The roll-up
        // sentence is the goal-status-summary component's, so no count here.
        return ['goals' => SavingsGoal::forUser()->open()->with('accounts')->ordered()->get()];
    }
}
