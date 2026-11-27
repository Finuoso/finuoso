<?php

namespace App\Enums;

/**
 * Where a tracking worksheet figure came from.
 *
 * Shaped on App\Enums\TransactionSource, and for the same reason: a stored
 * amount that was measured and one that was guessed at drive the same charts,
 * so the difference has to survive the write.
 *
 * The load-bearing property is that this is written on *every* save, not only
 * by the backfill wizard — typing over an estimated cell promotes it back to
 * Manual, so an estimate decays into real data as the user works rather than
 * being marked as approximate forever.
 */
enum TrackingSource: int
{
    case Manual = 0;
    case Import = 1;
    case Estimate = 2;
    case Ledger = 3;

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Entered',
            self::Import => 'Imported',
            self::Estimate => 'Estimated',
            self::Ledger => 'From the ledger',
        };
    }
}
