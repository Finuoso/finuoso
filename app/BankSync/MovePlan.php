<?php

namespace App\BankSync;

/**
 * Which of a feed's already-written ledger rows could travel with it to
 * another ledger, and why the rest cannot. Computed once, then both shown (the
 * confirm's counts) and obeyed (the move), so the figures a reader confirms are
 * the rows that move. See the feed-change rule in docs/bank-sync-rules.md.
 */
final readonly class MovePlan
{
    /**
     * @param  list<int>  $ids  ledger transactions that would move
     * @param  float  $sum  their signed total
     * @param  int  $written  every row this feed has written into the ledger it leaves
     * @param  int  $transfers  left behind: transfers whose other side is already in the target
     * @param  int  $duplicates  left behind: the target already holds them, or something that looks like them
     */
    public function __construct(
        public array $ids = [],
        public float $sum = 0.0,
        public int $written = 0,
        public int $transfers = 0,
        public int $duplicates = 0,
    ) {}

    public function movable(): int
    {
        return count($this->ids);
    }
}
