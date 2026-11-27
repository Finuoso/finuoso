<?php

namespace App\Enums;

/**
 * Which flexible spending account a plan's employer offers beside it. A
 * general-purpose FSA pays any qualified medical cost and so cannot sit beside
 * an HSA; a limited-purpose FSA pays dental and vision only, which is exactly
 * what lets it.
 */
enum FsaKind: string
{
    case None = 'none';
    case General = 'general';
    case Limited = 'limited';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::General => 'Healthcare FSA',
            self::Limited => 'Limited-purpose FSA (dental and vision)',
        };
    }
}
