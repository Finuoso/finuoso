<?php

namespace App\Bills;

use Illuminate\Support\Carbon;

/** One due date still to be answered: where it sits on the schedule, the day it is due, and for how much. */
final readonly class DueDate
{
    public function __construct(
        public Carbon $scheduled,
        public Carbon $on,
        public float $amount,
    ) {}

    /** Whether it is due on another day than its schedule says, this once. */
    public function moved(): bool
    {
        return ! $this->on->isSameDay($this->scheduled);
    }
}
