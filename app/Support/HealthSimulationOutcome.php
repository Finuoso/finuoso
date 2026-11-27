<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * What HealthYearSimulator found: each plan's net cost across the simulated
 * years as percentiles and a mean, and the share of years it came out
 * cheapest. Cached as an array, hence fromArray(); a stored shape that does
 * not match reads as a miss rather than an error.
 */
final readonly class HealthSimulationOutcome
{
    /**
     * @param  array<int, array{p10: float, p25: float, p50: float, p75: float, p90: float, mean: float, wins: float}>  $plans
     * @param  array<int, string>  $planNames
     * @param  int  $events  how many what-ifs carried a chance and so could join a year
     * @param  float  $eventShare  the share of years at least one of them joined
     */
    private function __construct(
        public array $plans,
        public array $planNames,
        public int $trials,
        public int $events,
        public float $eventShare,
    ) {}

    public static function make(array $plans, array $planNames, int $trials, int $events, float $eventShare): self
    {
        return new self($plans, $planNames, $trials, $events, $eventShare);
    }

    /** The plan cheapest in the most years (ties to the lower mean). */
    public function leader(): int
    {
        $ids = array_keys($this->plans);
        usort($ids, fn (int $a, int $b) => [$this->plans[$b]['wins'], $this->plans[$a]['mean']] <=> [$this->plans[$a]['wins'], $this->plans[$b]['mean']]);

        return $ids[0];
    }

    /**
     * The headline: which plan wins how often, and against the next best,
     * what that costs on average and in a bad year. It reports odds that rest
     * on the reader's own Low, Medium and High, which the card says beside it.
     */
    public function summary(): string
    {
        $across = 'Across '.number_format($this->trials).' simulated years';
        $lead = $this->leader();
        $name = $this->planNames[$lead];
        $figures = $this->plans[$lead];

        if (count($this->plans) === 1) {
            return "{$across}, {$name} costs {$this->money($figures['p50'])} in a typical year and {$this->money($figures['p90'])} in a bad one (1 in 10).";
        }

        $others = array_diff(array_keys($this->plans), [$lead]);
        usort($others, fn (int $a, int $b) => [$this->plans[$b]['wins'], $this->plans[$a]['mean']] <=> [$this->plans[$a]['wins'], $this->plans[$b]['mean']]);
        $next = $others[0];
        $average = $figures['mean'] - $this->plans[$next]['mean'];
        $bad = $figures['p90'] - $this->plans[$next]['p90'];

        return "{$across} {$name} costs least in ".$this->percent($figures['wins']).' of them. '
            ."On average it costs {$this->money(abs($average))} ".($average <= 0 ? 'less' : 'more')." than {$this->planNames[$next]}; "
            .'in a bad year (1 in 10) '.(abs($bad) < 0.5 ? 'the two cost the same.' : "{$this->money(abs($bad))} ".($bad <= 0 ? 'less.' : 'more.'));
    }

    public function toArray(): array
    {
        $plans = [];
        foreach ($this->plans as $id => $figures) {
            $plans[] = ['id' => $id, 'name' => $this->planNames[$id]] + $figures;
        }

        return [
            'plans' => $plans,
            'trials' => $this->trials,
            'events' => $this->events,
            'eventShare' => $this->eventShare,
            'summary' => $this->summary(),
        ];
    }

    public static function fromArray(mixed $stored): ?self
    {
        if (! is_array($stored) || ! isset($stored['plans'], $stored['trials'], $stored['events'], $stored['eventShare'])) {
            return null;
        }

        $plans = [];
        $names = [];
        foreach ($stored['plans'] as $row) {
            $plans[$row['id']] = array_intersect_key($row, array_flip(['p10', 'p25', 'p50', 'p75', 'p90', 'mean', 'wins']));
            $names[$row['id']] = $row['name'];
        }

        return new self($plans, $names, (int) $stored['trials'], (int) $stored['events'], (float) $stored['eventShare']);
    }

    private function money(float $amount): string
    {
        return Number::currency(round($amount), precision: 0);
    }

    private function percent(float $share): string
    {
        return round($share * 100).'%';
    }
}
