<?php

namespace App\Support;

use App\Enums\AssetClass;

/**
 * What a stated allocation is expected to earn, and how much it is expected to
 * bounce.
 *
 * **Bundled and versioned, never fetched.** These are long-horizon assumptions,
 * not prices: they move slower than this app's release cadence, so a yearly bump
 * in a release commit is the right mechanism and a scheduled fetch is not. The
 * app owns no outbound HTTP integration at all today — no client, no scheduler,
 * no retry or timeout policy, no fixture convention for a remote call in the
 * test suite — and standing all of that up to track a number that changes
 * annually would be the tail wagging the dog. Stating our own cited assumption
 * also avoids redistributing a vendor's published forecast, which is a
 * licensing question that a bundled figure simply does not raise.
 *
 * The consequence to accept: these numbers go stale silently. asOf() exists so
 * a screen can say how old they are rather than presenting them as timeless.
 *
 * The correlation between shares and bonds is the one number here that is not a
 * per-class property, and it is deliberately a single scalar rather than a
 * matrix. Cash is treated as uncorrelated with both, which is close enough to
 * true to not be worth a third parameter, and the resulting quadratic form is
 * three terms and one cross term rather than a matrix multiply nobody can read.
 *
 * A low positive figure rather than the negative one a reader might expect from
 * the 2000s: shares and bonds fell together in 2022, and an assumption that they
 * reliably hedge each other is exactly the sort of confident wrong answer the
 * retirement page is being rebuilt to stop making.
 */
final class MarketAssumptions
{
    /**
     * The assumed correlation between stock and bond returns.
     */
    public const STOCK_BOND_CORRELATION = 0.15;

    /**
     * When these figures were last reviewed. Bump with the table, never alone.
     */
    public static function asOf(): string
    {
        return '2026-08';
    }

    /**
     * Where the figures come from, in one sentence a settings page can print.
     *
     * It names what informed them now. It used to say "long-run asset-class
     * averages, tempered toward published forward-looking assumptions" and name
     * nobody, while the code comment beside it and the rule doc both used the
     * word *cited* — which overstated what was there, since nothing in this repo
     * cited anything. Naming the families a figure was weighed against is not
     * the same as reproducing their published numbers, and it is what the
     * licensing argument in the class docblock actually permits.
     */
    public static function source(): string
    {
        return 'Long-run asset-class history, tempered toward the forward-looking assumptions '
            .'published by Vanguard, Fidelity and Schwab, and stated as our own. '
            .'Reviewed annually; they describe decades, not any one year.';
    }

    /**
     * The nominal annual return a mix is expected to compound at.
     *
     * A plain weighted mean, which is correct for the *arithmetic* of a
     * rebalanced portfolio and is what the engine wants: every rate in the
     * projection is read as the rate money actually grows at, and the class
     * figures are already stated as medians on that basis. See AssetClass.
     */
    public static function returnFor(PortfolioAllocation $allocation): float
    {
        $total = 0.0;

        foreach (AssetClass::cases() as $class) {
            $total += $allocation->share($class) * $class->expectedReturn();
        }

        return round($total, 4);
    }

    /**
     * The annual standard deviation a mix is expected to show.
     *
     * σ² = Σ wᵢ²σᵢ² + 2·w_stocks·w_bonds·ρ·σ_stocks·σ_bonds, with cash taken as
     * uncorrelated. Diversification lives entirely in that cross term, which is
     * why it cannot be dropped: without it a 50/50 mix would report the weighted
     * average of two volatilities, which is strictly higher than any real
     * balanced portfolio bounces, and the Monte Carlo fan drawn from it would be
     * visibly too wide.
     */
    public static function volatilityFor(PortfolioAllocation $allocation): float
    {
        $variance = 0.0;

        foreach (AssetClass::cases() as $class) {
            $variance += ($allocation->share($class) * $class->volatility()) ** 2;
        }

        $variance += 2
            * $allocation->share(AssetClass::Stocks)
            * $allocation->share(AssetClass::Bonds)
            * self::STOCK_BOND_CORRELATION
            * AssetClass::Stocks->volatility()
            * AssetClass::Bonds->volatility();

        return round(sqrt(max(0.0, $variance)), 4);
    }

    /**
     * The most any mix of these three classes can be expected to earn — an
     * all-stock portfolio, since stocks are the highest of the three.
     *
     * This is the *ceiling argument*, and it is what licenses a warning about a
     * typed rate. The app is not saying a number is unlikely, which would be a
     * matter of taste; it is saying no allocation it can represent produces it.
     * A cataloged rule of this family (4.15 implausible-history) was rejected
     * for lacking exactly that footing.
     */
    public static function ceiling(): float
    {
        return max(array_map(
            fn (AssetClass $class) => $class->expectedReturn(),
            AssetClass::cases(),
        ));
    }
}
