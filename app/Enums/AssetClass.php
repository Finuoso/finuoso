<?php

namespace App\Enums;

/**
 * The three things a retirement account can hold, as far as this app is willing
 * to claim to know.
 *
 * Three coarse classes rather than holdings, and the reason is what the app can
 * *honestly* find out. Full holdings would mean a ticker list and a price feed,
 * and that path fails hardest on exactly the accounts a user most needs help
 * with: a workplace plan's menu is usually collective investment trusts, which
 * have no ticker and publish no holdings, so the one input a lookup needs is
 * the one input those accounts cannot supply. A stocks/bonds/cash split, by
 * contrast, is answerable in one sitting by every kind of holder there is — an
 * ETF owner knows it, a fund fact sheet states it, a hundred individual stocks
 * is 100/0/0, and a target-date fund publishes its glide path. See the
 * allocation rule in docs/retirement-rules.md.
 *
 * **These are nominal, not real.** Every rate in the retirement engine is
 * nominal — inflation enters once, through retirement_plans.spend_growth_pct on
 * the spending side — so a real return here would be inflation counted twice
 * and the second count would be invisible.
 *
 * **They are also medians, not arithmetic means.** The engine reads a return as
 * the rate money actually grows at: ProjectionState::seed() turns it into a
 * monthly rate and both engine walks compound it, and ReturnSequence's σ²/2
 * drift exists precisely so a drawn fan is centered on that reading. Quoting an
 * arithmetic average here would inflate every projection by roughly σ²/2 —
 * about 1.4 points at the stock figure — which is the exact mistake a reader
 * makes when they type a historical-average headline into the return field, and
 * the mistake RetirementReturnOptimisticRule exists to catch.
 *
 * Both tables are explicit rather than derived from one another, the same
 * judgment RiskProfile and InsuranceLineItemLink::kinds() make: the step from
 * a bond-heavy mix to a stock-heavy one widens the range faster than it lifts
 * the middle, and a formula that got that ratio wrong would be wrong quietly.
 *
 * MarketAssumptions owns the as-of date, the sourcing note and the blend
 * arithmetic. Revising any number here is a release-commit decision, not a
 * runtime one — see the "bundled, not fetched" note there.
 */
enum AssetClass: string
{
    case Stocks = 'stocks';

    case Bonds = 'bonds';

    case Cash = 'cash';

    public function label(): string
    {
        return match ($this) {
            self::Stocks => 'Stocks',
            self::Bonds => 'Bonds',
            self::Cash => 'Cash',
        };
    }

    /**
     * What the user is being asked to count under this heading.
     *
     * Written as instructions rather than definitions, because the field this
     * appears under is asking somebody to read a fund fact sheet and split one
     * balance three ways. "Equities" is the correct word and the wrong one.
     */
    public function description(): string
    {
        return match ($this) {
            self::Stocks => 'Share funds, index funds, individual shares, and the stock portion of a target-date fund.',
            self::Bonds => 'Bond funds, fixed income, and the bond portion of a target-date fund.',
            self::Cash => 'Money market funds, stable value funds, and anything simply sitting as cash.',
        };
    }

    /**
     * The long-run nominal annual return assumed for this class, as a median.
     *
     * Deliberately below raw long-run history — US shares have returned roughly
     * 10% nominal since 1928 — and above the most pessimistic published
     * forward-looking assumptions, which currently put the next decade of US
     * equities nearer 4-6%. That bracket is the whole of the justification, and
     * the middle of it is a judgment.
     *
     * **These used to be calibrated rather than judged, and that support is
     * gone.** Until 2026-08 the figures were solved backwards so each RiskProfile
     * preset's allocation would reproduce the return that preset quoted — which
     * is why they landed on round 9/4/3 exactly, and why MarketAssumptionsTest
     * used to guard the fit. Those preset tables no longer exist, so nothing
     * pins these but the bracket above. They are now the only stated assumption
     * underneath every projection in the app, which makes them worth more
     * scrutiny than they have ever had, not less.
     *
     * The magnitudes were deliberately left untouched when that support was
     * removed, so "the presets changed" and "every projection changed" would not
     * arrive in one release and be impossible to tell apart. Revising them is a
     * separate decision, taken on its own.
     */
    public function expectedReturn(): float
    {
        return match ($this) {
            self::Stocks => 9.0,
            self::Bonds => 4.0,
            self::Cash => 3.0,
        };
    }

    /**
     * The annual standard deviation of returns, in percentage points.
     *
     * The bond figure is a broad-market one — duration and credit included, not
     * a short-dated government ladder — which is why it is higher than an
     * aggregate-index number would suggest.
     *
     * It was also, candidly, the most *fitted* number in this table: a
     * Conservative preset holding only 15% shares could not reach its stated σ
     * of 6 on a calmer bond assumption, and that preset's σ was the fixed point
     * rather than this class's. The preset σ table was deleted in 2026-08, so
     * the broad-market reading is now the only thing holding this figure up —
     * a weaker footing than it had, and worth knowing before treating it as
     * settled.
     *
     * Cash is given a small non-zero σ rather than exactly zero. Nothing depends
     * on it being positive, but a zero would make an all-cash account claim a
     * certainty that a Monte Carlo fan would then draw as a flat line, and the
     * one thing this table must never do is manufacture confidence.
     */
    public function volatility(): float
    {
        return match ($this) {
            self::Stocks => 16.5,
            self::Bonds => 8.0,
            self::Cash => 1.0,
        };
    }
}
