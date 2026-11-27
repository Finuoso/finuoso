<?php

namespace App\Support;

use App\Enums\HealthService;

/**
 * One care need's line in a plan's estimate: how many times it happened, what
 * it was billed at, and what the household paid for it under this plan. The
 * out-of-pocket explainer reads these and nothing else, so its rows are this
 * estimate's own arithmetic rather than a second pass at it.
 */
final readonly class HealthNeedCost
{
    private function __construct(
        public int $needId,
        public int $memberId,
        public string $member,
        public string $name,
        public HealthService $service,
        public int $count,
        public float $unitCost,
        public float $billed,
        public float $paid,
        /** False for care the plan does not cover: it is paid in full and never reaches the out-of-pocket maximum. */
        public bool $inPlan,
    ) {}

    public static function make(
        int $needId, int $memberId, string $member, string $name, HealthService $service,
        int $count, float $unitCost, float $billed, float $paid, bool $inPlan,
    ): self {
        return new self($needId, $memberId, $member, $name, $service, $count, $unitCost, round($billed, 2), round($paid, 2), $inPlan);
    }
}
