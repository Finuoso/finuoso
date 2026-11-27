<?php

namespace App\Services;

use App\Support\LedgerFilter;
use Illuminate\Http\Request;

/**
 * The three shape toggles on the ledger Export modal. Not a field picker — every
 * export carries the same facts; these decide what a *row* means.
 */
final class LedgerExportOptions
{
    public function __construct(
        public readonly bool $splitRows = true,
        public readonly bool $debitCredit = false,
        public readonly bool $balance = false,
    ) {}

    /**
     * The running balance is resolved to **false** whenever the filter narrows
     * the set, here rather than in the view, so a hand-built URL cannot get a
     * column the page would refuse to draw. A filtered export has holes in it,
     * and a running total over a set with holes is arithmetic about nothing —
     * the same reason LedgerController computes no balances when $filtered.
     */
    public static function fromRequest(Request $request, LedgerFilter $filter): self
    {
        return new self(
            splitRows: $request->boolean('splits', true),
            debitCredit: $request->boolean('debit_credit'),
            balance: $request->boolean('balance') && ! $filter->isActive(),
        );
    }

    /** @return list<string> */
    public function header(): array
    {
        return array_merge(
            ['Date', 'Payee', 'Category', 'Memo'],
            $this->debitCredit ? ['Debit', 'Credit'] : ['Amount'],
            ['Status', 'Transfer'],
            $this->balance ? ['Balance'] : [],
        );
    }
}
