<?php

namespace App\Giving;

use App\Models\GivingAllocation;

/**
 * How a year's plan falls across its budget lines (the lines rule in
 * docs/giving-rules.md). Built only by GivingPlanCalculator::lines().
 */
final class GivingLines
{
    /** @param  list<GivingLine>  $lines  the main line first */
    public function __construct(
        public readonly array $lines,
        /** Planned money on no line: over and above what is budgeted, which is fine to leave. */
        public readonly float $offLine,
        /** What the causes on no line come to. */
        public readonly float $offLineUsed,
        /** How far the lines' own settings add up past the plan, once a plan has shrunk under them. */
        public readonly float $short,
    ) {}

    /** No line, or one taking the whole plan: the pages then say nothing about lines. */
    public function isSimple(): bool
    {
        return $this->lines === []
            || (count($this->lines) === 1 && $this->lines[0]->setting === null && $this->offLineUsed <= 0);
    }

    public function find(int $categoryId): ?GivingLine
    {
        foreach ($this->lines as $line) {
            if ($line->category->id === $categoryId) {
                return $line;
            }
        }

        return null;
    }

    public function main(): ?GivingLine
    {
        return ($this->lines[0]->isMain ?? false) ? $this->lines[0] : null;
    }

    /**
     * The line an allocation comes out of, or null for none. A stored line the
     * plan no longer has reads as the main line, so removing one never strands
     * its causes.
     */
    public function lineFor(?GivingAllocation $allocation): ?GivingLine
    {
        if ($allocation?->off_line) {
            return null;
        }

        return ($allocation?->category_id ? $this->find($allocation->category_id) : null) ?? $this->main();
    }

    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (GivingLine $line) => $line->toArray(), $this->lines),
            'off_line' => $this->offLine,
            'off_line_used' => $this->offLineUsed,
        ];
    }
}
