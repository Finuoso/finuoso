<?php

namespace App\Support;

use App\Enums\HealthUsageLevel;
use Closure;
use Illuminate\Support\Collection;

/**
 * One break-even driver, reduced to what the sampler walks: a parameter t
 * from 0 upward, the year's needs at each t, and where t lands on the axis.
 * HealthCostCurveSampler builds one per HealthCurveQuery and owns everything
 * else — the knees, the regions, the axis top — so every driver gets the same
 * bisected crossings and the same one engine.
 */
final readonly class HealthCurvePath
{
    /**
     * @param  Closure(float): Collection  $needsAt  the year's needs at t, ready for estimate()
     * @param  Closure(float): float  $x  where t lands on the axis
     * @param  Closure(float): float  $top  the last t drawn, given the furthest plan's knee
     * @param  HealthUsageLevel  $level  the count column estimate() reads
     * @param  bool  $integer  t walks whole steps 0..$end and every step is drawn
     * @param  float  $end  integer: the last step; otherwise the furthest t a knee is looked for
     * @param  float  $kneeStart  where the doubling search for a knee starts
     * @param  float  $resolution  how close a bisection gets in t before it stops
     * @param  float  $kneeSlack  how near its ceiling, as a share of its whole rise, a line counts as flat
     * @param  ?Closure(float): array<int, float>  $prices  need id => billed amount at t, for a path that re-prices rather than recounts
     * @param  array<string, float>  $knots  level => t, the plan's own estimates that lie on this curve
     * @param  ?array<int, array<string, array{x: float, y: float}>>  $markers  markers placed by hand, when the estimates lie off the curve
     */
    public function __construct(
        public Closure $needsAt,
        public Closure $x,
        public Closure $top,
        public HealthUsageLevel $level,
        public bool $integer,
        public float $end,
        public float $kneeStart,
        public float $resolution,
        public float $kneeSlack,
        public ?Closure $prices,
        public array $knots,
        public ?array $markers,
        public string $unit,
        public string $noun,
        public ?string $origin,
        public array $marks,
        public string $axisTitle,
        public string $caption,
        public string $intro,
    ) {}
}
