<?php

namespace App\Services;

use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use Illuminate\Support\Facades\DB;

/**
 * Start next year's comparison from this year's: the same people, plans, care
 * and tax settings, ready to be edited as the new enrollment packet arrives.
 *
 * One transaction, remapping member and plan ids as it goes — a price override
 * and a coverage option's assignments point at both, and a plan's sponsor at a
 * person, so copying rows verbatim would leave the new comparison pointing back
 * into the old one.
 */
class HealthComparisonCopier
{
    public function copy(HealthComparison $source, string $name, int $planYear, ?string $note): HealthComparison
    {
        $source->load(['plans', 'members.needs.prices', 'scenarios', 'coverageOptions.assignments']);

        // Every create below asks the row quota for itself, and a refusal
        // throws inside the transaction — so a copy that would not fit
        // leaves nothing half-made behind.
        return DB::transaction(function () use ($source, $name, $planYear, $note) {
            $copy = HealthComparison::query()->create([
                'name' => $name,
                'plan_year' => $planYear,
                'note' => $note,
            ] + $source->only(['federal_rate_pct', 'state_rate_pct', 'fica_applies', 'pay_periods', 'hsa_catch_up', 'hsa_allocation']));

            $planIds = [];
            foreach ($source->plans as $plan) {
                // The sponsor is a person in the old comparison; it is pointed
                // at their copy once the people exist, below.
                $new = $plan->replicate(['user_id', 'comparison_id', 'sponsor_member_id']);
                $new->comparison_id = $copy->id;
                $new->save();
                $planIds[$plan->id] = $new->id;
            }

            $memberIds = [];
            foreach ($source->members as $member) {
                $newMember = HealthMember::query()->create([
                    'comparison_id' => $copy->id,
                    'name' => $member->name,
                    'role' => $member->role,
                    'sort_order' => $member->sort_order,
                ]);
                $memberIds[$member->id] = $newMember->id;

                foreach ($member->needs as $need) {
                    $newNeed = HealthCareNeed::query()->create(['member_id' => $newMember->id]
                        + $need->only(['name', 'service', 'unit_cost', 'low_count', 'medium_count', 'high_count', 'sort_order', 'note']));

                    foreach ($need->prices as $price) {
                        HealthNeedPrice::query()->create([
                            'need_id' => $newNeed->id,
                            'plan_id' => $planIds[$price->plan_id],
                            'unit_cost' => $price->unit_cost,
                        ]);
                    }
                }
            }

            foreach ($source->plans as $plan) {
                if ($plan->sponsor_member_id !== null && isset($memberIds[$plan->sponsor_member_id])) {
                    HealthPlan::query()->whereKey($planIds[$plan->id])->update(['sponsor_member_id' => $memberIds[$plan->sponsor_member_id]]);
                }
            }

            foreach ($source->coverageOptions as $option) {
                $newOption = HealthCoverageOption::query()->create(['comparison_id' => $copy->id]
                    + $option->only(['name', 'sort_order', 'note']));
                foreach ($option->assignments as $assignment) {
                    HealthCoverageAssignment::query()->create([
                        'option_id' => $newOption->id,
                        'member_id' => $memberIds[$assignment->member_id],
                        'plan_id' => $planIds[$assignment->plan_id],
                    ]);
                }
            }

            foreach ($source->scenarios as $scenario) {
                HealthScenario::query()->create([
                    'comparison_id' => $copy->id,
                    'member_id' => $memberIds[$scenario->member_id],
                ] + $scenario->only(['name', 'items', 'chance_pct', 'sort_order', 'note']));
            }

            return $copy;
        });
    }
}
