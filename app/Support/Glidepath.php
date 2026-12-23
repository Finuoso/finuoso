<?php

namespace App\Support;

use App\Models\RetirementPlan;
use Illuminate\Support\Carbon;

/**
 * How a portfolio's mix should move as retirement approaches, and how far a
 * stated appetite for risk shifts that whole path up or down.
 *
 * **This exists because the three risk presets were never three risk levels.**
 * Until 2026-08 `RiskProfile` stated one fixed mix per preset — 90/10/0,
 * 50/50/0, 15/60/25 — and every user got the same one whatever their age. Held
 * against published guidance those three turn out to be *points on a single
 * glide path* rather than rungs on a risk ladder: 90/10 is what Vanguard's
 * target-date path holds at **25**, 50/50 is what it holds at **65**, and
 * 15/60/25 is roughly what Schwab suggests at **80+**. So "Moderate" was
 * calibrated to a 65-year-old and handed to everybody, which is exactly why it
 * read as far too conservative for anyone still working. See the allocation rule
 * in docs/retirement-rules.md.
 *
 * The fix is to state the path once and read it at the user's own distance from
 * retirement, leaving the preset to say only how far off that path they want to
 * sit.
 *
 * **Keyed on years-to-retirement, never on age.** A path keyed on age silently
 * assumes everyone stops at 65, and this app lets them state otherwise —
 * `target_retirement_age` is a field. Somebody retiring at 55 is forty years
 * from *their* retirement at 15, not at 25, and the mix should follow the plan
 * they actually made.
 *
 * **Bundled, dated and blended, never fetched**, on exactly the reasoning
 * MarketAssumptions sets out at length: these are decade-scale assumptions, they
 * move slower than the release cadence, and stating our own figure avoids
 * redistributing a vendor's published one. asOf() is here so a screen can say
 * how old it is rather than presenting it as timeless.
 */
final class Glidepath
{
    /**
     * The share held in equities, as [years to retirement, percent].
     *
     * Descending in x, read by interpolate() below and **clamped flat at both
     * ends**: 90 while retirement is more than 25 years off, 30 once it is seven
     * years past. Between those it is piecewise linear.
     *
     * The shape is Vanguard's published target-date path, which holds 90% equity
     * through the early accumulation years, declines to 50% at the target date,
     * and lands at 30% about seven years later. Fidelity's runs hotter through
     * retirement and Schwab's age bands sit close to the same line; this is the
     * middle of the three rather than any one of them.
     *
     * The plateau matters as much as the slope. A twenty-five-year horizon is
     * long enough that the sequence of returns has time to average out, so there
     * is nothing for a lower equity share to buy — which is why the path is flat
     * out there rather than sloping gently all the way back to birth.
     */
    private const EQUITY = [[25.0, 90.0], [0.0, 50.0], [-7.0, 30.0]];

    /**
     * The share held in cash, same units.
     *
     * **Keyed to the horizon rather than to the equity share, and that is the
     * reason rather than a curve fit.** Cash is a near-term spending buffer: it
     * exists to cover withdrawals that are close enough that selling into a bad
     * market would hurt. So it appears only once withdrawals are within about
     * five years, and it grows as the pot starts being drawn down.
     *
     * The consequence worth noticing is that a *young* conservative investor
     * holds bonds rather than cash. That is right, and a rule keyed to the
     * equity share instead would have got it wrong: being cautious at thirty is
     * a statement about volatility, not about needing the money next year.
     */
    private const CASH = [[5.0, 0.0], [0.0, 10.0], [-7.0, 20.0]];

    /**
     * How far a preset shifts the equity share off the middle path, in
     * percentage points.
     *
     * **Measured rather than chosen.** The obvious rounder ±15 was tried first
     * and rejected: with equities capped at 100 it left the top two presets
     * 0.25 points of expected return apart at long horizons, so switching from
     * Moderate to Aggressive at thirty visibly did nothing. ±18 gives a uniform
     * 0.90-point gap between adjacent presets at every horizon.
     *
     * The one place that uniformity breaks is the far-out plateau, where
     * Aggressive clamps at 100/0/0 — nothing is more equity than all equity.
     * That clamp lands on a real published portfolio rather than an invented
     * one; it is Fidelity's own most aggressive target mix.
     */
    public const TIER_SHIFT = 18.0;

    /**
     * Where the path stops descending: seven years past the retirement date.
     *
     * Also what a preset means by its *post-retirement* mix, which is what lets
     * RiskProfile answer a drawdown allocation without a second table. A pot
     * seven years into drawdown has stopped gliding and is simply being spent.
     */
    public const LANDING_YEARS = -7.0;

