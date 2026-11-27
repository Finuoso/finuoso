<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Services\RetirementProjector;

/**
 * The retirement date has arrived and the plan still points at it.
 *
 * Once months-to-retirement hits zero the required contribution is null and the
 * accumulation half of the page has nothing left to say — but the plan is not
 * *wrong*, so nothing else in the app ever mentions it. Either the date passed
 * and the plan needs moving, or retirement actually happened, in which case the
 * page has a whole second half about how long the money lasts that the user has
 * no reason to know changed.
 *
 * Written as a question because the app cannot tell which of those two it is.
 */
class RetirementAgeReachedRule extends GuidanceRule
{
    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement-age-reached';
    }

    public function label(): string
    {
        return 'Retirement date reached';
    }

    public function description(): string
    {
        return 'A retirement age that is now in the past, leaving the plan with no horizon ahead of it.';
    }

    public function priority(): int
    {
        return 45;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementPlan::forUser()->doesntExist()
            ? 'once you set your retirement situation'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null || $this->projector->monthsToRetirement($plan) > 0) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'You have reached the age your plan retires at',
            body: 'Your plan retires at '.$plan->target_retirement_age.' and that age has arrived, '
                .'so there are no contributing years left to project. If you are still working, '
                .'move the age forward. If you are not, the planner now answers a different '
                .'question — how long what you have built will last at what you spend.',
            ctaLabel: 'Review your plan',
            ctaUrl: route('retirement.index'),
        );
    }
}
