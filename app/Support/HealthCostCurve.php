<?php

namespace App\Support;

use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Each plan's total yearly cost as one thing grows along the axis — the
 * break-even chart on the Overview, and the sentence above it. What grows is
 * the HealthCurveQuery's driver: billed dollars of care (the household's own,
 * or one extra bill) or one need's count.
 *
 * Sampled by HealthCostCurveSampler through the calculator itself, so a point
 * on a line is the same net figure the results table would print for that
 * year. See the curve-drivers rule in docs/health-insurance-rules.md.
 */
final readonly class HealthCostCurve
{
    public const MONEY = 'money';

    public const COUNT = 'count';

    /**
     * @param  list<float>  $xs  the axis, ascending, from 0 — dollars billed, or a count
     * @param  array<int, list<float>>  $series  net cost per plan id, one value per x
     * @param  list<array{plans: list<int>, from: float, to: ?float}>  $regions  which plans cost least, in order along the axis; the last runs on forever. On a count axis `to` is the first count of the next region.
     * @param  array<int, array<string, array{x: float, y: float}>>  $markers  each plan's own estimates that lie on this curve
     * @param  array<int, string>  $planNames
     * @param  string  $unit  self::MONEY or self::COUNT
     * @param  string  $noun  what the axis measures, for the sentence: "of billed care" on a money axis, the singular unit ("visit") on a count axis
     * @param  ?string  $origin  what x = 0 stands for when it is not "nothing" ("Your Medium year")
     * @param  list<array{x: float, label: string}>  $marks  labelled points on the axis
     * @param  string  $axisTitle  the x axis's title
     * @param  string  $caption  what the marks on the chart are, printed under it
     * @param  string  $intro  what this view holds fixed, printed above it; empty when nothing is
     * @param  array<int, float>  $worst  each plan's worst case, as the results table prints it; empty on a view that has none
     */
    private function __construct(
        public string $driver,
        public array $xs,
        public array $series,
        public array $regions,
        public array $markers,
        public array $planNames,
        public string $unit,
        public string $noun,
        public ?string $origin,
        public array $marks,
        public string $axisTitle,
        public string $caption,
        public string $intro,
        public array $worst,
    ) {}

    public static function make(
        string $driver,
        array $xs,
        array $series,
        array $regions,
        array $markers,
        array $planNames,
        string $unit = self::MONEY,
        string $noun = 'of billed care',
        ?string $origin = null,
        array $marks = [],
        string $axisTitle = 'Care billed in the year',
        string $caption = '',
        string $intro = '',
        array $worst = [],
    ): self {
        return new self($driver, $xs, $series, $regions, $markers, $planNames, $unit, $noun, $origin, $marks, $axisTitle, $caption, $intro, $worst);
    }

    /**
     * Which plan costs least, read along the axis — the chart's headline. It
     * names amounts and never says which amount to expect; the dots carry
     * that, as the verdict rule keeps the Overview from weighing the levels.
     */
    public function summary(): string
    {
        $names = fn (array $ids) => count($ids) === 1
            ? $this->planNames[$ids[0]]
            : $this->joined(array_map(fn ($id) => $this->planNames[$id], $ids)).' (tied)';

        $verb = count($this->regions[0]['plans']) === 1 ? 'costs' : 'cost';
        if (count($this->regions) === 1) {
            return $names($this->regions[0]['plans'])." {$verb} least ".($this->unit === self::COUNT
                ? 'however many '.Str::plural($this->noun).' there are.'
                : 'however much care is billed.');
        }

        $parts = [];
        $last = count($this->regions) - 1;
        foreach ($this->regions as $i => $region) {
            $who = $names($region['plans']);
            $parts[] = $this->unit === self::COUNT
                ? match (true) {
                    $i === 0 => $who." {$verb} least up to ".$this->count($region['to'] - 1),
                    $i === $last => $who.' from '.$this->count($region['from']).' on',
                    default => $who.' from '.$this->count($region['from'], bare: true).' to '.$this->count($region['to'] - 1),
                }
            : match (true) {
                $i === 0 => $who." {$verb} least up to ".$this->money($region['to']).' '.$this->noun,
                $i === $last => $who.' beyond that',
                default => $who.' from there to '.$this->money($region['to']),
            };
        }

        return $this->joined($parts, ', then ').'.';
    }

    /**
     * @return array{driver: string, xs: list<float>, series: list<array{id: int, name: string, values: list<float>}>, regions: list<array{plans: list<int>, from: float, to: ?float}>, markers: array<int, array<string, array{x: float, y: float}>>, unit: string, noun: string, origin: ?string, marks: list<array{x: float, label: string}>, axisTitle: string, caption: string, intro: string, worst: array<int, float>, summary: string, reaches: list<float>}
     */
    public function toArray(): array
    {
        $series = [];
        foreach ($this->series as $planId => $values) {
            $series[] = ['id' => $planId, 'name' => $this->planNames[$planId], 'values' => $values];
        }

        return [
            'driver' => $this->driver,
            'xs' => $this->xs,
            'series' => $series,
            'regions' => $this->regions,
            'markers' => $this->markers,
            'unit' => $this->unit,
            'noun' => $this->noun,
            'origin' => $this->origin,
            'marks' => $this->marks,
            'axisTitle' => $this->axisTitle,
            'caption' => $this->caption,
            'intro' => $this->intro,
            'worst' => $this->worst,
            'summary' => $this->summary(),
            'reaches' => $this->reaches(),
        ];
    }

    /**
     * How far the chart may be told to reach along a money axis: round stops
     * from $1,000 up, 1–2–3–5 per decade, ending on the axis's own top. The
     * browser zooms between them without asking again, which is why the
     * sampler packs points toward the origin. A count axis has none — every
     * whole count is already on it. See the reach-and-scale paragraph of the
     * curve-drivers rule.
     *
     * @return list<float>
     */
    public function reaches(): array
    {
        $top = $this->xs === [] ? 0.0 : (float) max($this->xs);
        if ($this->unit !== self::MONEY || $top <= 0) {
            return [];
        }

        // One person's care starts at everyone else's Medium year, not $0; a
        // stop at or just past that start would show nothing.
        $start = (float) $this->xs[0];
        $stops = [];
        for ($magnitude = 1000; $magnitude < $top; $magnitude *= 10) {
            foreach ([1, 2, 3, 5] as $m) {
                // A stop within a few percent of the top is the top, drawn twice.
                if ($m * $magnitude < $top * 0.95 && $m * $magnitude > $start * 1.05) {
                    $stops[] = (float) ($m * $magnitude);
                }
            }
        }
        $stops[] = $top;

        return $stops;
    }

    private function money(?float $amount): string
    {
        return Number::currency(round((float) $amount), precision: 0);
    }

    private function count(float $n, bool $bare = false): string
    {
        $n = (int) round($n);

        return $bare ? (string) $n : $n.' '.Str::plural($this->noun, $n);
    }

    /** @param list<string> $parts */
    private function joined(array $parts, string $glue = ', '): string
    {
        if (count($parts) <= 2) {
            return implode($glue === ', ' ? ' and ' : $glue, $parts);
        }

        return implode($glue, array_slice($parts, 0, -1)).($glue === ', ' ? ' and ' : $glue).end($parts);
    }
}
