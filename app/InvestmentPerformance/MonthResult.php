<?php

namespace App\InvestmentPerformance;

/**
 * One account's month with its starting balance resolved (the carried-balance
 * rule) and its return worked out. `return` is a fraction (0.0123 is 1.23%), and
 * null when the month has no ending balance or nothing was invested in it.
 */
final readonly class MonthResult
{
    public function __construct(
        public int $year,
        public int $month,
        public float $start,
        public bool $startTyped,
        public float $contributions,
        public float $fees,
        public float $withdrawals,
        public ?float $end,
        public ?float $gain,
        public ?float $return,
    ) {}

    /**
     * What the next month starts from (the carried-balance rule): the ending
     * balance, or, when there is none, the start moved by the money put in and
     * taken out. Without that, the next month would count a deposit as growth.
     */
    public function carried(): float
    {
        return $this->end ?? round($this->start + $this->contributions - $this->withdrawals, 2);
    }

    public function key(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }
}