    /**
     * When this path was last reviewed. Bump with the anchors, never alone.
     */
    public static function asOf(): string
    {
        return '2026-08';
    }

    /**
     * Where it comes from, in one sentence a screen can print.
     *
     * Names the families it is blended from rather than reproducing any one of
     * them. That is the same posture MarketAssumptions takes and for the same
     * reason: a blend stated as our own is an assumption we own, while a
     * vendor's published path reproduced verbatim is their document.
     */
    public static function source(): string
    {
        return 'Blended from published target-date and model-portfolio guidance '
            .'(Vanguard, Fidelity, Schwab), stated as our own assumption. '
            .'Reviewed annually; it describes decades, not any one year.';
    }

    /**
     * Years until this plan's retirement date, negative once it has passed.
     *
     * Deliberately **not** RetirementProjector::monthsToRetirement() over twelve,
     * even though that is the app's usual answer to this question: that method
     * floors at zero, because a projection has no negative months to walk. A
     * glide path is the one caller that genuinely needs the other side of the
     * date, since the descent continues for seven years past it.
     */
    public static function yearsToRetirement(RetirementPlan $plan, ?Carbon $today = null): float
    {
        $today ??= UserClock::today();

        $ageMonths = (int) $plan->birth_date->diffInMonths($today);

        return ((float) $plan->target_retirement_age * 12 - $ageMonths) / 12;
    }

    /**
     * The mix this path holds `$years` from retirement, shifted by `$equityShift`
     * percentage points of equity.
     *
     * Cash is taken from the path unshifted and the shift lands entirely on the
     * equity/bond split. That is deliberate: the preset says how much market
     * risk somebody wants, and how much *spending buffer* they need is a fact
     * about when they will spend it. A cautious sixty-five-year-old and a bold
     * one both have the same first year of withdrawals to cover.
     */
    public static function at(float $years, float $equityShift = 0.0): PortfolioAllocation
    {
        $cash = self::interpolate($years, self::CASH);

        // Clamped against what is actually left after the buffer, so a large
        // shift can never drive bonds negative — at the landing point the cash
        // sleeve is a fifth of the pot and equity cannot have the rest twice.
        $equity = max(0.0, min(
            100.0 - $cash,
            self::interpolate($years, self::EQUITY) + $equityShift,
        ));

        // Equity and cash are rounded first and bonds takes the exact remainder,
        // rather than all three being rounded independently. Independently, a
        // path landing on 48.5 and 51.5 rounds to 49 and 52 and states 101% of a
        // portfolio; PortfolioAllocation would then normalize it back and every
        // share would come out fractionally off the figure printed beside it.
        $equity = round($equity);
        $cash = round($cash);

        return PortfolioAllocation::make($equity, 100.0 - $equity - $cash, $cash);
    }

    /**
     * The mix this path lands on and holds, for a given shift — what a preset
     * means by "after retirement".
     */
    public static function landing(float $equityShift = 0.0): PortfolioAllocation
    {
        return self::at(self::LANDING_YEARS, $equityShift);
    }

    /**
     * Piecewise linear between the anchors that straddle `$x`, clamped flat
     * outside them.
     *
     * Anchors run **descending** in x, which reads the way the path is spoken
     * about — "twenty-five years out, then at retirement, then seven years
     * after".
     *
     * Clamping rather than extrapolating at both ends is the same judgment
     * RiskProfile::volatilityForReturn() used to make about its own curve, and
     * for the same reason: past either end the line keeps going somewhere no
     * real portfolio follows. Extending the descent would have a pot reach zero
     * equity around eighteen years into retirement, which no published path
     * does.
     *
     * @param  list<array{0: float, 1: float}>  $anchors
     */
    private static function interpolate(float $x, array $anchors): float
    {
        if ($x >= $anchors[0][0]) {
            return $anchors[0][1];
        }

        $last = count($anchors) - 1;

        if ($x <= $anchors[$last][0]) {
            return $anchors[$last][1];
        }

        for ($i = 1; $i <= $last; $i++) {
            [$x0, $y0] = $anchors[$i - 1];
            [$x1, $y1] = $anchors[$i];

            if ($x >= $x1) {
                return $y1 + ($y0 - $y1) * (($x - $x1) / ($x0 - $x1));
            }
        }

        return $anchors[$last][1];
    }
}
