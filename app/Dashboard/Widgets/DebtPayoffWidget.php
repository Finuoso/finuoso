<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\PromoGoals;

class DebtPayoffWidget extends WidgetType
{
    public function __construct(private DebtPlanProjector $projector) {}

    public function key(): string
    {
        return 'debt-payoff';
    }

    public function label(): string
    {
        return 'Debt Payoff';
    }

    public function description(): string
    {
        return 'Total debt, monthly payments, and your debt-free date on your current course.';
    }

    public function data(DashboardWidget $widget): array
    {
        $debts = PromoGoals::onto(DebtAccount::forUser()->open()->get());

        if ($debts->isEmpty()) {
            return ['payoff' => null];
        }

        // The current course exactly as the advisor's Overview asks it — the stored
        // monthly amount, extra payment, rollover and cascade gate — so the two can
        // never name different debt-free dates.
        $settings = DebtPlanSetting::forUser()->first()
            ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]);

        return [
            'payoff' => $this->projector->project(null, $debts, $settings),
            'total_balance' => round((float) $debts->sum('balance'), 2),
            'debt_count' => $debts->count(),
        ];
    }
}
