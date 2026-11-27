<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\DashboardWidget;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Services\RetirementProjector;

class RetirementHealthWidget extends WidgetType
{
    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement-health';
    }

    public function label(): string
    {
        return 'Retirement Health';
    }

    public function description(): string
    {
        return 'Your retirement health score, projected balance against what the drawdown needs, and time to retirement.';
    }

    public function data(DashboardWidget $widget): array
    {
        $plan = RetirementPlan::forUser()->first();

        return ['projection' => $plan
            ? $this->projector->project(
                $plan,
                RetirementAccount::forUser()->get(),
                null,
                RetirementMilestone::forUser()->whereNull('strategy_id')->get(),
            )
            : null];
    }
}
