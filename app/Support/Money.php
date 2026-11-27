<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * The plain-string form of a money value: two decimal places, a dot, no
 * thousands separator, no currency symbol. What goes into a data attribute, a
 * CSV cell, or a JSON payload — never what a page prints, which is the
 * money Blade component over Number::currency().
 *
 * It exists because the tracking worksheet compares two producers' figures **as
 * strings**: tracking/partials/_grid.blade.php decides a cell's ledger-variance
 * hint by `$stored !== $actual`, where one side is a tracking entry and the
 * other a TransactionSummaryService rollup. number_format() alone is not enough
 * for that once credits are in play — it renders -0.004 as "-0.00" while the
 * same value round-tripped through the database comes back "0.00", and those
 * two strings would paint a dashed variance border, compose a hint, and flicker
 * the credit tint on a cell holding nothing. Rounding first and adding 0.0
 * folds -0.0 away, the PHP mirror of round2()'s `|| 0` in tracking-totals.js.
 */
final class Money
{
    /** The abbreviation steps, smallest first; index is the power of a thousand. */
    private const UNITS = ['', 'K', 'M', 'B', 'T'];

    /**
     * A figure abbreviated to fit a badge in a narrow dashboard widget:
     * "$950", "$1.2K", "$278K", "$1.2M". One decimal only while the leading
     * part is a single digit, where the decimal is still a large share of the
     * figure; past that it is noise at a glance. Rounded *before* the unit is
     * chosen, so 999,950 reads "$1M" rather than "$1,000K".
     *
     * The symbol and its placement come from Number::currency() rather than a
     * literal "$", by formatting a sentinel digit and swapping the abbreviation
     * in for it — the currency and locale stay one setting app-wide.
     */
    public static function compact(float|int|string|null $amount): string
    {
        $value = abs(round((float) $amount));
        $unit = 0;

        while ($value >= 1000 && $unit < count(self::UNITS) - 1) {
            $value /= 1000;
            $unit++;
            $precision = $value < 10 ? 1 : 0;
            $value = round($value, $precision);
        }

        $digits = Number::format($value, maxPrecision: $unit > 0 && $value < 10 ? 1 : 0).self::UNITS[$unit];
        $formatted = preg_replace('/9/', $digits, Number::currency(9, precision: 0), 1);

        return ((float) $amount <= -0.5 ? '-' : '').$formatted;
    }

    public static function plain(float|int|string|null $amount): string
    {
        return number_format(round((float) $amount, 2) + 0.0, 2, '.', '');
    }
}
