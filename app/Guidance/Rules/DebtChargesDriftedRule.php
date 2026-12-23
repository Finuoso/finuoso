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
use App\Support\ChargeNotice;
use App\Support\Money;
use Illuminate\Support\Number;

/**
 * A stored charge figure no longer describes the card it came from.
 *
 * The hygiene half of the charge forecast (catalog class F), and the thing
 * that closes its loop. Nothing recomputes a stored figure on its own — the
 * charge-basis rule requires that re-basing be an explicit act, or a percentage
 * would compound against its own result — so something has to notice when the
 * ledger has moved away from it. This is that something.
 *
 * Mutually exclusive with DebtChargesUnmodelledRule by construction: that one
 * requires a null monthly_charge, this one a non-null one. See its docblock for
 * why the pair being disjoint matters while family suppression is unbuilt.
 *
 * **Both directions fire, and they are different messages.** A figure that is
 * too low understates the payoff date and warrants a warning; a figure that is
 * too high overstates it, and the person who actually cut their spending has
 * earned the better number as much as the other has earned the warning. Telling
 * only the first group would make this rule a device for noticing failure,
 * which is the feature's own failure mode inverted. ChargeNotice owns both
 * phrasings so the nudge and the modal cannot drift apart.
 */
class DebtChargesDriftedRule extends GuidanceRule
{
    public function __construct(private CardChargeObserver $observer, private ChargeForecastRebaser $forecast) {}

    public function key(): string
    {
        return 'debt-charges-drifted';
    }

    public function label(): string
    {
        return 'Charge forecast out of step with the ledger';
    }

    public function description(): string
    {
        return 'Whether the charges your plan assumes still match what the card is actually seeing.';
    }

    public function priority(): int
    {
        return 55;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function dormantReason(User $user): ?string
    {
        return $this->candidates()->doesntExist()
            ? 'once a linked card has a charge forecast to keep an eye on'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        foreach ($this->candidates()->with('account')->get() as $debt) {
            $stored = $debt->monthlyCharge();
            $observation = $this->observer->observe($debt->account);
            $notice = ChargeNotice::forStored($stored, $observation);

            if ($notice === null) {
                continue;
            }

            $observed = $observation->median();

            return new Nudge(
                key: $this->key(),
                title: $observed > $stored
                    ? $debt->name.' is being charged more than your payoff plan assumes'
                    : 'You are charging less on '.$debt->name.' than your payoff plan assumes',
                body: $notice->text.' Re-opening the debt reads the card again and updates the figure.',
                ctaLabel: 'Update the forecast',
                ctaUrl: Arrival::url(route('debt-advisor.debts'), $this->key(), $debt->id, 'charges'),
                severity: $observed > $stored ? Severity::Warning : Severity::Info,
                action: $this->action($debt, $stored, $this->forecast->figure($observation)),
                context: [
                    'debt_id' => $debt->id,
                    'debt' => $debt->name,
                    'stored' => $stored,
                    'observed' => $observed,
                ],
            );
        }

        return null;
    }

    /**
     * Take what the card is seeing now, at 100% of it: a share is the reader's own
     * intention, and somebody who planned to halve their charges and did not is the
     * one this most often speaks to. Null where the ledger supports no figure (the
     * card is cleared monthly, or barely used), and the link stays the way in.
     */
    private function action(DebtAccount $debt, float $stored, ?float $figure): ?NudgeAction
    {
        if ($figure === null) {
            return null;
        }

        [$from, $to] = [Number::currency($stored), Number::currency($figure)];

        return new NudgeAction(
            token: 'debt:'.$debt->id.':'.Money::plain($figure),
            label: "Use {$to}/mo",
            confirmTitle: "Expect {$to} a month on {$debt->name}?",
            confirmText: "This replaces the {$from} a month your payoff dates count now, so the date for {$debt->name} will move ".($figure > $stored ? 'later' : 'earlier').'. You can change the figure on the Debts tab.',
        );
    }

    public function act(User $user, Nudge $nudge): string
    {
        $debt = $this->candidates()->with('account')->findOrFail($nudge->context['debt_id']);
        $this->forecast->apply($debt, $this->observer->observe($debt->account));

        return 'Your plan now expects '.Number::currency($debt->monthlyCharge())." a month of new charges on {$debt->name}.";
    }

    /** Linked debts that already carry a forecast. */
    private function candidates()
    {
        return DebtAccount::forUser()->open()
            ->whereNotNull('account_id')
            ->whereNotNull('monthly_charge')
            ->orderBy('name');
    }
}
