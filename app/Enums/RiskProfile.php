<?php

namespace App\Enums;

use App\Support\Glidepath;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;

/**
 * How far off the middle of the glide path a strategy wants to sit — and
 * nothing else.
 *
 * **A preset states one thing now: a shift, in percentage points of equity.**
 * Everything a projection needs — the accumulation mix, the drawdown mix, the
 * return, the volatility — is `Glidepath` read at the user's own distance from
 * retirement and blended by `MarketAssumptions`. One stated fact, four derived
 * answers, and no ratio for the app to get quietly wrong.
 *
 * That is a reversal, and the reversal is the point. This enum used to carry
 * *four* tables: `expectedReturn()` 4.5/6.5/8.5, `volatility()` 6/10/15,
 * `postRetirementReturn()` 3.5/4.5/5.5, and `spread()` 2/3/4.5. None was ever
 * sourced. They entered on 2026-08-19 as bare match arms with one-line
 * docblocks, inside a commit message that never mentions them; σ followed nine
 * days later pegged at 3.3x the spreads; and when allocations arrived on
 * 2026-08-31 they were solved *backwards* to reproduce the returns, exactly to
 * the penny. The docblock here then argued at length that the tables must stay
 * the authority because "a formula that got the ratio wrong would be wrong
 * quietly" — sound while the mixes were fitted to the returns, since blending an
 * unvalidated mix would have been circular, and void the moment the mixes became
 * the sourced half. Held against published guidance the three fixed mixes turned
 * out not to be three risk levels at all but three points on one path, which is
 * why "Moderate" was a 65-year-old's portfolio handed to every user at every
 * age. See the allocation rule in docs/retirement-rules.md for the archaeology.
 *
 * `Current` sits on no path either: it is whatever the accounts already hold, so
 * a strategy can ask "what if I stopped at 62" without also proposing a new
 * portfolio. It resolves through RetirementAssumptions::forStrategy(), not here.
 *
 * Custom answers null and defers to the strategy's own columns. That is the
 * whole mechanism: a nullable column on retirement_strategies means "inherit",
 * so a preset needs no columns of its own and a custom strategy needs no
 * separate case in the projector.
 */
enum RiskProfile: string
{
    /** The accounts as they are invested today: changes nothing about them. */
    case Current = 'current';

    case Conservative = 'conservative';

    case Moderate = 'moderate';

