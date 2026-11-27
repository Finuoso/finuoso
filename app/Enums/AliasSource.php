<?php

namespace App\Enums;

/**
 * Which door a remembered mapping came in by. See the migration for why both
 * kinds live in one table.
 */
enum AliasSource: string
{
    /** A category name written in an import file. */
    case File = 'file';

    /**
     * One of the labels the bundled merchant table answers in.
     *
     * Was `Taxonomy = 'taxonomy'` until 2026-09, renamed with MerchantLabel
     * because neither the enum nor the settings card should imply a published
     * standard. The backing value moved with it, so the rename carries a data
     * migration rather than leaving the column and the code disagreeing.
     */
    case Merchant = 'merchant';

    public function label(): string
    {
        return match ($this) {
            self::File => 'From a file',
            self::Merchant => 'Merchant category',
        };
    }
}
