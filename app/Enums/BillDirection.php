<?php

namespace App\Enums;

/**
 * Which way a bill's money goes. `In` is a paycheck, saved from a deposit (the
 * paycheck rule in docs/bills-rules.md). Every reader asks for one or the other,
 * through Bill::outgoing() or Bill::incoming(), so no total can mix them.
 */
enum BillDirection: string
{
    case Out = 'out';
    case In = 'in';
}
