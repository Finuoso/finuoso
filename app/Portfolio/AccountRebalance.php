<?php

namespace App\Portfolio;

/**
 * One account's rebalancing worksheet, worked out.
 *
 * - `sleeves` is sleeve label => ['value', 'actual', 'target'], in the order
 *   the holdings first name them, sell-list holdings left out.
 * - `cashTarget` is whatever the holdings' targets leave of 100%.
 * - `cashAfter` is the cash once every suggested trade is made; below zero, the
 *   buys need more than the cash and the sales provide.
 */
final readonly class AccountRebalance
{
    /**
     * @param  list<HoldingLine>  $lines
     * @param  array<string, array{value: float, actual: float, target: float}>  $sleeves
     */
    public function __construct(
        public float $total,
        public float $invested,
        public float $cash,
        public float $cashActual,
        public float $cashTarget,
        public float $threshold,
        public array $lines,
        public array $sleeves,
        public float $buys,
        public float $sells,
        public float $cashAfter,
        public float $targetsTotal,
        public float $stocks,
        public float $bondsAndCash,
    ) {}

    /** @return list<HoldingLine> */
    public function trades(): array
    {
        return array_values(array_filter($this->lines, fn (HoldingLine $l) => $l->trade));
    }

    /** @return list<HoldingLine> */
    public function sellList(): array
    {
        return array_values(array_filter($this->lines, fn (HoldingLine $l) => $l->selling));
    }

    public function overTarget(): bool
    {
        return $this->targetsTotal > 1.0 + 1e-9;
    }
}
