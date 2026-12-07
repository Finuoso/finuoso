<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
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
 * comparison and names the caveat, and leaves the decision where it belongs.
 *
 * **The caveat can now name a figure**, which is what the savings split bought
 * this rule. It used to quote one total and then hedge about all of it — "keep
 * enough back for emergencies" is the right warning and a useless instruction,
 * since it does not say how much *enough* is. SavingsGoal::pastTargetAmount()
 * does: money past every target is money no goal is counting on, so the rule
 * can point at that figure specifically and leave the rest alone. Where nothing
 * is past a target it says so and keeps the old hedge, which is the honest
 * answer for someone whose savings are all still doing a job.
 *
 * The **query** is still deliberately duplicated from PaymentCapacityService
 * rather than shared, and the split does not change that; what it does change is
 * that the *arithmetic* must not be duplicated too. Both sides call the model,
 * so neither can invent its own idea of what "spare" means.
 */
class HighAprVersusSavingsRule extends GuidanceRule
{
    /** Below this the comparison is genuinely arguable and not worth a nudge. */
    private const APR_THRESHOLD = 15.0;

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
        return 'Savings balances that exceed a debt costing 15% APR or more.';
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

    /**
     * Two cheap existence checks rather than one, so the wording names whichever
     * half is missing — and neither runs a projection.
     */
    public function dormantReason(User $user): ?string
    {
        if (DebtAccount::forUser()->open()->where('apr_pct', '>=', self::APR_THRESHOLD)->doesntExist()) {
            return 'once you have a debt at 15% APR or more';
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
        // The rate is the one the debt charges *today*: a card on a 0% promotion
        // costs nothing yet whatever its stored APR says, and quoting 24.99% for
        // it would be wrong on screen (DebtAccount::currentApr()). A debt with
        // nothing owed is skipped rather than chosen and then abandoned, which
        // used to silence the rule whenever the dearest rate belonged to a card
        // already paid down while another expensive one still carried a balance.
        $today = now()->startOfDay();
        $debt = DebtAccount::forUser()->open()
            ->where('apr_pct', '>=', self::APR_THRESHOLD)
            ->get()
            ->filter(fn (DebtAccount $debt) => (float) $debt->balance > 0
                && $debt->currentApr($today) >= self::APR_THRESHOLD)
            ->sortByDesc(fn (DebtAccount $debt) => $debt->currentApr($today))
            ->first();

        if ($debt === null) {
            return null;
        }

        // currentAmount() tolerates goals with no linked accounts, which is why
        // this rule needs no requiresAccounts() gate. One query for both
        // figures, so a linked goal's live balance is read at one moment.
        $goals = SavingsGoal::forUser()->open()->with('accounts')->get();
        $saved = round($goals->sum(fn (SavingsGoal $goal) => $goal->currentAmount()), 2);
        $spare = round($goals->sum(fn (SavingsGoal $goal) => $goal->pastTargetAmount()), 2);

        $balance = (float) $debt->balance;

        if ($saved < $balance || $balance <= 0) {
            return null;
        }

        $apr = $debt->currentApr($today);
        $rate = rtrim(rtrim(number_format($apr, 2, '.', ''), '0'), '.');
        $yearlyCost = round($balance * $apr / 100, 2);

        return new Nudge(
            key: $this->key(),
            title: "{$debt->name} costs ".Number::currency($yearlyCost).' a year at '.$rate.'%',
            body: 'You have '.Number::currency($saved).' across your savings goals and '
                .Number::currency($balance)." on {$debt->name} at {$rate}%. Almost no savings account pays "
                .'more than that costs, so clearing some of it is usually the better return — '
                .($spare > 0
                    ? Number::currency($spare).' of what you have saved is past its goal target, which '
                        .'is the part no goal is counting on.'
                    : 'but every dollar you have saved is still funding a goal, so there is no spare '
                        .'part to take it from, and clearing the balance would set one of them back.'),
            ctaLabel: 'Model paying it down',
            ctaUrl: route('debt-plans.index'),
            context: [
                'debt_id' => $debt->id,
                'saved' => $saved,
                'spare' => $spare,
                'balance' => $balance,
            ],
        );
    }
}
