<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Modules\LifeInsuranceModule;
use App\Services\InsuranceNeedsProjector;

class LifeInsuranceWidget extends WidgetType
{
    public function __construct(private InsuranceNeedsProjector $projector) {}

    public function key(): string
    {
        return 'life-insurance';
    }

    public function module(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function label(): string
    {
        return 'Life Insurance';
    }

    public function description(): string
    {
        return 'Coverage gap per needs-analysis scenario and the largest gap across them.';
    }

    public function data(DashboardWidget $widget): array
    {
        $scenarios = InsuranceScenario::forUser()->with(['lineItems.yearOverrides', 'insured', 'policyPlan'])
            ->orderBy('name')->get();

        if ($scenarios->isEmpty()) {
            return ['scenarios' => null];
        }

        $debts = DebtAccount::forUser()->get();
        $retirementAccounts = RetirementAccount::forUser()->get();
        $accounts = Account::visible()->get();
        // Supplies the retirement year the two retirement links turn on; without
        // it a linked row would read as broken here but not on the tabs.
        $retirementPlan = RetirementPlan::forUser()->first();
        // Every plan, because that is what the projector compares; the summary
        // it hands back still speaks for each scenario's *active* plan, which is
        // the gap this widget reports.
        $plans = InsurancePolicyPlan::forUser()->with('policies')->orderBy('name')->get();

        return ['scenarios' => $scenarios->map(fn ($scenario) => [
            'id' => $scenario->id,
            'name' => $scenario->name,
            'summary' => $this->projector->project(
                $scenario,
                $scenario->lineItems,
                $plans,
                $debts,
                $retirementAccounts,
                $accounts,
                null,
                $retirementPlan,
            )['summary'],
        ])];
    }
}
