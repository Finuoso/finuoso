<?php

namespace App\Support;

use App\Enums\BudgetTone;

/**
 * An actual measured against its budget, as a percentage and a color. One
 * class because the dashboard's budget bars and `/api/v1/glance` both state it:
 * the rule was once the Blade component's alone, and the phone, left to write
 * its own, called a budget over a cent past 100%.
 */
final class BudgetProgress
{
    private function __construct(
        /** The real figure: past 100 when over, and below 0 for a net credit. */
        public readonly int $percent,
        public readonly BudgetTone $tone,
    ) {}

    /** Nothing budgeted is 0%: there is nothing to be a share of. */
    public static function of(float $actual, float $expected): self
    {
        $percent = $expected > 0 ? (int) round(100 * $actual / $expected) : 0;

        return new self($percent, BudgetTone::forPercent($percent));
    }

    /** The bar's width. Clamped for the paint only; the label prints `percent`. */
    public function barPercent(): int
    {
        return max(0, min($this->percent, 100));
    }
}
