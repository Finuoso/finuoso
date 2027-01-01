<?php

namespace App\Support;

use App\Enums\MilestoneAnchor;

/**
 * The ranges a restore holds a file's years, ages and rates to: the ones the
 * app's own forms validate. No export written by the app can break them, since
 * nothing could have been saved outside them, so what they catch is a file
 * edited by hand. It matters because these figures drive loops (an insurance
 * scenario is projected year by year), and a horizon of a million years would
 * tie up every page that draws it.
 *
 * Amounts are left to the column's own type. See the restore rule in
 * docs/user-accounts.md.
 */
final class UserDataLimits
{
    private const YEAR = [1900, 2100];

    private const RATE = [0, 100];

    /** @var array<string, array<string, array{0: int, 1: int}>> section => field => [lowest, highest] */
    private const RANGES = [
        'tracking-entries' => ['month' => [1, 12]],
        'debts' => ['apr_pct' => self::RATE, 'promo_apr_pct' => self::RATE],
        'debt-plans' => ['min_cascade_apr' => self::RATE],
        'debt-settings' => ['min_cascade_apr' => self::RATE, 'high_interest_apr' => self::RATE],
        'situation' => ['federal_rate_pct' => [0, 50], 'state_rate_pct' => [0, 20]],
        'retirement-plan' => [
            'target_retirement_age' => [30, 100],
            'life_expectancy' => [40, 120],
            'spend_growth_pct' => [0, 20],
            'retirement_tax_rate_pct' => [0, 60],
        ],
        'retirement-accounts' => ['expected_return_pct' => [0, 30], 'employer_match_rate_pct' => [0, 300]],
        'retirement-strategies' => [
            'expected_return_pct' => [0, 30],
            'post_retirement_return_pct' => [0, 30],
            'retirement_age' => [30, 100],
        ],
        'insurance-scenarios' => ['start_year' => self::YEAR, 'end_year' => self::YEAR, 'payout_return_pct' => [0, 20]],
        'insurance-line-items' => [
            'start_year' => [1900, 2200],
            'end_year' => [1900, 2200],
            'growth_pct' => [-50, 50],
            'apr_pct' => self::RATE,
            'withdrawal_pct' => [0, 20],
        ],
        'insurance-year-overrides' => ['year' => self::YEAR],
        'insurance-policies' => [
            'start_year' => self::YEAR,
            'end_year' => self::YEAR,
            'coverage_as_of_year' => self::YEAR,
            'annual_increase_pct' => self::RATE,
        ],
        'health-comparisons' => ['federal_rate_pct' => [0, 50], 'state_rate_pct' => [0, 20]],
        'health-plans' => ['coinsurance_pct' => self::RATE, 'oon_coinsurance_pct' => self::RATE],
        'health-scenarios' => ['chance_pct' => self::RATE],
        'giving-plan-lines' => ['pct' => self::RATE],
    ];

    /** Fields holding a budget year, bounded by YearParam rather than a constant. */
    private const BUDGET_YEARS = [
        'budgets' => 'year',
        'tracking-entries' => 'year',
        'giving-plans' => 'year',
        'giving-allocations' => 'year',
        'health-comparisons' => 'plan_year',
    ];

    /** The longest horizon an insurance scenario may span, as its form says. */
    private const SCENARIO_YEARS = 60;

    /**
     * The first field of this row outside its range, or null.
     *
     * @param  array<string, mixed>  $row
     */
    public static function broken(string $section, array $row): ?string
    {
        $ranges = self::RANGES[$section] ?? [];

        if (isset(self::BUDGET_YEARS[$section])) {
            $ranges[self::BUDGET_YEARS[$section]] = [YearParam::MIN, YearParam::max()];
        }

        if ($section === 'retirement-milestones' && is_string($row['anchor'] ?? null)) {
            $bounds = MilestoneAnchor::tryFrom($row['anchor'])?->bounds();
            $ranges['anchor_offset'] = $bounds === null ? [0, 0] : [$bounds['min'], $bounds['max']];
        }

        foreach ($ranges as $field => [$lowest, $highest]) {
            $value = $row[$field] ?? null;

            // Absent and null are the column's business, not a range's.
            if ($value !== null && (! is_numeric($value) || $value < $lowest || $value > $highest)) {
                return $field;
            }
        }

        if ($section === 'insurance-scenarios'
            && isset($row['start_year'], $row['end_year'])
            && ($row['end_year'] < $row['start_year'] || $row['end_year'] - $row['start_year'] > self::SCENARIO_YEARS)) {
            return 'end_year';
        }

        if ($section === 'situation' && is_array($row['child_birth_years'] ?? null)) {
            foreach ($row['child_birth_years'] as $year) {
                if (! is_numeric($year) || $year < YearParam::MIN || $year > YearParam::max()) {
                    return 'child_birth_years';
                }
            }
        }

        return null;
    }
}
