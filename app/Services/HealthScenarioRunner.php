<?php

namespace App\Services;

use App\Enums\HealthUsageLevel;
use App\Models\HealthComparison;
use App\Models\HealthScenario;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthComparisonResult;
use App\Support\HealthScenarioOutcome;

/**
 * Each what-if event on top of each of the household's three years, under
 * every coverage choice: the year's own needs plus the event's, through
 * HealthPlanCostCalculator::estimateChoice() — the one engine, so the event's ER
 * visit finds the deductible the year has already spent. The extra is that
 * net less the results table's own figure for the level. Query-free; the
 * comparison arrives with its scenarios loaded. See the what-if rule in
 * docs/health-insurance-rules.md.
 */
class HealthScenarioRunner
{
    public function __construct(private HealthPlanCostCalculator $calculator) {}

    public function run(HealthComparison $comparison, HealthComparisonResult $result): HealthScenarioOutcome
    {
        $members = $comparison->members;
        $choices = $result->valid();
        $scenarios = $comparison->scenarios;
        $planNames = array_map(fn ($choice) => $choice->name, $choices);
        if ($scenarios->isEmpty() || $choices === [] || $members->isEmpty()) {
            return HealthScenarioOutcome::make([], $planNames);
        }

        $limits = IrsHealthLimits::forYear($comparison->plan_year);
        $needs = $members->flatMap(fn ($member) => $member->needs->each->setRelation('member', $member))->values();

        $events = [];
        foreach ($scenarios as $scenario) {
            /** @var HealthScenario $scenario */
            $member = $members->firstWhere('id', $scenario->member_id) ?? $scenario->member;
            $year = $needs->concat($scenario->needs($member))->values();

            $prepared = array_map(fn ($choice) => $this->calculator->prepareChoice($comparison, $choice, $year), $choices);
            $levels = [];
            foreach (HealthUsageLevel::cases() as $level) {
                foreach ($prepared as $id => $choice) {
                    $net = $this->calculator->runChoice($choice, $level, $limits)->net();
                    $levels[$level->value][$id] = [
                        'net' => $net,
                        'extra' => round($net - $result->estimate($id, $level->value)->net(), 2),
                    ];
                }
            }

            $events[] = [
                'id' => $scenario->id,
                'name' => $scenario->name,
                'member' => $member->name,
                'billed' => $scenario->billed(),
                'chance' => $scenario->chance_pct === null ? null : (float) $scenario->chance_pct,
                'levels' => $levels,
            ];
        }

        return HealthScenarioOutcome::make($events, $planNames);
    }
}
