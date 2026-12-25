<?php

namespace App\Portfolio;

/**
 * One holding on the rebalancing worksheet. Shares of the account (`actual`,
 * `target`, `drift`) are fractions of the account's total, cash included.
 * `tradeAmount` and `tradeShares` are signed: positive buys, negative sells.
 * `wholeShares` is the trade rounded toward zero, what an order can be placed for.
 * A sell-list holding is sold in full, so print its `shares` instead.
 */
final readonly class HoldingLine
{
    public function __construct(
        public int|string|null $id,
        public string $sleeve,
        public string $assetClass,
        public ?string $symbol,
        public string $name,
        public float $shares,
        public float $price,
        public float $value,
        public float $actual,
        public float $target,
        public float $drift,
        public bool $selling,
        public bool $trade,
        public float $tradeAmount,
        public float $tradeShares,
        public int $wholeShares,
        public ?float $gain,
        public ?float $gainPct,
    ) {}

    public function label(): string
    {
        return $this->symbol ?: $this->name;
    }
}
