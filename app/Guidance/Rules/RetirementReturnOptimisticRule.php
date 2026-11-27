<?php

namespace App\Guidance\Rules;

use App\Enums\RiskProfile;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Support\Glidepath;
use App\Support\MarketAssumptions;

/**
 * An account projected at a return no portfolio can be expected to deliver.
 *
 * The mirror of RetirementReturnUnsetRule, and the opposite tail of the same
 * column: a zero rate makes every figure on the page too low, and an
 * unreachable one makes every figure too high. The second is the more dangerous
 * of the two, because nothing about it looks wrong — a plan resting on 15% will
 * report itself comfortably on track right up until it is time to live on it.
 *
 * **The claim is a ceiling, not a taste.** The catalog lists and rejects a
 * rule of this family — 4.15 implausible-history — because flagging a value for
 * being unusual "false-positives every time life genuinely changed". This rule
 * is not making that kind of claim. It says that no mix of stocks, bonds and
 * cash the app can represent produces the stated figure, since stocks are the
 * highest of the three and the account claims more than an all-stock portfolio.
 * That is arithmetic about the app's own model rather than an opinion about the
 * reader's judgment, and it is the footing 4.15 lacked.
 *
 * **The second reason 4.15 was rejected was that "there is no moment where the
 * user is looking at the number".** Here there is: the return field in the
 * account modal, where resources/js/return-check.js says the same thing live as
 * it is typed. This rule is the backstop for the figures already saved — the
 * ones typed before the check existed, and the ones typed past it anyway.
 *
 * The severity forks rather than the key, following the catalog's own note on
 * 2.2 that "the registry does not need two keys for one question". Above the
 * ceiling is a Warning, because it cannot be met. Between the most aggressive
 * preset and the ceiling is Info, because it can — but only by holding more in
 * shares than that preset does, which is a real position and worth saying out
 * loud rather than warning about.
 *
 * **That Info floor moves with the reader's age**, since the aggressive preset
 * is now a point on a glide path rather than a fixed mix. Near retirement the
 * band is wide, because an aggressive sixty-year-old's mix is well short of
 * all-stocks and exceeding it is an ordinary thing to have done. Far from
 * retirement it closes entirely — the aggressive mix *is* all-stocks out there,
 * so nothing sits between it and the ceiling, and every flag is a Warning. Both
 * ends are the right answer, which is the sign the floor belonged on the glide
 * path all along.
 *
 * A stated allocation is never flagged, whatever it blends to: the ceiling is
 * derived from the same table the allocation blends through, so a mix cannot
 * exceed it by construction. Only an override can, which is why the rule reads
 * the raw column rather than resolvedReturn().
 */
class RetirementReturnOptimisticRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-return-optimistic';
    }

    public function label(): string
    {
        return 'Retirement account with an unreachable growth rate';
    }

    public function description(): string
    {
        return 'An account projected to grow faster than any mix of stocks, bonds and cash is expected to.';
    }

    public function priority(): int
    {
        return 50;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $floor = $this->aggressiveReturn();
        $ceiling = MarketAssumptions::ceiling();

        $accounts = RetirementAccount::forUser()
            ->where(fn ($q) => $q->where('balance', '>', 0)->orWhere('monthly_contribution', '>', 0))
            ->where('expected_return_pct', '>', $floor)
            ->orderByDesc('expected_return_pct')
            ->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $highest = (float) $accounts->first()->expected_return_pct;
        $names = $accounts->pluck('name')->all();
        $unreachable = $highest > $ceiling;

        return new Nudge(
            key: $this->key(),
            title: count($names) === 1
                ? $names[0].' is projected to grow at '.$this->rate($highest).' a year'
                : count($names).' retirement accounts are projected to grow at up to '.$this->rate($highest).' a year',
            body: $unreachable
                ? 'Nothing Finuoso can model earns that. An all-stock portfolio is assumed to '
                    .'return '.$this->rate($ceiling).' a year over decades, and bonds and cash '
                    .'pull that figure down rather than up, so there is no mix that reaches '
                    .$this->rate($highest).'. Every projection resting on it — the pot at '
                    .'retirement, the health score, how long the money lasts — is too high, and '
                    .'nothing on the page will look wrong.'
                : 'That is above the '.$this->rate($floor).' Finuoso assumes for its most '
                    .'aggressive mix at your distance from retiring, so it means holding more in '
                    .'shares than that and getting the better end of it. That is a real position '
                    .'rather than an impossible one — worth knowing it is the assumption the '
                    .'plan rests on.',
            ctaLabel: 'Say how it is invested',
            ctaUrl: route('retirement.accounts'),
            severity: $unreachable ? Severity::Warning : Severity::Info,
            context: [
                'accounts' => $names,
                'highest' => round($highest, 4),
                'ceiling' => round($ceiling, 4),
                'unreachable' => $unreachable,
            ],
        );
    }

    /**
     * What the most aggressive preset earns **at this user's distance from
     * retirement** — the floor of the Info band.
     *
     * Horizon-resolved, which sharpens the claim rather than merely keeping it
     * compiling now that RiskProfile states no return table: the sentence
     * becomes "more than an aggressive mix earns *at your age*", which is the
     * thing a reader can act on.
     *
     * Two consequences worth knowing. Far from retirement the aggressive mix is
     * all shares, so this equals the ceiling and the Info band closes — correct,
     * because for a thirty-year-old no representable mix beats all-stocks and
     * anything above it is simply unreachable. And with no situation stored
     * there is no horizon at all, so this falls back to the ceiling: without
     * knowing when the money is needed the app can still say what is impossible,
     * which is the only claim it was ever entitled to make.
     */
    private function aggressiveReturn(): float
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return MarketAssumptions::ceiling();
        }

        $mix = RiskProfile::Aggressive->allocation(Glidepath::yearsToRetirement($plan));

        return $mix === null ? MarketAssumptions::ceiling() : MarketAssumptions::returnFor($mix);
    }

    /**
     * Trailing zeroes off, since these are read in a sentence rather than a
     * column: "9%" and not "9.0000%".
     */
    private function rate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.').'%';
    }
}
