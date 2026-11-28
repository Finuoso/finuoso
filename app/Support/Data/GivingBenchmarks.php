<?php

namespace App\Support\Data;

/**
 * The reference points the giving tool shows beside its slider, and the tax
 * rules its note states.
 *
 * **Bundled, dated and cited, never fetched**, the IrsHealthLimits footing. They
 * are facts set side by side, never a ranking or a recommendation: the tool
 * says what typical households give, what a tithe is, and what the user gave
 * last year, and leaves the choice alone (docs/giving-rules.md, the neutral
 * reference rule).
 *
 * The tax note says what the law is and computes nothing for the user's own
 * return, which would need filing status, a marginal rate and the itemizing
 * decision. A year that is not bundled is not guessed at; the note says so.
 */
final class GivingBenchmarks
{
    /**
     * Individual giving as a share of US disposable personal income, the
     * figure Giving USA publishes each June for the calendar year before.
     */
    public const TYPICAL_SHARE_PCT = 1.7;

    public const TYPICAL_SHARE_YEAR = 2025;

    public const TYPICAL_SHARE_SOURCE = 'Giving USA 2026: The Annual Report on Philanthropy for the Year 2025 (individual giving as a share of disposable personal income)';

    /** A tithe: a tenth. Stated as a convention some households follow, not a target. */
    public const TITHE_PCT = 10.0;

    /**
     * Per tax year: the deduction for cash gifts by someone who does not
     * itemize ([single, married filing jointly]), and the floor below which an
     * itemizer's gifts are not deductible, as a share of AGI.
     */
    private const TAX_YEARS = [
        2026 => [
            'non_itemizer_cash' => [1000, 2000],
            'itemizer_floor_pct' => 0.5,
            'source' => 'Public Law 119-21 (the 2025 reconciliation act), effective for tax years beginning after 31 December 2025',
        ],
    ];

    /** @return array{non_itemizer_cash: array{0: int, 1: int}, itemizer_floor_pct: float, source: string}|null */
    public static function taxYear(int $year): ?array
    {
        if (isset(self::TAX_YEARS[$year])) {
            return self::TAX_YEARS[$year];
        }

        // These provisions are permanent law, so a later year carries the
        // newest bundled figures forward; only an *earlier* year is unknown.
        $latest = max(array_keys(self::TAX_YEARS));

        return $year > $latest ? self::TAX_YEARS[$latest] + ['carried_from' => $latest] : null;
    }
}
