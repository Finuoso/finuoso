<?php

namespace App\Support;

use App\Enums\FsaKind;
use App\Models\HealthComparison;
use App\Models\HealthPlan;
use Illuminate\Support\Number;

/**
 * Advisory checks of one plan against the IRS's figures for its plan year.
 *
 * None of these blocks a save: an employer's plan document is the authority,
 * and the most a bundled table can honestly say is "this looks off, check it".
 * Exactly two combinations are refused outright, by validation rather than
 * here, because no plan document can make them true — HSA money on a plan that
 * is not HSA-eligible, and a general-purpose FSA beside an HSA.
 */
final class HealthPlanChecks
{
    /** @return list<HealthPlanWarning> */
    public static function for(HealthComparison $comparison, HealthPlan $plan, int $memberCount, ?HealthAccountLimits $limits): array
    {
        $family = $memberCount >= 2;
        $coverage = $family ? 'family' : 'self-only';
        $year = $comparison->plan_year;
        $money = fn (float $amount) => Number::currency($amount);
        $usesAccounts = $plan->hsa_eligible || $plan->hasHsa() || $plan->hasFsa();
        $warnings = [];

        if ($limits === null) {
            if ($usesAccounts) {
                $warnings[] = HealthPlanWarning::make('no_limits',
                    "The IRS limits for {$year} are not bundled yet, so this plan's HSA and FSA amounts are not checked against them.");
            }
        } else {
            if ($plan->hsa_eligible && $plan->hasHsa()) {
                $limit = $limits->hsaLimit($family, $comparison->hsa_catch_up);
                $total = (float) $plan->hsa_employee + (float) $plan->hsa_employer;
                if ($total > $limit + 0.005) {
                    $warnings[] = HealthPlanWarning::make('hsa_over_limit',
                        'Your and your employer\'s HSA contributions add up to '.$money($total).", more than the {$year} "
                        ."{$coverage} limit of ".$money($limit).($comparison->hsa_catch_up ? ' (with the age-55 catch-up)' : '')
                        .'. Only the part within the limit is counted as tax-free here.');
                }
            }

            if (($plan->fsa_kind ?? FsaKind::None) !== FsaKind::None && $limits->fsaMax !== null) {
                if ((float) $plan->fsa_election > $limits->fsaMax + 0.005) {
                    $warnings[] = HealthPlanWarning::make('fsa_over_limit',
                        'The FSA election of '.$money((float) $plan->fsa_election)." is more than the {$year} limit of "
                        .$money($limits->fsaMax).'. Only the part within the limit is counted as tax-free here.');
                }
                if ((float) $plan->fsa_carryover > $limits->fsaCarryover + 0.005) {
                    $warnings[] = HealthPlanWarning::make('fsa_carryover_over_limit',
                        'At most '.$money($limits->fsaCarryover)." may carry over out of a {$year} FSA; this plan says "
                        .$money((float) $plan->fsa_carryover).'. Check the plan document.');
                }
            }

            if ($plan->hsa_eligible) {
                $deductible = (float) ($family ? $plan->deductible_family : $plan->deductible_individual);
                $minimum = $limits->hdhpMinDeductible($family);
                if ($deductible < $minimum - 0.005) {
                    $warnings[] = HealthPlanWarning::make('hdhp_deductible_low',
                        "An HSA-eligible plan needs a {$coverage} deductible of at least ".$money($minimum)." in {$year}; "
                        .'this one is '.$money($deductible).'. Check that the plan really is HSA-eligible.');
                }

                if ($family && $plan->deductible_embedded
                    && $plan->embeddedDeductible() < $limits->hdhpMinDeductibleFamily - 0.005) {
                    $warnings[] = HealthPlanWarning::make('hdhp_embedded_low',
                        'Under family coverage an HSA-eligible plan\'s per-person (embedded) deductible must be at least '
                        .'the family minimum of '.$money($limits->hdhpMinDeductibleFamily)." in {$year}; this one is "
                        .$money($plan->embeddedDeductible()).'. If the plan states a separate embedded deductible for '
                        .'family coverage, enter it as the per-person deductible under family coverage; otherwise check '
                        .'whether the deductible is really embedded.');
                }

                $oop = (float) ($family ? $plan->oop_max_family : $plan->oop_max_individual);
                $maximum = $limits->hdhpMaxOop($family);
                if ($oop > $maximum + 0.005) {
                    $warnings[] = HealthPlanWarning::make('hdhp_oop_high',
                        "An HSA-eligible plan's {$coverage} out-of-pocket maximum may not exceed ".$money($maximum)
                        ." in {$year}; this one is ".$money($oop).'.');
                }
            }
        }

        // A blank tier reads the next one up and a blank Family the self-only
        // figure (the tier rule), so a plan entered with one premium charges a
        // whole household the self-only price — silently, and only for the
        // plans entered that way, which can reorder the comparison.
        if ($family && ! $plan->hasPremiumTiers()) {
            $warnings[] = HealthPlanWarning::make('premium_self_only',
                "This plan covers {$memberCount} people but has only a self-only premium, so that figure is charged for "
                .'all of them. If the employer charges more for wider coverage, enter that premium on the plan.');
        }

        if ((float) $plan->hra_amount > 0 && $plan->hasHsa()) {
            $warnings[] = HealthPlanWarning::make('hra_with_hsa',
                'An HRA beside an HSA must be limited-purpose or pay only after the deductible, or it costs the HSA its '
                .'eligibility. This estimate lets the HRA pay first; check how yours works.');
        }

        return $warnings;
    }
}
