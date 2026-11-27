<?php

namespace App\Enums;

/**
 * Who moved a debt's balance on the day it was read.
 *
 * The distinction is the whole point of the column: progress is only measured
 * between figures the reader *reported*. A balance the app itself moved — a
 * plan applied, a debt closed out — is not a payment, and comparing across it
 * would credit a balance transfer as money paid down.
 */
enum BalanceReadingKind: string
{
    /** Typed or confirmed by the reader: the edit modal, /balances. */
    case Reported = 'reported';

    /** Moved by the app: starts a new chain rather than continuing one. */
    case Baseline = 'baseline';
}
