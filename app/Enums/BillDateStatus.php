<?php

namespace App\Enums;

/**
 * What became of one of a bill's due dates. A date nobody has said anything
 * about has no row at all, so `Changed` is a date still to be answered that is
 * due on another day, or for another amount, this once.
 */
enum BillDateStatus: string
{
    case Changed = 'changed';
    case Paid = 'paid';
    case Skipped = 'skipped';

    public function isAnswer(): bool
    {
        return $this !== self::Changed;
    }
}
