<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * Byte figures as a person reads them.
 *
 * Its own class rather than a method on LimitWatch because three unrelated
 * callers need it — the limit bars, the per-table size list, and the emailed
 * digest, which renders no HTML at all — and the alternative was the same
 * match block copied three times.
 *
 * Binary units (1024), because every figure this formats comes from either
 * MySQL's information_schema or a SQLite page count, both of which are binary.
 */
final class Bytes
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    public static function human(float $bytes): string
    {
        $bytes = max(0.0, $bytes);
        $unit = 0;

        while ($bytes >= 1024 && $unit < count(self::UNITS) - 1) {
            $bytes /= 1024;
            $unit++;
        }

        // Whole bytes and kilobytes read as noise with decimals; anything
        // larger is a figure someone compares against another figure.
        $precision = $unit <= 1 ? 0 : 1;

        return Number::format($bytes, maxPrecision: $precision).' '.self::UNITS[$unit];
    }

    /**
     * Parse MySQL's size-with-suffix variable values ("256M", "1G", "134217728"),
     * which SHOW VARIABLES returns as strings in whichever form was configured.
     */
    public static function parse(string $value): float
    {
        $value = trim($value);

        if ($value === '') {
            return 0.0;
        }

        $multiplier = match (strtoupper(substr($value, -1))) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            'T' => 1024 ** 4,
            default => 1,
        };

        return (float) $value * $multiplier;
    }
}
