<?php

namespace App\Giving;

use App\Models\Category;
use App\Models\GivingPlanLine;

/** One budget line of a year's giving, worked out by GivingPlanCalculator::lines(). */
final class GivingLine
{
    public function __construct(
        public readonly Category $category,
        public readonly bool $isMain,
        /** Its stored share. Null is the main line taking whatever the others leave. */
        public readonly ?GivingPlanLine $setting,
        /** What the plan puts on this line over the year. */
        public readonly float $planned,
        /** What the causes on it come to. */
        public readonly float $used,
    ) {}

    /** How far its causes run past it: shown in amber and never blocked (the over-plan rule). */
    public function over(): float
    {
        $over = round($this->used - $this->planned, 2);

        return $over < GivingSummary::TOLERANCE ? 0.0 : $over;
    }

    public function toArray(): array
    {
        return ['id' => $this->category->id, 'planned' => $this->planned, 'used' => $this->used, 'over' => $this->over()];
    }
}
