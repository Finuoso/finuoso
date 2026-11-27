<?php

namespace App\Enums;

enum TransactionStatus: int
{
    case Pending = 0;
    case Uncleared = 1;
    case Cleared = 2;

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Uncleared => 'Uncleared',
            self::Cleared => 'Cleared',
        };
    }
}
