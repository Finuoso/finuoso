<?php

namespace App\Guidance\Rules;

use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\NudgeAction;
use App\Guidance\Severity;
use App\Models\DebtAccount;
use App\Models\User;
use App\Services\CardChargeObserver;
use App\Services\ChargeForecastRebaser;
use App\Support\Money;
use Illuminate\Support\Number;

/**
 * A linked card is still being charged, and the plan does not know.
 *
 * The execution-deficit case for debt (catalog class C): nothing about the
 * plan is wrong on its own terms, but reality has diverged from it — the payoff
 * date on screen was computed on the assumption that this balance only ever
 * goes down, and the ledger says otherwise every month.
 *
 * **The app's first rule that genuinely needs the ledger** (`requiresAccounts()`
 * true), which the ROADMAP asks for: until now that path was exercised only by
 * GuidanceEvaluatorTest's invented rules.
 *
 * Mutually exclusive with DebtChargesDriftedRule by construction — this one
 * requires a null monthly_charge and that one requires a non-null one — the same
 * guarantee debt-budget-surplus and debt-payment-underbudgeted rest on. That
 * matters more than usual here: there are already seven debt-family rules and
 * per-family suppression is still unbuilt (catalog §0.1), so a pair that could
 * both fire on one card would be the batch that made the volume problem real.
 *
 * Two things it must not do, and both are the honesty test the ROADMAP applied
 * when it declined a standing outlier rule. It must not fire for somebody who
 * pays their card in full every month — that is not a defect, it is how the
 * product is meant to be used, and ChargeObservation::isTransactor() is what
 * separates them. And it must not fire on trivial amounts: a card seeing $8 a
 * month is not a card that changes anyone's payoff date.
 */
class DebtChargesUnmodelledRule extends GuidanceRule
{
    public function __construct(private CardChargeObserver $observer, private ChargeForecastRebaser $forecast) {}

    public function key(): string
    {
        return 'debt-charges-unmodelled';
    }

    public function label(): string
    {
        return 'Still charging on a card you are paying down';
    }

    public function description(): string
    {
        return 'Whether a linked card is taking on new charges your payoff plan does not account for.';
    }

    public function priority(): int
    {
        return 25;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function helpKey(): ?string
    {
        return 'debt-ongoing-charges';
    }

    /**
     * The cheap pre-gate. One exists() rather than a transaction sweep per
     * card, per the framework's put-the-cheap-query-here convention.
     */
    public function dormantReason(User $user): ?string
    {
        return $this->candidates()->doesntExist()
            ? 'once a debt is linked to the credit card account that carries it'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        foreach ($this->candidates()->with('account')->get() as $debt) {
            $observation = $this->observer->observe($debt->account);

            if ($observation === null
                || ! $observation->isMeaningful()
                || $observation->isTransactor()) {
                continue;
            }

            $charged = $observation->median();
            $reduction = $observation->reduction();

            // A reduction can be negative, and that is the sharper case rather
            // than an edge one — it is a card being charged faster than it is
            // paid. "The balance came down -$2,400" is the sentence that came
            // out of ignoring the sign, so the direction is chosen in words.
            $movement = $reduction >= 0
                ? 'the balance came down '.Number::currency($reduction)
                : 'the balance went up '.Number::currency(abs($reduction));

            return new Nudge(
                key: $this->key(),
                title: Number::currency($charged).'/mo is still being charged to '.$debt->name,
                body: 'Your payoff date for '.$debt->name.' assumes nothing new gets charged to it, but '
                    .'it has been taking on about '.Number::currency($charged).' a month while '
                    .$movement.'. Telling the advisor what you expect to keep charging makes every '
                    .'projection it shows you a real one.',
                ctaLabel: 'Account for it',
                ctaUrl: Arrival::url(route('debt-advisor.debts'), $this->key(), $debt->id, 'charges'),
                severity: Severity::Warning,
                action: $this->action($debt, $this->forecast->figure($observation)),
                context: [
                    'debt_id' => $debt->id,
                    'debt' => $debt->name,
                    'charged' => $charged,
                    'reduction' => $observation->reduction(),
                ],
            );
        }

        return null;
    }

    /** The figure the title quotes, saved as the modal would save it. */
    private function action(DebtAccount $debt, ?float $charged): ?NudgeAction
    {
        if ($charged === null) {
            return null;
        }

        $figure = Number::currency($charged);

        return new NudgeAction(
            token: 'debt:'.$debt->id.':'.Money::plain($charged),
            label: "Use {$figure}/mo",
            confirmTitle: "Expect {$figure} a month on {$debt->name}?",
            confirmText: "Every payoff date will count {$figure} of new charges a month on {$debt->name}, so its date will move later. You can change the figure on the Debts tab.",
        );
    }

    public function act(User $user, Nudge $nudge): string
    {
        $debt = $this->candidates()->with('account')->findOrFail($nudge->context['debt_id']);
        $this->forecast->apply($debt, $this->observer->observe($debt->account));

        return 'Your plan now expects '.Number::currency($debt->monthlyCharge())." a month of new charges on {$debt->name}.";
    }

    /** Linked debts that model no charges yet. */
    private function candidates()
    {
        return DebtAccount::forUser()->open()
            ->whereNotNull('account_id')
            ->whereNull('monthly_charge')
            ->orderBy('name');
    }
}
