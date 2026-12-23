<?php

namespace App\Enums;

/** How someone files their US federal income tax return. See docs/situation-rules.md. */
enum FilingStatus: string
{
    case Single = 'single';
    case MarriedJoint = 'married_joint';
    case MarriedSeparate = 'married_separate';
    case HeadOfHousehold = 'head_of_household';
    case SurvivingSpouse = 'surviving_spouse';

    public function label(): string
    {
        return match ($this) {
            self::Single => 'Single',
            self::MarriedJoint => 'Married, filing jointly',
            self::MarriedSeparate => 'Married, filing separately',
            self::HeadOfHousehold => 'Head of household',
            self::SurvivingSpouse => 'Qualifying surviving spouse',
        };
    }

    /**
     * Whether two people share one return. A qualifying surviving spouse uses the
     * joint brackets but files alone, so a limit set per joint return is not theirs.
     */
    public function isJoint(): bool
    {
        return $this === self::MarriedJoint;
    }

    public function isMarried(): bool
    {
        return $this === self::MarriedJoint || $this === self::MarriedSeparate;
    }
}
