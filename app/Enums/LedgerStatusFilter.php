<?php

namespace App\Enums;

/**
 * What the ledger's status filter is set to — a three-way choice, not the boolean
 * "Uncleared only" checkbox it replaced in 2026-09.
 *
 * A checkbox could only ever ask one of the two questions a reader has, and the one it
 * asked was the less common: "what have I not reconciled yet" is a real question, but
 * so is "show me only what has actually settled", and a checkbox has no way to say it.
 *
 * Deliberately **not** TransactionStatus. That enum has three cases and this one has
 * three too, but they are not the same three: `Uncleared` here means *not cleared*,
 * which is how the boolean always behaved and so takes `Pending` rows with it. Mapping
 * this onto TransactionStatus would quietly hide every pending row from the one filter
 * a reader would use to go find them. See the clause in App\Support\LedgerFilter::apply().
 */
enum LedgerStatusFilter: string
{
    case All = 'all';
    case Cleared = 'cleared';
    case Uncleared = 'uncleared';

    /** The picker's own wording. "All statuses" matches "All categories" above it. */
    public function label(): string
    {
        return match ($this) {
            self::All => 'All statuses',
            self::Cleared => 'Cleared',
            self::Uncleared => 'Uncleared',
        };
    }

    /**
     * How the filter summary names this, or an empty string for the case that narrows
     * nothing. "Uncleared only" is the wording the checkbox used and is kept: it is the
     * same filter, and the reader should not have to re-learn it.
     */
    public function summary(): string
    {
        return match ($this) {
            self::All => '',
            self::Cleared => 'Cleared only',
            self::Uncleared => 'Uncleared only',
        };
    }

    public function isActive(): bool
    {
        return $this !== self::All;
    }
}
