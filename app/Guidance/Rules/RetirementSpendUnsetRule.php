<?php

namespace App\Guidance\Rules;

use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;

/**
 * Nobody has said what retirement will cost.
 *
 * Without that figure the planner can compound a pot but cannot answer the
 * question the pot exists for, and every strategy is compared on the size of
 * the balance alone — which ranks them by how much they accumulate rather than
 * by how long they last. It is also the prerequisite RetirementPotDepletesRule
 * waits on, so this is the rule that unlocks the other.
 *
 * The prompt exists because the estimator makes it cheap: the answer is seeded
 * from the user's own tracked spending, so this is asking them to review a
 * worksheet rather than to invent a number.
 */
class RetirementSpendUnsetRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-spend-unset';
    }

    public function label(): string
    {
        return 'Retirement spending not estimated';
    }

    public function helpKey(): ?string
    {
        return 'retirement';
    }

    public function description(): string
    {
        return 'No figure for what a month of retirement costs, so nothing can be drawn against the pot.';
    }

    public function priority(): int
    {
        return 48;
    }

    public function dormantReason(User $user): ?string
    {
        if (RetirementPlan::forUser()->doesntExist()) {
            return 'once you set your retirement situation';
        }

        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null || $plan->retirement_spend_monthly !== null) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'What will a month of retirement cost you?',
            body: 'Your accounts are projected, but nothing says what comes back out of them — so '
                .'the planner cannot tell you how long the money lasts, only how big it gets. '
                .'The estimate starts from what you already spend and asks one question of each '
                .'part of it: does this carry on?',
            ctaLabel: 'Work it out',
            ctaUrl: route('retirement.index'),
        );
    }
}
