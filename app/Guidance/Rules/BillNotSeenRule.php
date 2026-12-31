<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Nudge;
use App\Models\Bill;
use App\Models\User;
use App\Support\UserClock;

/**
 * A bill the ledger used to pay and has not this time, though the account has
 * newer transactions (App\Bills\BillWatch::lastSeen()).
 *
 * It never says "cancelled". All the app knows is that no payment it recognizes
 * has come, and a stopped service, another card and a new payee all look alike.
 */
class BillNotSeenRule extends BillRule
{
    public function key(): string
    {
        return 'bill-not-seen';
    }

    public function label(): string
    {
        return 'Bills with no recent payment';
    }

    public function description(): string
    {
        return 'Bills whose payments used to show in your ledger and have not lately.';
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

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if another bill goes without a payment.';
    }

    public function dormantReason(User $user): ?string
    {
        return Bill::forUser()->outgoing()->whereNull('paused_at')
            ->whereHas('dates', fn ($dates) => $dates->whereNotNull('transaction_id'))->doesntExist()
            ? 'once a payment in your ledger has been matched to a bill'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $unseen = $this->watch->read(UserClock::today())['unseen'];
        if ($unseen->isEmpty()) {
            return null;
        }

        ['bill' => $bill, 'on' => $on, 'last' => $last] = $unseen[0];
        $one = $unseen->count() === 1;

        return new Nudge(
            key: $this->key(),
            title: $one
                ? 'Bill not seen since '.$last->paid_on->format('M j').": {$bill->name}"
                : $unseen->count().' bills have no recent payment',
            body: ($one
                ? "{$bill->name} was due {$on->on->format('M j')}. The account it is paid from has newer transactions, but none that looks like it. "
                : 'Nothing in your ledger looks like the latest payment for '.$this->names($unseen).'. ')
                .($one ? 'If you stopped it, end it' : 'End any you have stopped').' so it leaves your totals. '
                .($one ? 'If you paid it another way, mark it paid.' : 'Mark paid any you paid another way.'),
            ctaLabel: $one ? 'See the bill' : 'See the bills',
            ctaUrl: $this->url($unseen),
            // The bill alone, not the date: one the reader has said is fine is
            // not raised again a month later.
            context: $this->about($unseen, fn () => 'unseen'),
        );
    }
}
