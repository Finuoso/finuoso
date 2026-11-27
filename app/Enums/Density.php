<?php

namespace App\Enums;

enum Density: string
{
    case Comfortable = 'comfortable';

    case Compact = 'compact';

    public function label(): string
    {
        return match ($this) {
            self::Comfortable => 'Comfortable',
            self::Compact => 'Compact',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Comfortable => 'The default spacing.',
            self::Compact => 'Tighter cards, tables and grids, so more fits above the fold.',
        };
    }
}
