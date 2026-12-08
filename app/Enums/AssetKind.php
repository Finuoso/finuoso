<?php

namespace App\Enums;

/**
 * What an asset is. It picks the wording a loan is offered in ("the home this
 * mortgage pays for") and nothing else: no kind carries a growth or
 * depreciation rate, because any such figure would be an invented number
 * standing in for the reader's own (see the asset rule in docs/asset-rules.md).
 */
enum AssetKind: string
{
    case Home = 'home';
    case Vehicle = 'vehicle';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Home => 'Home or property',
            self::Vehicle => 'Vehicle',
            self::Other => 'Something else',
        };
    }
}
