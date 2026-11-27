<?php

namespace App\Support;

/**
 * How a retirement spend figure was arrived at.
 *
 * Stored as JSON on retirement_plans.spend_derivation so the guided modal can
 * reopen where it left off, and so a guidance rule can notice the figure was
 * built from a year that has since gone stale. The number alone would support
 * neither: a bare $4,200 cannot be revised, only replaced, and cannot be aged.
 *
 * Each row is a group and what the user plans to spend on it in retirement,
 * **in today's dollars** — inflation is not a per-row decision, it is the
 * single spend_growth_pct rate the worksheet grows every row by, so there is
 * nothing else for a row to carry.
 *
 * **Read-tolerant by construction**, in the manner of GuidanceSnapshot::fromArray().
 * A blob written by one release is read by the next and unknown keys are
 * dropped. A row from before the worksheet collapsed Keep/Drop/Adjust into a
 * single planned figure carries no `planned` key at all, only the old
 * `monthly` one — reading that as the plan is the right degrade, since it is
 * literally what the row cost when the user last looked at it. A malformed
 * blob reads as an empty derivation; the page that renders this must never
 * 500 because an older shape is on disk.
 *
 * The stored total is *not* trusted. total() recomputes from the rows, so a blob
 * whose rows and headline figure disagree answers with the rows; the alternative
 * is a number on screen that nothing on the page adds up to.
 */
final class RetirementSpendDerivation
{
    public const SOURCE_TRACKED = 'tracked';

    public const SOURCE_BUDGET = 'budget';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @param  list<array{group: string, planned: float}>  $rows
     */
    private function __construct(
        public readonly string $source,
        public readonly ?int $sourceYear,
        public readonly array $rows,
        public readonly ?string $builtAt,
    ) {}

    /**
     * @param  list<array{group: string, planned: float}>  $rows
     */
    public static function make(string $source, ?int $sourceYear, array $rows, ?string $builtAt = null): self
    {
        return new self($source, $sourceYear, array_values($rows), $builtAt);
    }

    public static function empty(): self
    {
        return new self(self::SOURCE_MANUAL, null, [], null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rows = [];

        foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
            if (! is_array($row) || ! isset($row['group'])) {
                continue;
            }

            $rows[] = [
                'group' => (string) $row['group'],
                // `monthly` is the pre-rewrite key: a row saved under the old
                // Keep/Drop/Adjust shape has no `planned`, and its `monthly`
                // was already the figure the user's treatment resolved to.
                'planned' => (float) ($row['planned'] ?? $row['monthly'] ?? 0),
            ];
        }

        $year = $data['source_year'] ?? null;

        return new self(
            source: (string) ($data['source'] ?? self::SOURCE_MANUAL),
            sourceYear: is_numeric($year) ? (int) $year : null,
            rows: $rows,
            builtAt: isset($data['built_at']) ? (string) $data['built_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'source_year' => $this->sourceYear,
            'built_at' => $this->builtAt,
            'rows' => array_map(fn (array $row) => [
                'group' => $row['group'],
                'planned' => round($row['planned'], 2),
            ], $this->rows),
        ];
    }

    /**
     * The monthly figure the rows add up to, recomputed rather than read back.
     */
    public function total(): float
    {
        return round(array_sum(array_column($this->rows, 'planned')), 2);
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /**
     * Whether this was built from the user's own figures rather than typed in.
     */
    public function isDerived(): bool
    {
        return ! $this->isEmpty() && $this->source !== self::SOURCE_MANUAL;
    }

    /**
     * How many years old the underlying data is. Null when there is no source
     * year to age — a manually typed figure is not stale, it is just a figure.
     */
    public function ageInYears(int $currentYear): ?int
    {
        return $this->sourceYear === null ? null : max(0, $currentYear - $this->sourceYear);
    }
}
