<?php

namespace App\Http\Controllers\Concerns;

use App\Models\InsuranceScenario;
use App\Services\InsuranceNeedsProjector;
use App\Support\CurrentUser;
use App\Support\InsuranceProjectionPools;

/**
 * All three life-insurance tabs — the overview, the needs grid and the policy
 * plans — open with the same scenario switcher and tab strip
 * (_scenario-header.blade.php), so they assemble the same payload. They differ
 * in what sits below it, and only the overview carries the Outlook card and the
 * coverage chart (_scenario-summary.blade.php).
 */
trait BuildsInsuranceContext
{
    use ResolvesInsuredPerson;

    protected function insuranceContext(InsuranceNeedsProjector $projector, ?InsuranceScenario $scenario): array
    {
        $scenarios = InsuranceScenario::forUser()->with('insured')->orderBy('name')->get();
        $scenario = $this->ownedScenario($scenario) ?? $scenarios->first();

        $lineItems = $scenario?->lineItems()->with('yearOverrides')->get() ?? collect();
        $pools = $this->projectionPools();

        return [
            'scenarios' => $scenarios,
            'scenario' => $scenario,
            'lineItems' => $lineItems,
            'policyPlans' => $pools['plans'],
            // The plans page's policy modal needs the insured picker's options.
            'insuredPeople' => $insuredPeople = $this->insuredPeople(),
            'insuredSuggestions' => $this->insuredSuggestions($insuredPeople),
            'debts' => $pools['debts'],
            'accounts' => $pools['accounts'],
            // The needs modal offers the two retirement links only to a user who
            // has a plan — without one there is no retirement year for them to
            // turn on, and the projector would read them as broken.
            'retirementPlan' => $pools['retirementPlan'],
            'projection' => $scenario === null
                ? null
                : $projector->project(
                    $scenario, $lineItems, $pools['plans'], $pools['debts'],
                    $pools['retirementAccounts'], $pools['accounts'],
                    null, $pools['retirementPlan'],
                ),
        ];
    }

    /**
     * The plan list and the link-resolution pools every projection reads.
     *
     * The queries themselves moved to App\Support\InsuranceProjectionPools when
     * GoalTargetEstimator needed the same list and could not use a controller
     * trait to get it. Kept as a method here because every call site in this
     * trait reads it as one.
     */
    protected function projectionPools(): array
    {
        return InsuranceProjectionPools::build();
    }

    protected function ownedScenario(?InsuranceScenario $scenario): ?InsuranceScenario
    {
        if ($scenario !== null) {
            abort_unless($scenario->user_id === CurrentUser::id(), 404);
        }

        return $scenario;
    }
}
