<?php

namespace App\Enums;

/**
 * Which transaction field a category rule's pattern is matched against.
 */
enum RuleMatchField: string
{
    case Payee = 'payee';
    case Memo = 'memo';
    case Either = 'either';

    public function label(): string
    {
        return match ($this) {
            self::Payee => 'Payee',
            self::Memo => 'Memo',
            self::Either => 'Payee or memo',
        };
    }
}
