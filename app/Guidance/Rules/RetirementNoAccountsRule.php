<?php

namespace App\Guidance\Rules;

use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;

/**
 * A retirement situation with nothing invested against it.
 *
 * The inverse of RetirementNoPlanRule, and the same dead end from the other
 * side: a target and a date with no accounts projects a balance of zero
 * forever, which is a truthful chart and a useless one.
 */
class RetirementNoAccountsRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-no-accounts';
    }

    public function label(): string
    {
        return 'A retirement plan with no accounts';
    }

    public function helpKey(): ?string
    {
        return 'retirement';
    }

    public function description(): string
    {
        return 'A retirement date and target set, but no accounts to project toward them.';
    }

    public function priority(): int
    {
        return 40;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementPlan::forUser()->doesntExist()
            ? 'once you set your retirement situation'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (RetirementAccount::forUser()->exists()) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'Add the accounts your retirement is saved in',
            body: 'You have said when you want to retire, but there are no accounts to get you '
                .'there — so every projection on the page is a flat line at nothing. A 401(k), an '
                .'IRA, anything with a balance and a rate is enough to start.',
            ctaLabel: 'Add an account',
            ctaUrl: route('retirement.accounts'),
        );
    }
}
