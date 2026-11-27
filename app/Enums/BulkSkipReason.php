<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * Why a selected row could not take the bulk action asked of it.
 *
 * A bulk edit never refuses wholesale and never quietly does less than it was
 * asked (see BulkEditResult): the rows that cannot take an action are counted
 * under one of these and named back to the reader. This enum owns only the
 * *copy* — which rows a reason covers is the action's business, since the same
 * word means different rows for different actions. A transfer is un-renameable
 * on both legs but un-categorizable only on the inflow one, and splitting that
 * into two cases would name the same fact twice. See BulkAction::skips().
 */
enum BulkSkipReason: string
{
    case Transfer = 'transfer';
    case Split = 'split';

    /**
     * "2 transfers", "1 split" — the fragment BulkEditResult joins into its
     * sentence. Pluralized here rather than at the call site so the whole
     * vocabulary of a skip lives in one file and BulkActionTest can pin it.
     */
    public function label(int $count): string
    {
        return $count.' '.Str::plural(match ($this) {
            self::Transfer => 'transfer',
            self::Split => 'split',
        }, $count);
    }
}
