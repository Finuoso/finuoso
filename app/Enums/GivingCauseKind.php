<?php

namespace App\Enums;

/**
 * What kind of recipient a giving cause is. It groups the causes list and is the
 * hook a later year-end tax summary hangs on (a gift to a person is never
 * deductible), so it is a fact about the recipient, not a ranking of it.
 */
enum GivingCauseKind: string
{
    case Worship = 'worship';
    case Charity = 'charity';
    case Person = 'person';
    case Cause = 'cause';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Worship => 'Place of worship',
            self::Charity => 'Charity or nonprofit',
            self::Person => 'A person',
            self::Cause => 'A cause or campaign',
            self::Other => 'Other',
        };
    }
}
