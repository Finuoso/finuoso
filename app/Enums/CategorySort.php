<?php

namespace App\Enums;

/**
 * How a category picker lists its options (Settings → Appearance).
 *
 * Grouped is the planner's own structure — section, then group, then the
 * planner's order. Alphabetical keeps the cash-flow sections apart (a picker
 * that interleaved income and spending would invite the wrong pick) and sorts
 * by name within each, which is also what makes the browser's own type-ahead
 * land where a reader expects: it jumps to the first option starting with the
 * letters typed, in document order.
 *
 * A user_settings column rather than a ViewPreference key, for the reason
 * cash_flow_terms is one: it is not how one page draws itself, it is how every
 * picker in the app reads, and the pickers have to agree.
 */
enum CategorySort: string
{
    case Grouped = 'grouped';

    case Alphabetical = 'alphabetical';

    public function label(): string
    {
        return match ($this) {
            self::Grouped => 'By group',
            self::Alphabetical => 'Alphabetical',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Grouped => 'Each group under its own heading, in the order the budget planner uses.',
            self::Alphabetical => 'A–Z within Cash In, Cash Out and Transfers. A name used in two groups shows its group in parentheses.',
        };
    }
}
