<?php

namespace App\Enums;

/**
 * Where a reader stands on the emergency-fund ladder — the balanced approach
 * to expensive debt: a modest cushion first, then the debt, then the full
 * reserve. See the emergency-fund ladder rule in docs/savings-goal-rules.md.
 *
 * Derived on every read from two facts the app already holds (what the
 * emergency fund holds, and whether a debt at the high-rate line is open), so
 * there is no stored stage to go stale. The two stages before Cushion are
 * absences rather than steps, and are named so a rule can say which thing is
 * missing rather than staying quiet about both.
 */
enum LadderStage: string
{
    /** No goal is marked as the emergency fund (a months-of-expenses target). */
    case NoFund = 'no_fund';

    /** An expensive debt is open, and the fund has no starter cushion chosen yet. */
    case Unsized = 'unsized';

    /** Stage A: the fund holds less than its cushion. The cushion comes first. */
    case Cushion = 'cushion';

    /** Stage B: the cushion is in place and an expensive debt is open. The debt comes next. */
    case Payoff = 'payoff';

    /** Stage C: no expensive debt. Build the full reserve; only money past it is spare. */
    case Reserve = 'reserve';
}
