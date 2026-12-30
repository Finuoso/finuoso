<?php

namespace App\Enums;

/**
 * Which way a bill's money goes. Only `Out` is offered: `In` is there so that
 * paychecks need no migration when they are built (ROADMAP, "Bills &
 * Subscriptions", Phase 2). Every reader of bills goes through Bill::outgoing().
 */
enum BillDirection: string
{
    case Out = 'out';
    case In = 'in';
}
