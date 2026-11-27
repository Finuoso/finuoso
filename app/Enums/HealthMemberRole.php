<?php

namespace App\Enums;

/**
 * Whether a person in a health comparison is an adult or a child. The coverage
 * tier a plan charges for is read from it (employee + spouse is a different
 * premium from employee + children), and only an adult can be the employee a
 * plan is offered through. See the tier rule in docs/health-insurance-rules.md.
 */
enum HealthMemberRole: string
{
    case Adult = 'adult';
    case Child = 'child';

    public function label(): string
    {
        return match ($this) {
            self::Adult => 'Adult',
            self::Child => 'Child',
        };
    }
}
