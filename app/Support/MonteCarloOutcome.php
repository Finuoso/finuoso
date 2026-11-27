<?php

namespace App\Support;

/**
 * What a Monte Carlo run of one course found.
 *
 * **A percentile series is not a path.** `p10[$k]` is the tenth-percentile
 * balance in year `$k` taken on its own, across every simulated future; no
 * single simulation traces that line from end to end, and the run that was worst
 * in year 10 is usually not the run that was worst in year 30. This is the
 * ordinary fan-chart convention and it is the right one — the reader wants to
 * know the range of outcomes *at a date* — but it is worth saying out loud,
 * because the natural misreading ("this is the bad case") is a statement about
 * paths and the fan is a statement about years.
 *
 * `successRate` is the figure that does describe whole paths, and is the reason
 * the fan is worth waiting a second for: it counts the futures in which the
 * money outlasted the horizon. It is the one number here a reader can act on.
 *
 * Everything is a plain array or scalar because this object is cached, and the
 * guidance framework's rule applies to any cached payload: a serialized object
 * fails on the way *out*, after a deploy has removed the class it names.
 */
final class MonteCarloOutcome
{
    /**
     * @param  list<float>  $p10
     * @param  list<float>  $p50
     * @param  list<float>  $p90
     */
    public function __construct(
        public readonly array $p10,
        public readonly array $p50,
        public readonly array $p90,
        /** Share of futures with money left at the horizon, 0.0 to 1.0. */
        public readonly float $successRate,
        public readonly int $trials,
        /** Calendar year the median future ran dry, or null if most never did. */
        public readonly ?int $medianDepletionYear,
        /** Calendar year the worst tenth had run dry by, or null. */
        public readonly ?int $earlyDepletionYear,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'p10' => $this->p10,
            'p50' => $this->p50,
            'p90' => $this->p90,
            'success_rate' => $this->successRate,
            'trials' => $this->trials,
            'median_depletion_year' => $this->medianDepletionYear,
            'early_depletion_year' => $this->earlyDepletionYear,
        ];
    }

    /**
     * Rebuild from a cache entry, or null if the entry is not one.
     *
     * Defensive in the same way GuidanceSnapshot::fromArray() is, and for the
     * same reason: the cache store is the database in every environment, deploy
     * flushes nothing, and a payload written by the previous image must fall
     * through to a recompute rather than throw. The version in the cache key is
     * the deliberate half of that; this is the belt.
     *
     * @param  mixed  $stored
     */
    public static function fromArray($stored): ?self
    {
        if (! is_array($stored)) {
            return null;
        }

        foreach (['p10', 'p50', 'p90'] as $key) {
            if (! isset($stored[$key]) || ! is_array($stored[$key])) {
                return null;
            }
        }

        if (! isset($stored['success_rate'], $stored['trials'])) {
            return null;
        }

        return new self(
            p10: array_map(floatval(...), array_values($stored['p10'])),
            p50: array_map(floatval(...), array_values($stored['p50'])),
            p90: array_map(floatval(...), array_values($stored['p90'])),
            successRate: (float) $stored['success_rate'],
            trials: (int) $stored['trials'],
            medianDepletionYear: isset($stored['median_depletion_year'])
                ? (int) $stored['median_depletion_year']
                : null,
            earlyDepletionYear: isset($stored['early_depletion_year'])
                ? (int) $stored['early_depletion_year']
                : null,
        );
    }
}
