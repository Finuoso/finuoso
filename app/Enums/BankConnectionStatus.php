<?php

namespace App\Enums;

enum BankConnectionStatus: string
{
    /** Syncing on schedule. */
    case Active = 'active';
    /** Stopped until its owner acts: the credential was refused, or a ceiling was reached. */
    case NeedsAttention = 'needs_attention';
    /** Its owner disconnected it; kept so its rows' identities survive. */
    case Disconnected = 'disconnected';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::NeedsAttention => 'Needs attention',
            self::Disconnected => 'Disconnected',
        };
    }
}
