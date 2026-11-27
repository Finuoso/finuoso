<?php

namespace App\Guidance\Rules;

use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;

/**
 * Retirement accounts exist, but nothing says when they are for.
 *
 * The projector needs a birth date and a retirement age to have a horizon at
 * all, so without the situation row the whole planner computes nothing — the
 * accounts sit there as a list of balances. This is the half of the pair the
 * user is most likely to hit, because adding an account is the obvious first
 * move and stating a situation is not.
 */
class RetirementNoPlanRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-no-plan';
    }

    public function label(): string
    {
        return 'Retirement accounts with no plan';
    }

    public function helpKey(): ?string
    {
        return 'retirement';
    }

    public function description(): string
    {
        return 'Retirement savings recorded, but no birth date or retirement age to project them to.';
    }

    public function priority(): int
    {
        return 40;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (RetirementPlan::forUser()->exists()) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'Your retirement accounts have nothing to aim at',
            body: 'You have recorded retirement savings, but not when you mean to stop working or '
                .'how long the money has to last. Those two dates are what turn a balance into a '
                .'projection — without them the planner cannot say whether you are on course.',
            ctaLabel: 'Set up your situation',
            ctaUrl: route('retirement.index'),
        );
    }
}
