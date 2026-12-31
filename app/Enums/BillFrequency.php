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
    /** On two days of the month, which it takes a second day to know: BillSchedule. */
    case Semimonthly = 'semimonthly';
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
            self::Semimonthly => 'twice a month',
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
            self::Semimonthly => 24,
            self::Monthly => 12,
            self::Bimonthly => 6,
            self::Quarterly => 4,
            self::Semiannual => 2,
            self::Annual => 1,
        };
    }

    /**
     * Less often than monthly: a renewal, worth a reminder or setting money
     * aside for. Rent is neither.
     */
    public function isSeldom(): bool
    {
        return $this->perYear() < 12;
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

    /** Months from one due date to the next, or null where they are not a whole number apart. */
    public function months(): ?int
    {
        return $this->days() === null && $this !== self::Semimonthly ? intdiv(12, $this->perYear()) : null;
    }

    /**
     * The due date $n periods after the anchor, or before it when negative. Always counted from the anchor
     * and never from the date before, so a bill due on the 31st is due on
     * February 28 and then on March 31 again.
     *
     * Twice a month alternates between the anchor's day and $secondDay, and
     * reads a day on the last of its month as the last of every month: a
     * paycheck that landed on April 30 beside the 15th comes on May 31.
     */
    public function after(Carbon $anchor, int $n, ?int $secondDay = null): Carbon
    {
        if ($this === self::Semimonthly) {
            $first = self::dayOfMonth($anchor);
            $second = $secondDay ?? $first;
            $odd = $n % 2 !== 0;
            $month = $anchor->copy()->startOfMonth()->addMonths((int) floor($n / 2) + ($odd && $second < $first ? 1 : 0));

            return $month->day(min($odd ? $second : $first, $month->daysInMonth));
        }

        return $this->days() !== null
            ? $anchor->copy()->addDays($n * $this->days())
            : $anchor->copy()->addMonthsNoOverflow($n * $this->months());
    }

    /**
     * Whether two days of the month can fall on one date: the same day, or two
     * that a short month pulls back to its last (the 30th and the last day).
     */
    public static function daysCollide(Carbon $anchor, int $secondDay): bool
    {
        $first = self::dayOfMonth($anchor);

        return $first === $secondDay || min($first, $secondDay) >= 28;
    }

    /** A date's day of the month, with the last of any month read as 31. */
    private static function dayOfMonth(Carbon $date): int
    {
        return $date->isLastOfMonth() ? 31 : $date->day;
    }
}
