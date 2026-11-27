<?php

namespace App\Enums;

enum ColorMode: string
{
    /** Follow the browser's prefers-color-scheme, and keep following it as it changes. */
    case System = 'system';

    case Light = 'light';

    case Dark = 'dark';

    public function label(): string
    {
        return match ($this) {
            self::System => 'Match my system',
            self::Light => 'Light',
            self::Dark => 'Dark',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::System => 'Switches with your operating system setting.',
            self::Light => 'Always use the light palette.',
            self::Dark => 'Always use the dark palette.',
        };
    }
}
