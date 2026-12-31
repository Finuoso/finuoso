<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Nudge;
use App\Guidance\NudgeAction;
use App\Models\Bill;
use App\Models\User;
use App\Support\Money;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * A bill last paid at more than it says. The bill never follows a payment by
 * itself (the matching rule in docs/bills-rules.md), so this is where the reader
 * takes the new price.
 */
class BillPriceRoseRule extends BillRule
{
    public function key(): string
    {
        return 'bill-price-rose';
    }

    public function label(): string
    {
        return 'Bills that went up';
    }

    public function description(): string
    {
        return 'Bills you last paid more for than the amount you saved.';
    }

    public function priority(): int
    {
        return 65;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if a bill goes up again.';
    }

    public function dormantReason(User $user): ?string
    {
        return Bill::forUser()->outgoing()->whereNull('paused_at')->where('amount_varies', false)->whereHas('dates')->doesntExist()
            ? 'once a bill has been marked paid'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $risen = $this->watch->read(UserClock::today())['risen'];
        if ($risen->isEmpty()) {
            return null;
        }

        ['bill' => $bill, 'price' => $price, 'paid' => $paid] = $risen[0];
        $one = $risen->count() === 1;
        $more = Number::currency($risen->sum(
            fn (array $row) => round(($row['price'] - (float) $row['bill']->amount) * $row['bill']->frequency->perYear(), 2),
        ));
        $new = Number::currency($price);

        return new Nudge(
            key: $this->key(),
            title: $one ? "Bill went up to {$new}: {$bill->name}" : $risen->count().' bills went up',
            body: ($one
                ? "You paid {$new} for {$bill->name} on {$paid->paid_on->format('M j')}, and the bill says ".Number::currency((float) $bill->amount).". That is {$more} more a year. "
                : 'You last paid more than the amount saved for '.$this->names($risen).". Together that is {$more} more a year. ")
                .'Your totals use the old '.($one ? 'price' : 'prices').' until you take the new '.($one ? 'one.' : 'ones.'),
            ctaLabel: $one ? 'See the bill' : 'See the bills',
            ctaUrl: $this->url($risen),
            context: $this->about($risen, fn (array $row) => Money::plain($row['price'])),
            action: $one ? new NudgeAction(
                token: 'bill:'.$bill->id.':'.Money::plain($price),
                label: "Use {$new}",
                confirmTitle: "Use {$new} for {$bill->name}?",
                confirmText: "The bill will count as {$new} {$bill->frequency->label()} from now on. The amount you budget for the year stays as it is. You can change the price back by editing the bill.",
            ) : null,
        );
    }

    public function act(User $user, Nudge $nudge): string
    {
        [$id, $price] = explode(':', $nudge->context['records'][0]);
        $bill = Bill::forUser()->findOrFail((int) $id);
        $bill->update(['amount' => $price]);

        return "{$bill->name} is now ".Number::currency((float) $price).'.';
    }
}
