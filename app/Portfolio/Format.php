<?php

namespace App\Portfolio;

/** How the portfolio pages write a share of an account, a drift and a share count. */
final class Format
{
    /** 0.355 → "35.50%". */
    public static function pct(?float $fraction, int $places = 2): string
    {
        return $fraction === null ? "\u{2014}" : number_format($fraction * 100, $places).'%';
    }

    /** A change, signed: 0.2 → "+20.00%". */
    public static function signedPct(float $fraction): string
    {
        $value = round($fraction * 100, 2);
        $sign = $value > 0 ? '+' : ($value < 0 ? "\u{2212}" : '');

        return $sign.number_format(abs($value), 2).'%';
    }

    /** A drift in percentage points, signed: 0.012 → "+1.20 pts". */
    public static function points(float $fraction): string
    {
        $value = round($fraction * 100, 2);
        $sign = $value > 0 ? '+' : ($value < 0 ? "\u{2212}" : '');

        return $sign.number_format(abs($value), 2).' pts';
    }

    /** Shares to at most three places, trailing zeros dropped: 12.500 → "12.5". */
    public static function shares(float $shares): string
    {
        $text = number_format($shares, 3);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** A typed percentage for an input's value: 36.4000 → "36.4". */
    public static function input(float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $text = number_format((float) $value, 4, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }
}
