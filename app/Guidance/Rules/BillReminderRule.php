<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\Nudge;
use App\Models\Bill;
use App\Models\User;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * A renewal or the end of a free trial, as many days ahead as the reader asked
 * for on the bill (the bill-reminder rule in docs/bills-rules.md).
 *
 * In the digest too, which reaches only a reader who has stopped signing in. So
 * no copy here or on the form says an email will come.
 */
class BillReminderRule extends BillRule
{
    public function key(): string
    {
        return 'bill-reminder';
    }

    public function label(): string
    {
        return 'Bill reminders';
    }

    public function description(): string
    {
        return 'Renewals and free trials you asked to be reminded about.';
    }

    public function priority(): int
    {
        return 25;
    }

    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /** Short, or "not now" would outlast the date. */
    public function snoozeDays(): int
    {
        return 2;
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner for the next date you asked to be reminded of.';
    }

    public function dormantReason(User $user): ?string
    {
        return Bill::forUser()->outgoing()->whereNull('paused_at')->whereNotNull('remind_days')->doesntExist()
            ? 'once you ask to be reminded about a bill'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $due = $this->watch->read(UserClock::today())['due'];
        if ($due->isEmpty()) {
            return null;
        }

        ['bill' => $bill, 'on' => $on, 'trial' => $trial] = $due[0];
        $day = $on->on->format('M j');
        $price = ($bill->amount_varies ? 'about ' : '').Number::currency($on->amount);

        return new Nudge(
            key: $this->key(),
            title: match (true) {
                $due->count() > 1 => $due->count().' bills are due soon, the first on '.$day,
                $trial => "Free trial ends {$day}: {$bill->name}",
                default => "Bill due {$day}: {$bill->name}",
            },
            body: match (true) {
                $due->count() > 1 => 'You asked to be reminded about '.$this->names($due).'. If you mean to change or stop any of them, do it before they are charged.',
                $trial => "{$bill->name} is free until {$day}, and then {$price} {$bill->frequency->label()}. If you do not want to keep it, stop it before then.",
                default => "{$bill->name} is due {$day} and comes to {$price}. If you mean to compare prices or stop it, do that before then.",
            },
            ctaLabel: $due->count() > 1 ? 'See the bills' : 'See the bill',
            ctaUrl: $this->url($due),
            context: $this->about($due, fn (array $row) => $row['on']->scheduled->toDateString()),
        );
    }
}
