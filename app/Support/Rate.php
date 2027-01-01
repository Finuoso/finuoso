<?php

namespace App\Support;

/** A stored rate as a page prints it: 8%, 22.9%, never 8.0000%. */
final class Rate
{
    public static function plain(float $rate, int $decimals = 2): string
    {
        return rtrim(rtrim(number_format($rate, $decimals, '.', ''), '0'), '.').'%';
    }
}
