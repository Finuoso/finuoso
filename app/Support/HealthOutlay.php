<?php

namespace App\Support;

use App\Enums\HealthUsageLevel;
use App\Models\HealthComparison;

/**
 * What each plan costs over the years when the same plan year repeats, with
 * whatever is left in the HSA invested — the Overview's multi-year chart, and
 * the one place the HSA's growth is counted.
 *
 * Derived from the comparison's result and nothing else, so it never adds up a
 * year differently from the results table: year t costs t times the year's net
 * figure, less what the HSA has **earned** by then. The balance itself is not
 * subtracted — the one-year net already left the household's own HSA money
 * out of the cost (the HSA rule) — only its growth is new. Each year's
 * leftover goes in at the year's end and compounds at the rate the stated mix
 * is expected to earn (MarketAssumptions), which is the spreadsheet's
 * "Outlay over time" arithmetic with its typed 1% replaced. See the outlay rule
 * in docs/health-insurance-rules.md.
 */
final readonly class HealthOutlay
{
    public const YEARS = 30;

    /**
     * @param  list<int>  $years  calendar years, the plan year first
     * @param  list<array{id: int, name: string, hsa: bool, levels: array<string, array{cost: list<float>, balance: list<float>}>}>  $plans
     */
    private function __construct(
        public float $ratePct,
        public bool $mixStated,
        public string $mix,
        public array $years,
        public array $plans,
    ) {}

    public static function project(HealthComparison $comparison, HealthComparisonResult $result, int $years = self::YEARS): self
    {
        $stated = $comparison->hsaMix();
        $mix = $stated ?? PortfolioAllocation::make(0, 0, 100);
        $ratePct = MarketAssumptions::returnFor($mix);
        $rate = $ratePct / 100;

        $plans = [];
        foreach ($result->valid() as $planId => $plan) {
            $levels = [];
            foreach (HealthUsageLevel::cases() as $level) {
                $estimate = $result->estimate($planId, $level->value);
                $net = $estimate->net();
                $leftover = $estimate->hsaCarriedForward;

                $balance = 0.0;
                $cost = [];
                $balances = [];
                for ($t = 1; $t <= $years; $t++) {
                    $balance = $balance * (1 + $rate) + $leftover;
                    $growth = $balance - $t * $leftover;
                    $cost[] = round($t * $net - $growth, 2);
                    $balances[] = round($balance, 2);
                }
                $levels[$level->value] = ['cost' => $cost, 'balance' => $balances];
            }

            $plans[] = [
                'id' => $planId,
                'name' => $plan->name,
                'hsa' => $plan->hasHsa(),
                'levels' => $levels,
            ];
        }

        return new self(
            $ratePct,
            $stated !== null,
            $mix->shorthand(),
            range($comparison->plan_year, $comparison->plan_year + $years - 1),
            $plans,
        );
    }

    /** True when some plan carries an HSA, without which there is nothing to grow and the chart is a straight line per plan. */
    public function hasHsa(): bool
    {
        return collect($this->plans)->contains('hsa', true);
    }

    /**
     * @return array{rate: float, years: list<int>, plans: list<array{id: int, name: string, hsa: bool, levels: array<string, array{cost: list<float>, balance: list<float>}>}>}
     */
    public function toArray(): array
    {
        return ['rate' => $this->ratePct, 'years' => $this->years, 'plans' => $this->plans];
    }
}