    case Aggressive = 'aggressive';

    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::Current => 'Keep my current mix',
            self::Conservative => 'Conservative',
            self::Moderate => 'Moderate',
            self::Aggressive => 'Aggressive',
            self::Custom => 'Custom',
        };
    }

    /**
     * How far this profile shifts the equity share off the middle of the glide
     * path, in percentage points. Null for Custom, which sits on no path and
     * states its own mix, and for Current, which keeps the accounts'.
     *
     * The magnitude is Glidepath::TIER_SHIFT, and why it is 18 rather than a
     * rounder 15 is measured there.
     */
    public function equityShift(): ?float
    {
        return match ($this) {
            self::Conservative => -Glidepath::TIER_SHIFT,
            self::Moderate => 0.0,
            self::Aggressive => Glidepath::TIER_SHIFT,
            self::Current, self::Custom => null,
        };
    }

    /**
     * The volatility implied by a return, for a course that states no mix at
     * all.
     *
     * The current course is the reason this exists: it has no profile, only the
     * accounts' own typed rates, and a simulation still has to know how much
     * those bounce.
     *
     * **It is a solve now, not a curve.** It used to interpolate piecewise-
     * linearly through the three preset (return, σ) pairs — which cannot survive
     * those tables being deleted, and was never more than three unsourced points
     * joined by straight lines anyway. Instead: find the mix that earns this
     * return, and answer what that mix bounces. Return is *linear* in the
     * weights, so there is nothing to iterate — the mix falls out in closed
     * form, and σ is then MarketAssumptions' own blend rather than a second
     * opinion about it.
     *
     * Which mix, given that several produce any given return? The one with no
     * cash wherever that is reachable, since cash is a spending buffer rather
     * than a way to hit a rate; below the all-bond return, where a cash sleeve
     * becomes unavoidable, a bond/cash blend. That makes the answer unique and
     * makes both ends of the range fall out of the asset table rather than being
     * clamped by hand: nothing reachable earns more than all-stocks or less than
     * all-cash, so beyond either the honest answer is that endpoint's own σ. The
     * old docblock argued at length about clamping-versus-extrapolating; the
     * question stops arising once the bound is a portfolio rather than a line.
     *
     * **σ is not monotone in return here, and that is the efficient frontier
     * rather than a defect.** A little equity in an all-bond portfolio lowers
     * total variance — the cross term in MarketAssumptions::volatilityFor() is
     * what says so — so a course expected to earn slightly more than bonds alone
     * is drawn against slightly *less* σ than one earning exactly bonds. That is
     * true of real portfolios and MarketAssumptionsTest pins it in its own right.
     */
    public static function volatilityForReturn(float $returnPct): float
    {
        return MarketAssumptions::volatilityFor(self::mixForReturn($returnPct));
    }

    /**
     * The cash-free stock/bond blend earning `$returnPct`, or a bond/cash blend
     * below what bonds alone earn. Clamped to the endpoints outside the range
     * any mix can reach.
     */
    private static function mixForReturn(float $returnPct): PortfolioAllocation
    {
        $stocks = AssetClass::Stocks->expectedReturn();
        $bonds = AssetClass::Bonds->expectedReturn();
        $cash = AssetClass::Cash->expectedReturn();

        if ($returnPct >= $stocks) {
            return PortfolioAllocation::make(100, 0, 0);
        }

        if ($returnPct >= $bonds) {
            $share = ($returnPct - $bonds) / ($stocks - $bonds) * 100;

            return PortfolioAllocation::make($share, 100 - $share, 0);
        }

        if ($returnPct <= $cash) {
            return PortfolioAllocation::make(0, 0, 100);
        }

        $share = ($returnPct - $cash) / ($bonds - $cash) * 100;

        return PortfolioAllocation::make(0, $share, 100 - $share);
    }

    /**
     * The stocks/bonds/cash mix this profile proposes for somebody `$years`
     * from retirement. Null for Custom, which states its own.
     *
     * **Takes the horizon rather than answering from a table**, which is the
     * whole of this change: the same profile means a different portfolio at
     * thirty and at sixty-four, because how much market risk to run is partly a
     * question of how soon the money is needed. Glidepath owns the path and this
     * only says how far off it to sit.
     *
     * Callers pass years rather than a plan so that the one caller without a
     * plan in scope — a preview built before a situation exists — has something
     * honest to pass. There is no default: a mix with no horizon is the bug this
     * replaced, and it should be impossible to write again by accident.
     */
    public function allocation(float $years): ?PortfolioAllocation
    {
        $shift = $this->equityShift();

        return $shift === null ? null : Glidepath::at($years, $shift);
    }

    /**
     * The mix this profile lands on after retirement, and what a preset means
     * by its post-retirement return and drawdown σ.
     *
     * Horizon-free, because the landing point is defined relative to the
     * retirement date rather than to today — seven years past it, wherever that
     * falls. This is what replaced the deleted postRetirementReturn() table,
     * whose three figures were exactly the accumulation returns minus 1, 2 and 3
     * despite a docblock insisting they were "separately stated rather than
     * derived by subtracting a fixed glide".
     */
    public function drawdownAllocation(): ?PortfolioAllocation
    {
        $shift = $this->equityShift();

        return $shift === null ? null : Glidepath::landing($shift);
    }

    public function description(): string
    {
        return match ($this) {
            self::Current => 'Your accounts as they are invested today. Applying it changes none of them.',
            self::Conservative => 'Less in shares than usual for your age, and it gets safer as retirement nears. The narrowest range of outcomes, and the lowest middle.',
            self::Aggressive => 'More in shares than usual for your age, and it still gets safer as retirement nears. The highest middle, and the widest range on either side of it.',
            self::Moderate => 'The usual mix for someone your distance from retiring, shifting toward bonds and cash as it approaches.',
            self::Custom => 'Your own mix of stocks, bonds and cash — or your own rate, entered directly. Fixed, rather than moving with your age.',
        };
    }

    /** Whether the strategy leaves the investments as they are. */
    public function keepsCurrentMix(): bool
    {
        return $this === self::Current;
    }
}
