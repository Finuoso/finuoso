<?php

namespace App\Enums;

/** Where most of someone's income comes from. See docs/situation-rules.md. */
enum Employment: string
{
    case Employed = 'employed';
    case SelfEmployed = 'self_employed';
    case NotWorking = 'not_working';
    case Retired = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::Employed => 'I work for an employer',
            self::SelfEmployed => 'I work for myself',
            self::NotWorking => 'I am not working right now',
            self::Retired => 'I am retired',
        };
    }

    /** Whether there is an employer who could match what goes into a retirement account. */
    public function hasEmployer(): bool
    {
        return $this === self::Employed;
    }
}
