<?php

namespace App\Guidance\Rules;

use App\Enums\LadderStage;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\EmergencyLadder;
use App\Support\Rate;
use Illuminate\Support\Number;

/**
 * Money sitting in savings while an expensive debt runs.
 *
 * This is the *only* place the debt advisor and savings goals meet, and it is
 * deliberately the lightest possible contact: the rule reads both sides and
 * says a sentence. There is no link, no column on either model, and no release
 * path owed to AccountLinkReleaser — a live debt-to-goal link would be the
 * app's third cross-feature link and its first bidirectional one, for an answer
 * that stops changing the moment the money moves.
 *
 * The copy refuses to give the instruction the arithmetic alone would support.
 * Clearing 22% debt with 4% savings wins on paper every time and is still the
 * wrong move for someone with no emergency fund, who then borrows the same
 * money back at the same rate the next time a tyre blows. So it states the
 * comparison, names the part that could move, and leaves the decision where it
 * belongs.
 *
 * **Since the emergency-fund ladder, it fires on surplus rather than on
 * totals.** It used to need every dollar saved to cover the whole balance,
 * which kept it silent for the reader it is most useful to: $2,000 spare beside
 * a $15,000 card. Now it speaks whenever the ladder finds money that could go
 * toward the debt, and quotes the part that could come off. The ladder is also
 * what lets the fund itself contribute. In the Payoff stage, what is above the
 * starter cushion is a candidate, because the balanced approach keeps the
 * cushion, clears the card, then rebuilds. Below the cushion this rule is
 * silent and emergency-cushion speaks instead, so the two never give opposite
 * advice at once. See the emergency-fund ladder rule in
 * docs/savings-goal-rules.md.
 *
 * **A dismissal re-arms** when the debt or the stage changes, or when the spare
 * figure has grown meaningfully past the one dismissed (rearms()). The Annually
 * cadence alone sat on $4,000 that appeared in June until January.
 *
 * The **query** is still deliberately duplicated from PaymentCapacityService
 * rather than shared; the *arithmetic* is not. Every per-goal line is drawn by
 * the model (pastTargetAmount()) or the ladder (spareIn()), so no rule invents
 * its own idea of what "spare" means. PaymentTier still bands a fund's money
 * above its cushion as savings a goal is counting on, which is true: this rule
 * suggests spending it and says the fund is rebuilt afterwards, while the offer
 * analyzer never recommends a drawdown at all.
 */
class HighAprVersusSavingsRule extends GuidanceRule
{
    /** Below this much spare there is nothing worth interrupting anyone about. */
    private const MIN_SPARE = 100.0;

    /** A dismissed suggestion comes back once the spare has grown by this much... */
    private const REARM_DOLLARS = 250.0;

    /** ...and by at least this share of what was dismissed. */
    private const REARM_SHARE = 0.25;

    public function key(): string
    {
        return 'high-apr-vs-savings';
    }

    public function label(): string
    {
        return 'Expensive debt beside idle savings';
    }

    public function description(): string
    {
        return 'Savings no goal needs right now, beside a high-interest debt.';
    }

    public function priority(): int
    {
        return 55;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function snoozeDays(): int
    {
        return 90;
    }

    /** What the Got it row says brings a dismissal back early; see rearms(). */
    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if a different debt is the costly one, your emergency fund moves to another stage, '
            .'or the money you could put toward the debt grows by at least $'.number_format(self::REARM_DOLLARS)
            .' and '.(int) round(self::REARM_SHARE * 100).'%.';
    }

    /**
     * Two cheap existence checks rather than one, so the wording names whichever
     * half is missing, and neither runs a projection. The stored rate rather than
     * the promo-aware one, because this is only the cheap gate: evaluate() asks
     * the ladder, which reads currentApr().
     */
    public function dormantReason(User $user): ?string
    {
        $rate = EmergencyLadder::highRate();

        if (DebtAccount::forUser()->open()->payingDown()->where('apr_pct', '>=', $rate)->doesntExist()) {
            return 'once you have a debt at '.Rate::plain($rate).' APR or more';
        }

        return SavingsGoal::forUser()->open()->doesntExist()
            ? 'once you have a savings goal'
            : null;
    }

    public function helpKey(): ?string
    {
        return 'debt-versus-savings';
    }

    public function evaluate(User $user): ?Nudge
    {
        // currentAmount() tolerates goals with no linked accounts, which is why
        // this rule needs no requiresAccounts() gate. One read for every figure,
        // so a linked goal's live balance is taken at one moment.
        $ladder = EmergencyLadder::read();
        $debt = $ladder->debt();

        // Below the cushion the cushion comes first, and emergency-cushion is
        // the rule that says so.
        if ($debt === null || $ladder->stage === LadderStage::Cushion) {
            return null;
        }

        $spare = $ladder->spare();

        if ($spare < self::MIN_SPARE) {
            return null;
        }

        $fromFund = $ladder->fundSpare();
        $fromGoals = $ladder->otherSpare();
        $apr = $debt->currentApr();
        $balance = round((float) $debt->balance, 2);
        $amount = round(min($spare, $balance), 2);
        $rate = rtrim(rtrim(number_format($apr, 2, '.', ''), '0'), '.');
        $yearlyCost = round($balance * $apr / 100, 2);

        $parts = [
            "{$debt->name} charges {$rate}%, about ".Number::currency($yearlyCost).' a year on its '
                .Number::currency($balance).' balance, more than almost any savings account pays.',
        ];

        if ($fromFund > 0 && $ladder->stage === LadderStage::Payoff) {
            $parts[] = 'Your emergency fund holds '.Number::currency($ladder->saved).', and the cushion you '
                .'chose to keep is '.Number::currency((float) $ladder->floor).'. The balanced approach keeps '
                .'the cushion, puts the '.Number::currency($fromFund).' above it toward the debt, and builds '
                .'the fund back to its full '.Number::currency($ladder->target).' once the debt is gone.';
        } elseif ($fromFund > 0) {
            $parts[] = Number::currency($fromFund).' of your emergency fund is past its target.';
        }

        if ($fromGoals > 0) {
            $parts[] = Number::currency($fromGoals).($fromFund > 0 ? ' more' : '')
                ." is saved past other goals' targets, which no goal is counting on.";
        }

        $parts[] = 'Whether to move it is your call.';

        return new Nudge(
            key: $this->key(),
            title: Number::currency($amount).' of your savings could come off '.$debt->name,
            body: implode(' ', $parts),
            ctaLabel: 'Model paying it down',
            ctaUrl: route('debt-plans.index'),
            context: [
                'debt_id' => $debt->id,
                'stage' => $ladder->stage->value,
                'saved' => $ladder->saved,
                'spare' => $spare,
                'amount' => $amount,
                'balance' => $balance,
                'floor' => $ladder->floor,
            ],
        );
    }

    /**
     * Back once the debt or the stage has changed, or once the spare figure has
     * grown past the dismissed one by a floor *and* a share, the
     * GoalTargetEstimator::meaningful() pair and for the same reason: a share
     * alone re-arms over $40, a floor alone sits on a doubling of a small sum.
     */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['spare'])) {
            return false;
        }

        if (($answered['debt_id'] ?? null) !== $nudge->context['debt_id']
            || ($answered['stage'] ?? null) !== $nudge->context['stage']) {
            return true;
        }

        $then = (float) $answered['spare'];
        $grown = (float) $nudge->context['spare'] - $then;

        return $grown >= max(self::REARM_DOLLARS, $then * self::REARM_SHARE);
    }
}
