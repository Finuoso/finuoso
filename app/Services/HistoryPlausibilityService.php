<?php

namespace App\Services;

/**
 * Does a backfilled figure agree with what the rest of the user's data says?
 *
 * The case this exists for: a user typing 2023 from memory puts $200 against
 * Dining Out when every other year they have runs about $1,200. Nothing else in
 * the app would notice — a backfilled year is just data — and the resulting
 * report would quietly describe a life the user never lived.
 *
 * Two things separate this from App\Services\BudgetVarianceService, which is the
 * app's other "this figure looks wrong" answer. It compares against the user's
 * own *history* rather than against a budget, and it is **direction-agnostic**:
 * a variance only matters when it is unfavorable (CashFlow::unfavorableWhenOver),
 * but a figure far from what you usually spend is worth a second look whichever
 * way it runs, because the question here is whether the number is *true* rather
 * than whether it is *good*.
 *
 * Every answer is advisory. Nothing here blocks a write or corrects a figure —
 * a year genuinely can differ (a move, a new baby, a paid-off car), and the user
 * is the only one who knows. It says what it noticed and what it compared
 * against, and gets out of the way.
 *
 * Database-free by construction, so the judgment calls are unit-testable: the
 * controller fetches the two matrices once and hands them to this and to
 * BackfillEstimator alike.
 */
class HistoryPlausibilityService
{
    public const LEVEL_LOW = 'low';

    public const LEVEL_HIGH = 'high';

    /**
     * One flag per category whose entered figure is far from its reference, or
     * no entry at all for a category that looks reasonable — the caller reads
     * this as a sparse map, the shape BudgetVarianceService::cellStates() uses.
     *
     * @param  array<int, float>  $annualByCategory  what the user just entered
     * @param  array<int, array<int, float>>  $actuals  categoryId => [year => tracked total]
     * @param  array<int, float>  $budgets  current-year annual budget by category id
     * @return array<int, array{reference: float, ratio: float, level: string, from: string}>
     */
    public function check(int $year, array $annualByCategory, array $actuals, array $budgets): array
    {
        $config = config('finuoso.backfill.plausibility');
        $lowRatio = (float) ($config['low_ratio'] ?? 0.4);
        $highRatio = (float) ($config['high_ratio'] ?? 2.5);
        $minReference = (float) ($config['min_reference'] ?? 120);

        $flags = [];

        foreach ($annualByCategory as $categoryId => $entered) {
            $reference = $this->reference($categoryId, $year, $actuals, $budgets);

            // No reference is not a quiet pass — it is the honest answer that
            // there is nothing to compare against. Say nothing rather than
            // inventing a baseline out of the figure itself.
            if ($reference === null) {
                continue;
            }

            // A category that costs $30 a year cannot produce a meaningful
            // ratio: every rounding difference clears 2.5×, and the flag would
            // be noise on exactly the rows nobody cares about.
            if ($reference['amount'] < $minReference) {
                continue;
            }

            $ratio = round((float) $entered / $reference['amount'], 3);

            $level = match (true) {
                $ratio <= $lowRatio => self::LEVEL_LOW,
                $ratio >= $highRatio => self::LEVEL_HIGH,
                default => null,
            };

            if ($level === null) {
                continue;
            }

            $flags[(int) $categoryId] = [
                'reference' => $reference['amount'],
                'ratio' => $ratio,
                'level' => $level,
                'from' => $reference['from'],
            ];
        }

        return $flags;
    }

    /**
     * What this category usually comes to.
     *
     * The median of the other tracked years rather than the mean, because one
     * freak year should not move the baseline it is being compared against —
     * which is the whole failure mode of comparing against an average when the
     * sample is two or three years long.
     *
     * Falls back to the current year's budget, which is a weaker claim (it is
     * what the user intends, not what they did) but is the only reference a user
     * with a single tracked year has. The caller renders the difference, so a
     * flag never passes off an intention as a measurement.
     *
     * @param  array<int, array<int, float>>  $actuals
     * @param  array<int, float>  $budgets
     * @return array{amount: float, from: string}|null
     */
    private function reference(int $categoryId, int $year, array $actuals, array $budgets): ?array
    {
        $others = [];

        foreach ($actuals[$categoryId] ?? [] as $tracked => $total) {
            if ((int) $tracked === $year || (float) $total <= 0.0) {
                continue;
            }

            $others[] = (float) $total;
        }

        if ($others !== []) {
            return ['amount' => $this->median($others), 'from' => 'tracked'];
        }

        $budget = (float) ($budgets[$categoryId] ?? 0);

        return $budget > 0 ? ['amount' => round($budget, 2), 'from' => 'budget'] : null;
    }

    /** @param  list<float>  $values  non-empty */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return round(
            $count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2,
            2,
        );
    }
}
