<?php

namespace App\Enums;

/**
 * What a plan's premium figures are stated per — the unit its five premium
 * boxes were typed in. Employers publish either one: an enrollment packet
 * shows the deduction per paycheck, a benefits cost sheet often per month.
 * Stored beside the figures rather than converted on save, so the form shows
 * what was typed and a monthly figure stays exact (12 × $500, never
 * 26 × $230.77) whatever the comparison's pay frequency says.
 */
enum HealthPremiumPeriod: string
{
    case Paycheck = 'paycheck';
    case Month = 'month';

    public function label(): string
    {
        return match ($this) {
            self::Paycheck => 'Per paycheck',
            self::Month => 'Per month',
        };
    }

    /** The phrase a label carries: "Premium per month". */
    public function phrase(): string
    {
        return match ($this) {
            self::Paycheck => 'per paycheck',
            self::Month => 'per month',
        };
    }

    /** How many of these periods a year holds; only a paycheck asks the comparison. */
    public function perYear(PayFrequency $payFrequency): int
    {
        return match ($this) {
            self::Paycheck => $payFrequency->value,
            self::Month => 12,
        };
    }
}
