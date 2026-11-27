<?php

namespace App\Enums;

enum TransactionSource: int
{
    case Manual = 0;
    case Import = 1;
    case Sync = 2;

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::Import => 'Import',
            self::Sync => 'Sync',
        };
    }
}
