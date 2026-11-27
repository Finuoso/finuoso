<?php

namespace App\Enums;

/**
 * How often a repeating charge comes round, as read off the ledger.
 *
 * A cadence is decided by the **median gap** between a merchant's charge
 * dates, which is what lets one late or doubled charge leave the reading
 * alone. The bands are what each cadence *is* rather than tuning, so they live
 * here; how far back the ledger is read is the tunable, and that is in
 * `config('finuoso.recurring_charges')`.
 *
 * Deliberately three cases. Weekly and fortnightly charges exist, but a
 * merchant visited every few days is a habit (groceries, coffee), not a
 * commitment, and those are exactly the lines a budget item cannot describe.
 */
enum ChargeCadence: string
{
    case Monthly = 'monthly';

    case Quarterly = 'quarterly';

    case Annual = 'annual';

    /** The cadence a run of charges shows, or null when it shows none. */
    public static function fromCharges(int $count, float $medianGapDays): ?self
    {
        foreach (self::cases() as $cadence) {
            [$min, $max] = $cadence->gapBand();

            if ($count >= $cadence->minimumCharges() && $medianGapDays >= $min && $medianGapDays <= $max) {
                return $cadence;
            }
        }

        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'monthly',
            self::Quarterly => 'every three months',
            self::Annual => 'once a year',
        };
    }

    public function perYear(): int
    {
        return match ($this) {
            self::Monthly => 12,
            self::Quarterly => 4,
            self::Annual => 1,
        };
    }

    /**
     * How many charges it takes to call it. Two charges a month apart are a
     * coincidence; two a year apart are the only evidence an annual bill can
     * ever offer inside the window.
     */
    public function minimumCharges(): int
    {
        return $this === self::Annual ? 2 : 3;
    }

    /**
     * The median gap, in days, that reads as this cadence.
     *
     * @return array{0: int, 1: int}
     */
    public function gapBand(): array
    {
        return match ($this) {
            self::Monthly => [26, 35],
            self::Quarterly => [80, 100],
            self::Annual => [335, 395],
        };
    }

    /**
     * How long after the last charge the next one can be missing before the
     * reading says "none since" — two missed monthly charges, not one, since a
     * billing date that slides across a month end is not news.
     */
    public function graceDays(): int
    {
        return match ($this) {
            self::Monthly => 62,
            self::Quarterly => 150,
            self::Annual => 425,
        };
    }
}
