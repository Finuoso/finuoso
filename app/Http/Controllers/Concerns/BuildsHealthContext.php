<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HealthComparison;
use App\Services\HealthPlanCostCalculator;
use App\Support\CurrentUser;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthVerdict;

/**
 * The three health-insurance tabs — Overview, Plans and Care estimate — open
 * with the same comparison switcher and tab strip, so they assemble the same
 * payload: the comparison list, the one being read (falling back to the newest
 * plan year), and the calculator's result for it. Every tab carries the result
 * because the care tab's strip and the plans tab's warnings read it too.
 */
trait BuildsHealthContext
{
    protected function healthContext(HealthPlanCostCalculator $calculator, ?HealthComparison $comparison): array
    {
        $comparisons = HealthComparison::forUser()->orderByDesc('plan_year')->orderBy('name')->get();
        $comparison = $this->ownedComparison($comparison) ?? $comparisons->first();
        $comparison?->load(['plans', 'members.needs.prices', 'scenarios.member', 'coverageOptions.assignments']);
        $result = $comparison === null ? null : $calculator->compare($comparison);

        return [
            'comparisons' => $comparisons,
            'comparison' => $comparison,
            'result' => $result,
            'verdict' => $result === null ? null : HealthVerdict::make($result),
            'limitsSource' => $comparison === null ? null : IrsHealthLimits::source($comparison->plan_year),
        ];
    }

    protected function ownedComparison(?HealthComparison $comparison): ?HealthComparison
    {
        if ($comparison !== null) {
            abort_unless($comparison->user_id === CurrentUser::id(), 404);
        }

        return $comparison;
    }
}
