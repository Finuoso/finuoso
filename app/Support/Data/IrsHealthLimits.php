<?php

namespace App\Support\Data;

use App\Support\HealthAccountLimits;

/**
 * The IRS's yearly health-account figures: HSA contribution limits, the HDHP
 * deductible floor and out-of-pocket ceiling that decide whether a plan can
 * carry an HSA at all, and the health-FSA limit with its carryover.
 *
 * **Bundled, dated and cited, never fetched** — the MarketAssumptions footing,
 * and firmer than it: these are published figures, not assumptions, so each
 * year names the revenue procedures it was read from. A new year is added in a
 * commit, beside its citation. A year that is not here is not guessed at: the
 * planner says the limits are not bundled and checks nothing against them.
 *
 * The HSA and HDHP figures arrive each spring, the FSA figures each autumn, so
 * the newest year is often half known; its `fsa` entry is then null.
 *
 * Each pair is [self-only, family]. The FSA pair is [salary-reduction limit,
 * the most that may carry over out of a plan year beginning that year].
 */
final class IrsHealthLimits
{
    private const YEARS = [
        2023 => [
            'hsa' => [3850, 7750], 'hdhp_min_deductible' => [1500, 3000], 'hdhp_max_oop' => [7500, 15000],
            'fsa' => [3050, 610],
            'source' => 'Rev. Proc. 2022-24 (HSA, HDHP); Rev. Proc. 2022-38 (health FSA)',
        ],
        2024 => [
            'hsa' => [4150, 8300], 'hdhp_min_deductible' => [1600, 3200], 'hdhp_max_oop' => [8050, 16100],
            'fsa' => [3200, 640],
            'source' => 'Rev. Proc. 2023-23 (HSA, HDHP); Rev. Proc. 2023-34 (health FSA)',
        ],
        2025 => [
            'hsa' => [4300, 8550], 'hdhp_min_deductible' => [1650, 3300], 'hdhp_max_oop' => [8300, 16600],
            'fsa' => [3300, 660],
            'source' => 'Rev. Proc. 2024-25 (HSA, HDHP); Rev. Proc. 2024-40 (health FSA)',
        ],
        2026 => [
            'hsa' => [4400, 8750], 'hdhp_min_deductible' => [1700, 3400], 'hdhp_max_oop' => [8500, 17000],
            'fsa' => [3400, 680],
            'source' => 'Rev. Proc. 2025-19 (HSA, HDHP); Rev. Proc. 2025-32 (health FSA)',
        ],
        2027 => [
            'hsa' => [4500, 9000], 'hdhp_min_deductible' => [1750, 3500], 'hdhp_max_oop' => [8700, 17400],
            'fsa' => [3500, 700],
            'source' => 'Rev. Proc. 2026-24 (HSA, HDHP); Rev. Proc. 2026-35 (health FSA)',
        ],
    ];

    /** When this table was last brought up to date. Bump with a new year, never alone. */
    public static function asOf(): string
    {
        return '2026-11';
    }

    public static function forYear(int $year): ?HealthAccountLimits
    {
        $row = self::YEARS[$year] ?? null;

        return $row === null ? null : HealthAccountLimits::make($year, $row);
    }

    public static function source(int $year): ?string
    {
        return self::YEARS[$year]['source'] ?? null;
    }

    /** @return list<int> */
    public static function years(): array
    {
        return array_keys(self::YEARS);
    }
}
