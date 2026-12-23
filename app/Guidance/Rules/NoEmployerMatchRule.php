<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\Situation;
use App\Models\User;

/**
 * An account being paid into with no employer match recorded.
 *
 * **Deliberately a question, and the distinction is the whole rule.** A zero
 * match may be perfectly true — plenty of accounts have none — or it may be an
 * unrecorded one, and the app cannot tell the two apart. Without a recorded
 * match it cannot say "you are leaving money on the table": that claim needs
 * the cap and the rate, and inventing them to make a stronger nudge would be
 * inventing the user's benefits package. Once they are recorded the match
 * rule shows what is unclaimed, from the user's own figures.
 *
 * **One recorded match answers it for every account.** Somebody who has entered
 * a match knows where theirs is, and the account beside a matched 401(k) is
 * usually an IRA, which no employer matches. Only an account still being paid
 * into counts: an old employer's match says nothing about this one's.
 *
 * So it asks whether the figure is right, which is a thing the user can answer
 * in one look, and says nothing about what the answer implies. Annually, since
 * a match changes about that often, and low priority because a genuine "no,
 * there is no match" leaves this firing forever otherwise.
 */
class NoEmployerMatchRule extends GuidanceRule
{
    public function key(): string
    {
        return 'no-employer-match';
    }

    public function label(): string
    {
        return 'Employer match not recorded';
    }

    public function description(): string
    {
        return 'An account you contribute to with its employer match left at zero — which may be right, or may be unrecorded.';
    }

    public function helpKey(): ?string
    {
        return 'retirement-employer-match';
    }

    public function priority(): int
    {
        return 80;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        // Someone who has said they have no employer has answered this already.
        if (Situation::current()->employment?->hasEmployer() === false) {
            return 'once you work for an employer';
        }

        return RetirementAccount::forUser()->where('monthly_contribution', '>', 0)->doesntExist()
            ? 'once you are contributing to a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        // No match is a zero limit or a zero rate: either way nothing is paid.
        [$unmatched, $matched] = RetirementAccount::forUser()
            ->where('monthly_contribution', '>', 0)
            ->get()
            ->partition(fn (RetirementAccount $account) => (float) $account->employer_match_monthly <= 0
                || ($account->employer_match_rate_pct !== null && (float) $account->employer_match_rate_pct <= 0));

        if ($unmatched->isEmpty() || $matched->isNotEmpty()) {
            return null;
        }

        $accounts = $unmatched->pluck('name')->all();

        return new Nudge(
            key: $this->key(),
            title: 'Does your employer match your retirement savings?',
            body: count($accounts) === 1
                ? 'You contribute to '.$accounts[0].' every month with no employer match recorded. '
                    .'If there is one, adding it here counts it toward your projection; if there '
                    .'is not, this is already right and you can dismiss it.'
                : 'You contribute to '.count($accounts).' accounts with no employer match recorded. '
                    .'If any of them are matched, adding the figure counts it toward your '
                    .'projection; if none are, this is already right and you can dismiss it.',
            ctaLabel: 'Check your accounts',
            ctaUrl: route('retirement.accounts'),
            context: ['accounts' => $accounts],
        );
    }
}
