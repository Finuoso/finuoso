<?php

namespace App\Enums;

use App\Support\TwiceAMonth;
use Illuminate\Support\Carbon;

/**
 * How often a repeating charge comes round, as read off the ledger.
 *
 * A cadence is decided by the **median gap** between a merchant's charge
 * dates, which is what lets one late or doubled charge leave the reading
 * alone. The bands are what each cadence *is* rather than tuning, so they live
 * here; how far back the ledger is read is the tunable, and that is in
 * `config('finuoso.recurring_charges')`.
 *
 * **The short ones, and twice a year, need the amount to hold as well.** A shop
 * visited every week is a habit and not a commitment, and two visits half a year
 * apart are a coincidence. What a cleaner or an insurer takes barely moves.
 */
enum ChargeCadence: string
{
    case Weekly = 'weekly';

    case Biweekly = 'biweekly';

    case Semimonthly = 'semimonthly';

    case Monthly = 'monthly';

    case Quarterly = 'quarterly';

    case Semiannual = 'semiannual';

    case Annual = 'annual';

    /** The share of the charges, and of the gaps, that have to hold. */
    private const HOLDS = 0.8;

    /** How far pay may move and still be one paycheck: hours and overtime. */
    private const PAY_MOVES = 0.5;

    /**
     * The cadence a run of charges shows, or null when it shows none.
     *
     * @param  list<Carbon>  $dates  oldest first, one per day
     * @param  list<float>  $amounts  in the same order
     */
    public static function read(array $dates, array $amounts, bool $pay = false): ?self
    {
        if (count($dates) < 2) {
            return null;
        }

        $gaps = [];
        for ($i = 1; $i < count($dates); $i++) {
            $gaps[] = (float) round($dates[$i - 1]->diffInDays($dates[$i]));
        }
        $median = ChargeStat::Median->of($gaps);

        foreach (self::cases() as $cadence) {
            [$min, $max] = $cadence->gapBand();

            if (count($dates) >= $cadence->minimumCharges() && $median >= $min && $median <= $max
                && $cadence->holds($dates, $gaps, $amounts, $pay)) {
                return $cadence;
            }
        }

        return null;
    }

    /**
     * What a cadence asks beyond its gap.
     *
     * @param  list<Carbon>  $dates
     * @param  list<float>  $gaps
     * @param  list<float>  $amounts
     */
    private function holds(array $dates, array $gaps, array $amounts, bool $pay): bool
    {
        $allowed = $this->mayMove();
        if ($allowed === null) {
            return true;
        }

        $typical = ChargeStat::Median->of($amounts);
        if (self::share($amounts, fn (float $amount) => abs($amount - $typical) <= ($pay ? self::PAY_MOVES : $allowed) * $typical) < self::HOLDS) {
            return false;
        }

        [$min, $max] = $this->gapBand();

        return match ($this) {
            self::Semiannual => true,
            // Its gaps overlap the one below. Every two weeks keeps to a
            // weekday, and twice a month keeps to two days of the month.
            self::Biweekly => self::share($gaps, fn (float $gap) => $gap >= $min && $gap <= $max) >= self::HOLDS
                && self::share($dates, fn (Carbon $date) => $date->dayOfWeek === self::usualWeekday($dates)) >= self::HOLDS,
            self::Semimonthly => TwiceAMonth::days($dates) !== null,
            default => self::share($gaps, fn (float $gap) => $gap >= $min && $gap <= $max) >= self::HOLDS,
        };
    }

    public function label(): string
    {
        return BillFrequency::from($this->value)->label();
    }

    public function perYear(): int
    {
        return BillFrequency::from($this->value)->perYear();
    }

    /** Whether anybody is paid this often. */
    public function isPayday(): bool
    {
        return $this->perYear() >= 12;
    }

    /**
     * How many charges it takes to call it. Two charges a month apart are a
     * coincidence; two a year apart are the only evidence an annual bill can
     * ever offer inside the window.
     */
    public function minimumCharges(): int
    {
        return match ($this) {
            self::Weekly => 6,
            self::Biweekly, self::Semimonthly => 4,
            self::Monthly, self::Quarterly => 3,
            self::Semiannual, self::Annual => 2,
        };
    }

    /**
     * The median gap, in days, that reads as this cadence.
     *
     * @return array{0: int, 1: int}
     */
    public function gapBand(): array
    {
        return match ($this) {
            self::Weekly => [6, 8],
            self::Biweekly => [13, 15],
            self::Semimonthly => [13, 18],
            self::Monthly => [26, 35],
            self::Quarterly => [80, 100],
            self::Semiannual => [170, 195],
            self::Annual => [335, 395],
        };
    }

    /** How far from the usual an amount may be, as a share of it, or null where it is not asked. */
    private function mayMove(): ?float
    {
        return match ($this) {
            self::Weekly, self::Biweekly, self::Semimonthly => 0.05,
            self::Semiannual => 0.25,
            default => null,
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
            self::Weekly => 16,
            self::Biweekly => 32,
            self::Semimonthly => 36,
            self::Monthly => 62,
            self::Quarterly => 150,
            self::Semiannual => 230,
            self::Annual => 425,
        };
    }

    /** @param  list<Carbon>  $dates */
    private static function usualWeekday(array $dates): int
    {
        $counts = array_count_values(array_map(fn (Carbon $date) => $date->dayOfWeek, $dates));
        arsort($counts);

        return (int) array_key_first($counts);
    }

    /** @param  array<mixed>  $all */
    private static function share(array $all, callable $holds): float
    {
        return count(array_filter($all, $holds)) / count($all);
    }
}
