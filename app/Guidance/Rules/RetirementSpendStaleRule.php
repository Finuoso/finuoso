<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementPlan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * The spend estimate was built from a year that has since aged.
 *
 * This is the rule the derivation exists for. A bare figure cannot be aged —
 * $4,200 is just a number, and nothing about it says when or from what it was
 * worked out — which is why the estimator stores its rows and its source year
 * alongside the total rather than only the total.
 *
 * Two years, not one. A single year is normal drift on a figure decades from
 * being spent, and re-asking every January would train the user to dismiss the
 * one rule that is worth reading when it does fire.
 *
 * A **manually typed** figure is deliberately never stale. It has no source
 * year to age, and it was a deliberate statement rather than a derivation from
 * data that has moved on — RetirementSpendDerivation::ageInYears() answers null
 * for exactly that case.
 */
class RetirementSpendStaleRule extends GuidanceRule
{
    private const STALE_YEARS = 2;

    public function key(): string
    {
        return 'retirement-spend-stale';
    }

    public function label(): string
    {
        return 'Retirement spending estimate has aged';
    }

    public function description(): string
    {
        return 'A retirement cost worked out from spending that is now a couple of years old.';
    }

    public function priority(): int
    {
        return 75;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null || $plan->retirement_spend_monthly === null) {
            return 'once you have worked out what retirement will cost';
        }

        return $plan->spendDerivation()->isDerived()
            ? null
            : 'once your retirement spending is worked out from your own figures';
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $derivation = $plan->spendDerivation();
        $age = $derivation->ageInYears(Carbon::today()->year);

        if ($age === null || $age < self::STALE_YEARS) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'Your retirement spending estimate is from '.$derivation->sourceYear,
            body: 'You worked out '.Number::currency((float) $plan->retirement_spend_monthly)
                .' a month from your '.$derivation->sourceYear.' spending, which is '.$age
                .' years ago now. Everything the planner says about how long the money lasts rests '
                .'on that figure — reopening the estimate brings your own numbers up to date and '
                .'keeps the decisions you already made about each one.',
            ctaLabel: 'Revisit the estimate',
            ctaUrl: route('retirement.index'),
            context: [
                'source_year' => $derivation->sourceYear,
                'age_years' => $age,
                'monthly' => (float) $plan->retirement_spend_monthly,
            ],
        );
    }
}
