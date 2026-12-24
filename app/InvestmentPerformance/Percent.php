<?php

namespace App\InvestmentPerformance;

/** How the tool writes a return: a signed percentage to two places, or a dash when there is none. */
final class Percent
{
    public static function format(?float $fraction, int $places = 2): string
    {
        if ($fraction === null) {
            return "\u{2014}";
        }

        $value = round($fraction * 100, $places);
        $sign = $value > 0 ? '+' : ($value < 0 ? "\u{2212}" : '');

        return $sign.number_format(abs($value), $places).'%';
    }
}
