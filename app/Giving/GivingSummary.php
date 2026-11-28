<?php

namespace App\Giving;

/**
 * One year of giving, worked out: what each cause comes to over the year, and
 * how the total stands against the pool. Built only by GivingPlanCalculator;
 * the page, the autosave response and the fit-to-plan preview all read it, so
 * there is one statement of the arithmetic and nothing in Blade or JavaScript
 * recomputes a total.
 */
final class GivingSummary
{
    public const STATE_NO_PLAN = 'no-plan';

    public const STATE_EMPTY = 'empty';

    public const STATE_UNDER = 'under';

    public const STATE_FULL = 'full';

    public const STATE_OVER = 'over';

    /**
     * @param  array<int, array{annual: float, share: float|null}>  $rows  keyed by cause id
     * @param  array{fill: float, overage: float}  $bar  widths in percent, summing to 100 when over
     */
    public function __construct(
        public readonly ?float $pool,
        public readonly float $allocated,
        public readonly float $percentSum,
        public readonly array $rows,
        public readonly array $bar,
    ) {}

    public function hasPlan(): bool
    {
        return $this->pool !== null;
    }

    /**
     * Within half a dollar of the plan is *on* the plan. Every figure on these
     * pages is drawn in whole dollars, and a percentage row is stored to a
     * hundredth of a percent, so a split that lands on the plan to the dollar
     * can still be cents off it; calling that "over by $0" would be a lie in
     * both directions.
     */
    public const TOLERANCE = 0.5;

    public function unallocated(): float
    {
        return $this->gap(round(($this->pool ?? 0) - $this->allocated, 2));
    }

    public function over(): float
    {
        return $this->gap(round($this->allocated - ($this->pool ?? 0), 2));
    }

    private function gap(float $difference): float
    {
        return $this->pool === null || $difference < self::TOLERANCE ? 0.0 : $difference;
    }

    /** The allocated total as a share of the pool, for the bar's label. Null without a pool. */
    public function percentOfPool(): ?int
    {
        return $this->pool > 0 ? (int) round($this->allocated / $this->pool * 100) : null;
    }

    public function state(): string
    {
        return match (true) {
            $this->pool === null => self::STATE_NO_PLAN,
            $this->allocated <= 0 => self::STATE_EMPTY,
            $this->over() > 0 => self::STATE_OVER,
            $this->unallocated() > 0 => self::STATE_UNDER,
            default => self::STATE_FULL,
        };
    }

    /** True when the percentage rows alone already claim more than the whole pool. */
    public function percentagesExceedPool(): bool
    {
        return $this->percentSum > 100;
    }

    /** @return array{annual: float, share: float|null}|null */
    public function row(int $causeId): ?array
    {
        return $this->rows[$causeId] ?? null;
    }

    public function toArray(): array
    {
        return [
            'pool' => $this->pool,
            'allocated' => $this->allocated,
            'unallocated' => $this->unallocated(),
            'over' => $this->over(),
            'percent_of_pool' => $this->percentOfPool(),
            'percent_sum' => $this->percentSum,
            'percentages_exceed_pool' => $this->percentagesExceedPool(),
            'state' => $this->state(),
            'bar' => $this->bar,
            'rows' => $this->rows,
        ];
    }
}
