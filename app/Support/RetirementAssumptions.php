<?php

namespace App\Support;

use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use Illuminate\Support\Carbon;

/**
 * Everything a retirement projection needs that is not an account balance.
 *
 * A value object rather than five parameters because the engine has two entry
 * points — simulate() walks month by month, basis() returns the affine triple —
 * and they must be given *identical* assumptions or the guard test comparing
 * them proves nothing. One object passed to both is what makes that
 * structurally true rather than a convention.
 *
 * Resolving a strategy's inheritance happens here, once, in forStrategy(). The
 * chain is: the strategy's own column, then its risk profile, then the
 * situation. Every other caller receives the answer already resolved.
 */
final class RetirementAssumptions
{
    private function __construct(
        /** Months from today until contributions stop. */
        public readonly int $monthsToRetirement,
        /** Months from today until the far end of the horizon. */
        public readonly int $horizonMonths,
        /**
         * A single nominal annual return applied to every account while
         * contributing, or null to use each account's own expected_return_pct.
         * Null is the current course: the accounts describe real investments
         * and their own rates are the best statement of what they earn.
         */
        public readonly ?float $returnPct,
        /**
         * The nominal annual return after the retirement date, applied to the
         * pot as a whole.
         */
        public readonly float $postRetirementReturnPct,
        /** Annual growth applied to retirement spending. */
        public readonly float $spendGrowthPct,
        /**
         * The effective income tax rate on withdrawals from pre-tax accounts,
         * applied as those accounts merge into the pot (ProjectionState::merge()).
         * Zero leaves every balance whole, which is what a caller that states
         * no plan gets.
         */
        public readonly float $retirementTaxPct = 0.0,
    ) {}

    public static function make(
        int $monthsToRetirement,
        int $horizonMonths,
        ?float $returnPct,
        float $postRetirementReturnPct,
        float $spendGrowthPct,
        float $retirementTaxPct = 0.0,
    ): self {
        return new self(
            monthsToRetirement: max(0, $monthsToRetirement),
            // The horizon can never end before contributions stop, or the
            // accumulation half would be cut off mid-curve.
            horizonMonths: max(max(0, $monthsToRetirement), $horizonMonths),
            returnPct: $returnPct,
            postRetirementReturnPct: $postRetirementReturnPct,
            spendGrowthPct: $spendGrowthPct,
            retirementTaxPct: max(0.0, min(100.0, $retirementTaxPct)),
        );
    }

    /**
     * The current course: the accounts exactly as they stand, the situation's
     * own retirement age, and no return override.
     *
     * The post-retirement return comes from the situation's stated drawdown mix
     * when there is one. Without it, it falls back to the balance-weighted
     * average of the accounts' own rates — assuming the allocation does not
     * change at retirement, which is a real choice and a common one, rather than
     * inventing a glide the user never asked for. That fallback is what the
     * column's null means, so a situation that says nothing behaves exactly as
     * it did before the column existed.
     */
    public static function forCurrentCourse(
        RetirementPlan $plan,
        int $monthsToRetirement,
        int $horizonMonths,
        float $blendedReturnPct,
    ): self {
        $drawdownMix = $plan->drawdownMix;

        return self::make(
            monthsToRetirement: $monthsToRetirement,
            horizonMonths: $horizonMonths,
            returnPct: null,
            postRetirementReturnPct: $drawdownMix
                ? MarketAssumptions::returnFor($drawdownMix)
                : $blendedReturnPct,
            spendGrowthPct: (float) $plan->spend_growth_pct,
            retirementTaxPct: (float) $plan->retirement_tax_rate_pct,
        );
    }

    /**
     * One strategy's assumptions, with every inheritance already resolved.
     *
     * This used to take a $rateShift, which moved both returns by a fixed number
     * of percentage points: it was how the two edges of the best/worst-case band
     * were built, each an ordinary fixed-rate path rather than a percentile. The
     * band was replaced by the Monte Carlo fan in 2026-08 and the parameter had
     * no caller left. It is gone rather than kept "in case" — a knob that shifts
     * every rate in a projection is not something to leave loaded, and a fan
     * drawn from σ is the supported way to ask what a worse market does.
     *
     * Both figures are floored at zero. A negative monthly rate would make the
     * annuity denominators misbehave, and the engine's i <= 0 branch already
     * means "no growth".
     *
     * A strategy that keeps the current mix *is* the current course at its own
     * retirement date, after-retirement mix included, so it resolves there
     * rather than through getters that would answer null and land on 0%.
     */
    public static function forStrategy(
        RetirementStrategy $strategy,
        RetirementPlan $plan,
        int $monthsToRetirement,
        int $horizonMonths,
        float $blendedReturnPct,
    ): self {
        if ($strategy->risk_profile->keepsCurrentMix()) {
            return self::forCurrentCourse($plan, $monthsToRetirement, $horizonMonths, $blendedReturnPct);
        }

        // The horizon this strategy's own retirement age implies, which is not
        // necessarily the situation's: a strategy that moves the date moves
        // where it sits on the glide path too, and so moves its own mix.
        $years = $monthsToRetirement / 12;

        $expected = $strategy->expectedReturn($years);
        $post = $strategy->postRetirementReturn($years);

        return self::make(
            monthsToRetirement: $monthsToRetirement,
            horizonMonths: $horizonMonths,
            returnPct: $expected === null ? null : max(0.0, $expected),
            postRetirementReturnPct: max(0.0, $post ?? $expected ?? 0.0),
            spendGrowthPct: (float) $plan->spend_growth_pct,
            retirementTaxPct: (float) $plan->retirement_tax_rate_pct,
        );
    }

    /**
     * Months from today to the retirement age this set assumes, given a
     * different age than the situation's own.
     */
    public static function monthsToAge(RetirementPlan $plan, int $age, ?Carbon $today = null): int
    {
        $today ??= UserClock::today();
        $ageMonths = (int) $plan->birth_date->diffInMonths($today);

        return max(0, $age * 12 - $ageMonths);
    }

    /** The number of whole years the horizon spans, inclusive of year zero. */
    public function yearCount(): int
    {
        return (int) ceil($this->horizonMonths / 12) + 1;
    }

    /**
     * Where retirement falls on the year axis, as a fraction — 12.5 means
     * halfway through the thirteenth year. A float because the marker has to
     * land on the actual date, and rounding it to a year boundary would put the
     * line up to six months away from the kink it is pointing at.
     */
    public function retirementOffset(): float
    {
        return $this->monthsToRetirement / 12;
    }
}
