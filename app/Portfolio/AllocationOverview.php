<?php

namespace App\Portfolio;

/**
 * Every account's stock and bond-and-cash split. `groups` is group label ('' for
 * accounts with none) => ['stocks', 'total', 'accounts']. `gap` is target − actual
 * in fraction terms, and `stocksToMove` is the dollars of stocks to buy (positive)
 * or sell (negative) across everything to reach the target.
 */
final readonly class AllocationOverview
{
    /** @param  array<string, array{stocks: float, total: float, accounts: list<array{name: string, group: string|null, rebalance: AccountRebalance}>}>  $groups */
    public function __construct(
        public array $groups,
        public float $stocks,
        public float $total,
        public ?float $actual,
        public ?float $target,
        public ?float $gap,
        public ?float $stocksToMove,
    ) {}

    public function hasGroups(): bool
    {
        return count($this->groups) > 1 || array_key_first($this->groups) !== '';
    }
}
