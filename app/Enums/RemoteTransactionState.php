<?php

namespace App\Enums;

/**
 * Where one provider-reported transaction stands on its way to the ledger.
 * See the staging and promotion rules in docs/bank-sync-rules.md.
 */
enum RemoteTransactionState: string
{
    /** Not yet posted at the bank. Never enters the ledger in this state. */
    case Pending = 'pending';
    /** Posted, but not eligible yet: its account feeds no ledger, or it predates `sync_from`. */
    case Staged = 'staged';
    /** Posted and eligible, but a dedupe tier flagged it — waiting for its owner. */
    case Held = 'held';
    /** In the ledger. Stays so if the ledger row is later deleted. */
    case Written = 'written';
    /** Its owner decided it does not belong in the ledger. */
    case Dismissed = 'dismissed';
    /** Was pending, and the provider stopped reporting it without it posting. */
    case Vanished = 'vanished';

    /** Whether a sync may still move this row on. The rest are decided. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Staged], true);
    }
}
