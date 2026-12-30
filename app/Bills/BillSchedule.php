<?php

namespace App\Bills;

use App\Enums\BillFrequency;
use Illuminate\Support\Carbon;

/**
 * Every date a bill falls due, worked out from one of them and the frequency.
 * Nothing is stored ahead (the bill rule in docs/bills-rules.md), so a question
 * about any date is arithmetic from the anchor and costs the same however old
 * the bill is.
 *
 * Knows nothing of what was paid, skipped or moved: that is BillAgenda.
 */
final readonly class BillSchedule
{
    public function __construct(
        private Carbon $anchor,
        private BillFrequency $frequency,
        private ?Carbon $endsOn = null,
    ) {}

    /** The first due date on or after this day, or null once the bill has ended. */
    public function onOrAfter(Carbon $day): ?Carbon
    {
        return $this->withinEnd($this->frequency->after($this->anchor, $this->indexOnOrAfter($day)));
    }

    /** The last due date before this day, or null when there was none. */
    public function before(Carbon $day): ?Carbon
    {
        if ($this->endsOn !== null && $this->endsOn->lessThan($day)) {
            $day = $this->endsOn->copy()->addDay();
        }

        $index = $this->indexOnOrAfter($day) - 1;

        return $index < 0 ? null : $this->frequency->after($this->anchor, $index);
    }

    public function includes(Carbon $day): bool
    {
        return $this->onOrAfter($day)?->isSameDay($day) ?? false;
    }

    /** The same dates carrying on past the end, for a bill about to be started again. */
    public function withoutEnd(): self
    {
        return new self($this->anchor, $this->frequency);
    }

    private function withinEnd(Carbon $date): ?Carbon
    {
        return $this->endsOn !== null && $date->greaterThan($this->endsOn) ? null : $date;
    }

    private function indexOnOrAfter(Carbon $day): int
    {
        if ($day->lessThanOrEqualTo($this->anchor)) {
            return 0;
        }

        if (($days = $this->frequency->days()) !== null) {
            return (int) ceil(round($this->anchor->diffInDays($day)) / $days);
        }

        // Rounded down, so the date before this one is always in an earlier
        // month than $day and the first hit going up is the answer.
        $months = ($day->year - $this->anchor->year) * 12 + $day->month - $this->anchor->month;
        $index = intdiv($months, $this->frequency->months());

        while ($this->frequency->after($this->anchor, $index)->lessThan($day)) {
            $index++;
        }

        return $index;
    }
}
