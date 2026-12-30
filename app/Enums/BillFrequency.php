<?php

namespace App\Enums;

use Illuminate\Support\Carbon;

/**
 * How often a bill comes round, as its owner says it.
 *
 * Not ChargeCadence, which is what the ledger can *recognize* from the gaps
 * between charges and so leaves out the frequencies that read as habits. The
 * cases both have share their values.
 */
enum BillFrequency: string
{
    case Weekly = 'weekly';
    case Biweekly = 'biweekly';
    case Monthly = 'monthly';
    case Bimonthly = 'bimonthly';
    case Quarterly = 'quarterly';
    case Semiannual = 'semiannual';
    case Annual = 'annual';

    /** Reads after an amount: "$15.99 monthly". */
    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'weekly',
            self::Biweekly => 'every two weeks',
            self::Monthly => 'monthly',
            self::Bimonthly => 'every two months',
            self::Quarterly => 'every three months',
            self::Semiannual => 'twice a year',
            self::Annual => 'once a year',
        };
    }

    public function perYear(): int
    {
        return match ($this) {
            self::Weekly => 52,
            self::Biweekly => 26,
            self::Monthly => 12,
            self::Bimonthly => 6,
            self::Quarterly => 4,
            self::Semiannual => 2,
            self::Annual => 1,
        };
    }

    /** Days from one due date to the next, or null for a frequency counted in months. */
    public function days(): ?int
    {
        return match ($this) {
            self::Weekly => 7,
            self::Biweekly => 14,
            default => null,
        };
    }

    /** Months from one due date to the next, or null for a frequency counted in days. */
    public function months(): ?int
    {
        return $this->days() === null ? intdiv(12, $this->perYear()) : null;
    }

    /**
     * The due date $n periods after the anchor. Always counted from the anchor
     * and never from the date before, so a bill due on the 31st is due on
     * February 28 and then on March 31 again.
     */
    public function after(Carbon $anchor, int $n): Carbon
    {
        return $this->days() !== null
            ? $anchor->copy()->addDays($n * $this->days())
            : $anchor->copy()->addMonthsNoOverflow($n * $this->months());
    }
}
