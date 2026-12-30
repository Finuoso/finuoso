<?php

namespace App\Bills;

use App\Enums\BillDateStatus;
use App\Models\Bill;
use App\Models\BillDate;
use Illuminate\Support\Carbon;

/**
 * Where a bill stands on one day: the date it is waiting on, the next one, and
 * the last one somebody answered. The one place the schedule and the stored
 * rows are read together.
 *
 * **At most one past date speaks** (the past-date rule in docs/bills-rules.md).
 * Marking dates is optional, so a reader who never does must see one quiet line
 * and not a year of arrears.
 */
final readonly class BillAgenda
{
    public function __construct(
        /** The latest date that has gone by without an answer. */
        public ?DueDate $unanswered,
        /** The next date, today included. Null once the bill has ended. */
        public ?DueDate $next,
        /** The last date marked paid or skipped. */
        public ?BillDate $answered,
    ) {}

    public static function for(Bill $bill, Carbon $today): self
    {
        $answered = $bill->dates->filter(fn (BillDate $date) => $date->status->isAnswer())->sortBy('due_on')->last();
        $rows = $bill->dates->keyBy(fn (BillDate $date) => $date->due_on->toDateString());

        // Dates changed by hand. One from before the anchor belongs to a
        // schedule the bill no longer keeps.
        $changed = $rows->toBase()
            ->filter(fn (BillDate $date) => $date->status === BillDateStatus::Changed
                && $date->due_on->greaterThanOrEqualTo($bill->anchor_on)
                && ($bill->ends_on === null || $date->due_on->lessThanOrEqualTo($bill->ends_on)))
            ->map(fn (BillDate $date) => self::due($bill, $date->due_on, $date))
            ->values();

        $schedule = $bill->schedule();

        $past = $schedule->before($today);
        $gone = $changed->filter(fn (DueDate $due) => $due->on->lessThan($today));
        if ($past !== null && ! $rows->has($past->toDateString())) {
            $gone->push(self::due($bill, $past));
        }
        $unanswered = $gone
            ->filter(fn (DueDate $due) => $bill->active_from === null || $due->on->greaterThanOrEqualTo($bill->active_from))
            // Answering a later date settles the ones before it.
            ->filter(fn (DueDate $due) => $answered === null || $due->scheduled->greaterThan($answered->due_on))
            ->sortBy(fn (DueDate $due) => $due->on->toDateString())
            ->last();

        $coming = $schedule->onOrAfter($today);
        while ($coming !== null && $rows->has($coming->toDateString())) {
            $coming = $schedule->onOrAfter($coming->copy()->addDay());
        }
        $next = $changed->filter(fn (DueDate $due) => $due->on->greaterThanOrEqualTo($today));
        if ($coming !== null) {
            $next->push(self::due($bill, $coming));
        }

        return new self(
            $unanswered,
            $next->sortBy(fn (DueDate $due) => $due->on->toDateString())->first(),
            $answered,
        );
    }

    /** The date to act on: the one waiting for an answer, or else the next. */
    public function current(): ?DueDate
    {
        return $this->unanswered ?? $this->next;
    }

    private static function due(Bill $bill, Carbon $scheduled, ?BillDate $row = null): DueDate
    {
        return new DueDate($scheduled, $row?->moved_to ?? $scheduled, (float) ($row?->amount ?? $bill->amount));
    }
}
