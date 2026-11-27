<?php

namespace App\Services;

/**
 * Turns the backfill wizard's per-category answers into worksheet cells, and
 * works out what to put in each box before the user gets there.
 *
 * Deliberately free of the database: both entry points take the matrices the
 * controller already fetched, so the arithmetic — which is the part worth
 * getting right — is unit-testable without a request. HistoryPlausibilityService
 * is written the same way and reads the same two matrices, which is why the
 * controller fetches them once and hands them to both.
 */
class BackfillEstimator
{
    /** A figure for the whole year, divided across its twelve months. */
    public const MODE_ANNUAL = 'annual';

    /** A figure for a typical month, repeated across all twelve. */
    public const MODE_MONTHLY = 'monthly';

    /** Left alone: writes nothing, and does not disturb whatever is stored. */
    public const MODE_SKIP = 'skip';

    /** @return list<string> */
    public static function modes(): array
    {
        return [self::MODE_ANNUAL, self::MODE_MONTHLY, self::MODE_SKIP];
    }

    /**
     * What each answered row comes to for the year. Skipped rows are absent
     * rather than zero — a zero is a real answer ("I spent nothing on this"),
     * and the merge depends on telling the two apart.
     *
     * @param  array<int, array{mode?: string, amount?: mixed}>  $rows  keyed by category id
     * @return array<int, float> categoryId => annual total
     */
    public function annualTotals(array $rows): array
    {
        $totals = [];

        foreach ($rows as $categoryId => $row) {
            $mode = $row['mode'] ?? self::MODE_SKIP;
            $amount = $row['amount'] ?? null;

            if ($mode === self::MODE_SKIP || $amount === null || $amount === '') {
                continue;
            }

            $totals[(int) $categoryId] = round(
                $mode === self::MODE_MONTHLY ? (float) $amount * 12 : (float) $amount,
                2,
            );
        }

        return $totals;
    }

    /**
     * The twelve cells each annual figure becomes.
     *
     * An estimate carries no monthly shape — a user approximating 2023 does not
     * remember March from April — so the year is spread flat, and the resulting
     * over/under chart reads perfectly level, which is a truthful picture of a
     * guess rather than a fabricated one.
     *
     * December carries the rounding remainder. $1,000 ÷ 12 is $83.33, and twelve
     * of those is $999.96 — a four-cent hole in exactly the figure (Totals by
     * Year) the user will check this against, so the last month absorbs it and
     * the twelve months sum to what was typed.
     *
     * @param  array<int, float>  $annualByCategory
     * @return array<int, array<int, float>> categoryId => [1..12 => amount]
     */
    public function months(array $annualByCategory): array
    {
        $cells = [];

        foreach ($annualByCategory as $categoryId => $annual) {
            $per = round($annual / 12, 2);
            $months = array_fill(1, 11, $per);
            $months[12] = round($annual - $per * 11, 2);

            $cells[$categoryId] = $months;
        }

        return $cells;
    }

    /**
     * What to put in each box, and where it came from — the wizard's whole
     * friction story. Twenty-four figures to adjust is a different ask from
     * twenty-four empty boxes, and a row with no seed at all defaults to Skip,
     * so filling six categories costs six edits rather than twenty-four.
     *
     * First hit wins:
     *   1. this year's own stored tracking, so re-running the wizard edits
     *      rather than duplicates
     *   2. the nearest tracked year either side, which is the best evidence of
     *      what this category costs
     *   3. the current year's budget, which is at least the user's own claim
     *
     * @param  array<int, array<int, float>>  $actuals  categoryId => [year => tracked total]
     * @param  array<int, float>  $budgets  current-year annual budget by category id
     * @param  array<int, array<int, float>>  $existingMonths  categoryId => [month => amount], this year only
     * @return array<int, array{amount: float, from: string, year: ?int, fully_entered: bool}>
     */
    public function seeds(int $year, array $actuals, array $budgets, array $existingMonths): array
    {
        $seeds = [];

        foreach ($actuals as $categoryId => $byYear) {
            if (isset($byYear[$year]) && (float) $byYear[$year] !== 0.0) {
                $seeds[$categoryId] = [
                    'amount' => round((float) $byYear[$year], 2),
                    'from' => 'stored',
                    'year' => $year,
                    // Twelve distinct months already present is what earns a row
                    // the Skip default and the "Fully entered" tag — anything
                    // less is still worth an estimate for the rest of the year.
                    'fully_entered' => count($existingMonths[$categoryId] ?? []) >= 12,
                ];

                continue;
            }

            $nearest = $this->nearestYear($byYear, $year);
            if ($nearest !== null) {
                $seeds[$categoryId] = ['amount' => round((float) $byYear[$nearest], 2), 'from' => 'tracked', 'year' => $nearest, 'fully_entered' => false];
            }
        }

        foreach ($budgets as $categoryId => $amount) {
            if (isset($seeds[$categoryId]) || (float) $amount === 0.0) {
                continue;
            }

            $seeds[(int) $categoryId] = ['amount' => round((float) $amount, 2), 'from' => 'budget', 'year' => null, 'fully_entered' => false];
        }

        return $seeds;
    }

    /**
     * The tracked year closest to $year, ties going to the more recent one —
     * a year either side is equally good evidence, and the later one is the
     * better guess at what a category costs now.
     *
     * @param  array<int, float>  $byYear
     */
    private function nearestYear(array $byYear, int $year): ?int
    {
        $best = null;

        foreach ($byYear as $candidate => $total) {
            $candidate = (int) $candidate;

            if ($candidate === $year || (float) $total === 0.0) {
                continue;
            }

            if ($best === null) {
                $best = $candidate;

                continue;
            }

            $distance = abs($candidate - $year);
            $bestDistance = abs($best - $year);

            if ($distance < $bestDistance || ($distance === $bestDistance && $candidate > $best)) {
                $best = $candidate;
            }
        }

        return $best;
    }
}
