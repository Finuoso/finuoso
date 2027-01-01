<?php

namespace App\Enums;

use App\Support\Rate;

/**
 * Which debts get the money past the required payments: the extra, and each
 * finished debt's payment. One choice over the two stored columns (`rollover`
 * and `min_cascade_apr`), so the pair's four combinations read as three.
 *
 * The columns stay the storage because the engine reads them and a plan's own
 * line is carried in them; of() and columns() are the only translation. See
 * the finished-payments rule in docs/debt-rules.md.
 */
enum RolloverScope: string
{
    case All = 'all';
    case HighInterest = 'high';
    case None = 'none';

    public static function of(bool $rollover, float $gate): self
    {
        return match (true) {
            ! $rollover => self::None,
            $gate > 0 => self::HighInterest,
            default => self::All,
        };
    }

    /** @return array{rollover: bool, min_cascade_apr: float} what to store, given the reader's rate */
    public function columns(float $highRate): array
    {
        return [
            'rollover' => $this !== self::None,
            'min_cascade_apr' => $this === self::HighInterest ? $highRate : 0.0,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::All => 'Every debt',
            self::HighInterest => 'High-interest debts only',
            self::None => "Don't roll",
        };
    }

    /** The label with the rate that makes it mean something, where there is no rate field beside it. */
    public function labelAt(float $rate): string
    {
        return $this === self::HighInterest
            ? $this->label().' ('.Rate::plain($rate).' and up)'
            : $this->label();
    }

    public function description(float $rate): string
    {
        return match ($this) {
            self::All => 'Extra money and finished payments go to the next debt, highest rate first, until everything is paid off.',
            self::HighInterest => 'Extra money and finished payments only go to debts at '.Rate::plain($rate)
                .' or more. Cheaper debts get their regular payment, and the rest is yours to save.',
            self::None => 'Extra money still goes to the highest rate first. A finished payment stops, and is yours to save.',
        };
    }
}
