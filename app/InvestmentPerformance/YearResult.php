<?php

namespace App\InvestmentPerformance;

/**
 * One account's calendar year, read off its months.
 *
 * - `timeWeighted` chains the months: (1 + r₁)(1 + r₂)… − 1. It is the headline,
 *   because it measures the investments and not the timing of the deposits
 *   (the chained-return rule).
 * - `onTotals` is the year read in one step from its totals,
 *   (end + withdrawals) ÷ (start + contributions) − 1, the figure a spreadsheet
 *   with one row per year gives. It is shown beside the headline, never instead.
 *   Money moved outside the balances it runs between is left out, so it can
 *   differ from the same sum over `contributions` and `withdrawals`.
 * - `cumulative` is month number => the chained return up to that month, null
 *   for a month with nothing in it.
 */
final readonly class YearResult
{
    /**
     * @param  array<int, MonthResult>  $months  month number => result
     * @param  array<int, float|null>  $cumulative  month number => chained return so far
     */
    public function __construct(
        public int $year,
        public array $months,
        public ?float $start,
        public float $contributions,
        public float $fees,
        public float $withdrawals,
        public ?float $end,
        public ?float $gain,
        public ?float $timeWeighted,
        public ?float $onTotals,
        public array $cumulative,
    ) {}

    public function isEmpty(): bool
    {
        return $this->months === [];
    }
}
