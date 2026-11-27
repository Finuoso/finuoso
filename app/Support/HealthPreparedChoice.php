<?php

namespace App\Support;

/**
 * A coverage choice read once: one prepared year per enrollment, each with
 * the number of people on it, which decides whether that plan runs on its
 * family figures. HealthPlanCostCalculator::estimateChoice() is
 * prepareChoice() then runChoice(), exactly as estimate() is prepare() then
 * run() — so the charts and the simulation can prepare a choice once and run
 * it at every point.
 */
final readonly class HealthPreparedChoice
{
    /** @param list<array{year: HealthPreparedYear, members: int}> $parts */
    public function __construct(
        public int $choiceId,
        public array $parts,
        public bool $hsaCatchUp,
    ) {}
}
