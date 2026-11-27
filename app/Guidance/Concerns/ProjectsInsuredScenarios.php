<?php

namespace App\Guidance\Concerns;

use App\Models\InsuranceScenario;
use App\Services\InsuranceNeedsProjector;
use App\Support\InsuranceProjectionPools;

/**
 * The scenario-projection loop the two coverage rules share.
 *
 * Both ask a question of every scenario the user has finished setting up, and
 * both have to skip the ones with no insured — a scenario that names nobody
 * counts no coverage and reports its whole need as a gap, which is
 * InsuranceNoInsuredRule's business rather than a coverage shortfall. Leaving
 * that filter to each rule is how the two would eventually disagree about it.
 *
 * The pools come from App\Support\InsuranceProjectionPools, the seam that
 * already exists for callers outside a controller (GoalTargetEstimator was the
 * first). Fetched once per call, so projecting three scenarios costs the same
 * handful of queries as projecting one.
 *
 * Each rule still runs its **own** projection. docs/guidance-catalog.md §9 wants
 * one projection shared across a whole snapshot, and nothing in the app does
 * that yet — the retirement family runs thirteen outlook() calls per snapshot
 * for the same reason. Sharing the loop is not sharing the result, and the
 * larger fix belongs with that one, not here.
 */
trait ProjectsInsuredScenarios
{
    /** @return list<array{scenario: InsuranceScenario, summary: array<string, mixed>}> */
    protected function projectInsuredScenarios(InsuranceNeedsProjector $projector): array
    {
        $scenarios = InsuranceScenario::forUser()
            ->whereNotNull('insured_id')
            ->with(['lineItems.yearOverrides', 'insured', 'policyPlan'])
            ->orderBy('name')
            ->get();

        if ($scenarios->isEmpty()) {
            return [];
        }

        $pools = InsuranceProjectionPools::build();

        $projected = [];
        foreach ($scenarios as $scenario) {
            if ($scenario->lineItems->isEmpty()) {
                continue;
            }

            $projected[] = [
                'scenario' => $scenario,
                'summary' => $projector->project(
                    $scenario,
                    $scenario->lineItems,
                    $pools['plans'],
                    $pools['debts'],
                    $pools['retirementAccounts'],
                    $pools['accounts'],
                    null,
                    $pools['retirementPlan'],
                )['summary'],
            ];
        }

        return $projected;
    }
}
