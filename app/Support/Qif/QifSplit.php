<?php

namespace App\Support\Qif;

/** One S/E/$ triple inside a QifRecord. */
final class QifSplit
{
    public function __construct(
        public readonly string $amount,
        public readonly ?string $category = null,
        public readonly ?string $memo = null,
    ) {}
}
