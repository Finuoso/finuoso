<?php

namespace App\Support\Qif;

/**
 * One QIF transaction, in the terms the format actually has.
 *
 * A value object rather than the positional array CsvWriter takes, because QIF
 * fields are named and optional — a positional row would be nine slots, most of
 * them null, with nothing saying which is which.
 */
final class QifRecord
{
    /**
     * @param  string  $date    Y-m-d; the writer renders QIF's own MM/DD/YYYY
     * @param  string  $amount  Money::plain() form — signed, dot, no grouping
     * @param  ?string  $category  `Group:Name`, omitted when the record is split
     * @param  ?string  $transfer  peer account name; written as L[Name] and
     *                             mutually exclusive with $category
     * @param  list<QifSplit>  $splits
     */
    public function __construct(
        public readonly string $date,
        public readonly string $amount,
        public readonly string $payee = '',
        public readonly ?string $memo = null,
        public readonly bool $cleared = false,
        public readonly ?string $category = null,
        public readonly ?string $transfer = null,
        public readonly array $splits = [],
    ) {}
}
