<?php

namespace App\Giving;

use App\Models\GivingAllocation;

/**
 * How a year's plan falls across its budget lines (the lines rule in
 * docs/giving-rules.md). Built only by GivingPlanCalculator::lines().
 */
final class GivingLines
{
    /** @param  list<GivingLine>  $lines  in the order they were added */
    public function __construct(
        public readonly array $lines,
        /** Planned money on no line: over and above what is budgeted, which is fine to leave. */
        public readonly float $offLine,
        /** What the causes on no line come to. */
        public readonly float $offLineUsed,
        /** How far the lines' own settings add up past the plan, once a plan has shrunk under them. */
        public readonly float $short,
    ) {}

    /**
     * Whether a cause has more than one place to come out of: several lines, or
     * one and money that is not on it. Otherwise the pages do not ask.
     */
    public function hasChoice(): bool
    {
        return count($this->lines) > 1
            || ($this->lines !== [] && ($this->offLine > 0 || $this->offLineUsed > 0));
    }

    /** The plan's one line, or null when it has none or several. */
    public function only(): ?GivingLine
    {
        return count($this->lines) === 1 ? $this->lines[0] : null;
    }

    public function find(int $categoryId): ?GivingLine
    {
        foreach ($this->lines as $line) {
            if ($line->setting->category_id === $categoryId) {
                return $line;
            }
        }

        return null;
    }

    /** The line an allocation comes out of, or null for none, as for a line the plan no longer has. */
    public function lineFor(?GivingAllocation $allocation): ?GivingLine
    {
        return $allocation?->category_id === null ? null : $this->find($allocation->category_id);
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
