<?php

namespace App\Enactment;

use App\Support\CloseoutRequest;
use Illuminate\Support\Number;

/**
 * What closing a goal or a debt leaves the reader to do in the world.
 *
 * The third translator, beside DebtPlanEnactment and RetirementEnactment, and
 * much the simplest: there is no action registry to walk and no contribution
 * split to be handed, only one question — has the money moved yet?
 *
 * ## What is silent, and why it has to stay silent
 *
 * **A goal closing on its own emits nothing**, even when the money has not gone
 * out yet. Two of the feature's own rules say so, and they agree. The voice
 * rules require a **counterparty**: EnactmentKind::whoWith() names who the
 * reader has to deal with, and a goal spent on the thing it was saved for has
 * nobody on the other side — "Spend $8,400 from New Car Fund" names no channel,
 * no institution and no person, which is the invented precision the
 * account-number and payment-day rules both refuse. And the emission test's
 * second half excludes it outright: *"if the data can say did this happen?, the
 * answer belongs in the data, not on a checkbox"* — savings_goals.closed_at is
 * that data.
 *
 * The consequence reaches the UI rather than being hidden here: the modal only
 * asks about timing when a debt is named, because that is the only branch with
 * anybody to ask about.
 *
 * **A close-out whose payment has already gone out emits nothing either**, which
 * is not a weaker version of the same point but the ordinary case. There is no
 * errand left. A follow-up written for it would be the copy rule's own failure
 * in reverse — a promise about something already done.
 *
 * ## What it does emit
 *
 * One PayLumpSum, shaped after LumpSum::payment() and deliberately not sharing
 * its code: that one narrates a payment a *plan* proposes, against a balance the
 * projector worked out, while this one narrates a payment the *reader* has
 * described, and its detail has a second record to account for. The two
 * sentences should read alike and are free to diverge; sharing a builder would
 * make one of them wrong the next time the other is improved.
 */
class CloseoutEnactment
{
    /** @return list<EnactmentAction> */
    public function for(CloseoutRequest $request, float $leftover): array
    {
        if ($request->alreadyPaid || ! $request->hasCounterparty() || $request->amount <= 0) {
            return [];
        }

        $debt = $request->debt;
        $paid = Number::currency(round($request->amount, 2));
        $was = Number::currency(round((float) $debt->balance, 2));

        return [new EnactmentAction(
            kind: EnactmentKind::PayLumpSum,
            subject: (string) $debt->name,
            title: $request->isJoint()
                ? sprintf('Pay %s to %s from %s.', $paid, $debt->name, $request->goal->name)
                : sprintf('Pay %s against %s.', $paid, $debt->name),
            detail: $this->detail($request, $leftover, $was),
            // The one column in the app that is genuinely a date a follow-up can
            // carry, and the same source LumpSum::payment() reads.
            dueOn: $debt->pay_by_date,
        )];
    }

    /**
     * The honesty clause: what is *now untrue* until the payment goes out.
     *
     * Both records are named in the joint case, because both have just been
     * written and a reader who only hears about the card would still be looking
     * at a goal whose balance is a claim rather than a fact. The leftover is
     * quoted rather than "emptied" wherever there is one — a goal closed at
     * $8,900 against an $8,400 card is not empty, and saying it is would be the
     * confident wrong answer this feature exists to remove.
     */
    private function detail(CloseoutRequest $request, float $leftover, string $was): string
    {
        $debt = $request->debt;
        $now = Number::currency(round(max(0.0, (float) $debt->balance - $request->amount), 2));

        if (! $request->isJoint()) {
            return sprintf(
                'Finuoso now shows %s at %s. It is still %s until the payment goes out.',
                $debt->name,
                $now,
                $was,
            );
        }

        return sprintf(
            'Finuoso now shows %s at %s and %s. Until the payment goes out, neither is true.',
            $debt->name,
            $now,
            $leftover > 0
                ? sprintf('%s down to %s', $request->goal->name, Number::currency(round($leftover, 2)))
                : sprintf('%s emptied', $request->goal->name),
        );
    }
}
