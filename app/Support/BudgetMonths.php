<?php

namespace App\Support;

/**
 * What each line of one year's budget is in each month (the budget-by-month rule
 * in docs/budget-planner-rules.md): the amounts with a known date in the month
 * they fall, and the rest of the line's figure spread evenly. The twelve months
 * always come to the year's figure.
 *
 * A line with nothing dated, or with the same amount dated in every month, is a
 * twelfth a month.
 */
final readonly class BudgetMonths
{
    /**
     * @param  array<int, float>  $annual  category id => the year's figure
     * @param  array<int, array<int, float>>  $shapes  category id => [1..12 => amount], uneven lines only
     */
    private function __construct(private array $annual, private array $shapes) {}

    /** @param  iterable<int, float|string>  $annual  category id => the year's figure */
    public static function even(iterable $annual): self
    {
        return self::dated($annual, []);
    }

    /**
     * @param  iterable<int, float|string>  $annual  category id => the year's figure
     * @param  array<int, array<int, float>>  $dated  category id => [month => amount due in it]
     */
    public static function dated(iterable $annual, array $dated): self
    {
        $figures = [];
        $shapes = [];

        foreach ($annual as $id => $amount) {
            $figures[$id] = (float) $amount;

            if ($figures[$id] > 0 && ($shape = self::shape($figures[$id], $dated[$id] ?? [])) !== null) {
                $shapes[$id] = $shape;
            }
        }

        return new self($figures, $shapes);
    }

    /**
     * Null when the dates leave every month alike. Dates that come to more than
     * the budget share it out between their months, since the figure the reader
     * wrote is the budget and a bill is not.
     *
     * @param  array<int, float>  $dated
     * @return array<int, float>|null
     */
    private static function shape(float $annual, array $dated): ?array
    {
        $dated = array_replace(array_fill(1, 12, 0.0), $dated);
        $total = array_sum($dated);

        if (self::isEven($dated)) {
            return null;
        }

        $scale = min(1.0, $annual / $total);
        $rest = max(0.0, $annual - $total) / 12;

        return array_map(fn (float $amount) => $amount * $scale + $rest, $dated);
    }

    /** @param  array<int, float>  $months */
    public static function isEven(array $months): bool
    {
        return max($months) - min($months) < 0.005;
    }

    public function annual(int $id): float
    {
        return $this->annual[$id] ?? 0.0;
    }

    /** Whether some of its months are given more than others. */
    public function isUneven(int $id): bool
    {
        return isset($this->shapes[$id]);
    }

    public function month(int $id, int $month): float
    {
        return $this->shapes[$id][$month] ?? $this->annual($id) / 12;
    }

    /** @param  array<int, int>  $months */
    public function over(int $id, array $months): float
    {
        if (! $this->isUneven($id)) {
            return $this->annual($id) * count($months) / 12;
        }

        return array_sum(array_intersect_key($this->shapes[$id], array_flip($months)));
    }

    /**
     * Several lines as one, month by month.
     *
     * @param  iterable<int, int>  $ids
     * @return array<int, float> 1..12 => amount
     */
    public function total(iterable $ids): array
    {
        $months = array_fill(1, 12, 0.0);

        foreach ($ids as $id) {
            foreach ($months as $month => $sum) {
                $months[$month] = $sum + $this->month($id, $month);
            }
        }

        return $months;
    }

    /**
     * The twelve months in whole cents, the last one with anything in it taking
     * the remainder, so they add up to the figure on the planner.
     *
     * @return array<int, float> 1..12 => amount
     */
    public function cents(int $id): array
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months[$month] = round($this->month($id, $month), 2);
        }

        $last = array_key_last(array_filter($months)) ?? 12;
        $months[$last] = round($months[$last] + $this->annual($id) - array_sum($months), 2);

        return $months;
    }
}
