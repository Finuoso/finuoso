<?php

namespace App\Enums;

/**
 * How one bank feed stands, in the words the Accounts page's Status column uses.
 *
 * The values are on the wire (`bank.status` in `/api/v1/accounts`), so
 * ApiContractTest pins them.
 */
enum BankFeedStatus: string
{
    case Active = 'active';
    /** Its connection needs attention, so nothing arrives until its owner acts. */
    case Paused = 'paused';
    /** No ledger takes it. Never sent by the API, which asks from the ledger's side. */
    case NotLinked = 'not_linked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Paused => 'Paused',
            self::NotLinked => 'Not linked',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Paused => 'warning',
            self::NotLinked => 'secondary',
        };
    }
}
