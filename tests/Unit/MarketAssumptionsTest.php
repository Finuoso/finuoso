<?php

namespace Tests\Unit;

use App\Enums\AssetClass;
use App\Enums\RiskProfile;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;
use PHPUnit\Framework\TestCase;

/**
 * What the asset-class table must go on being true of.
 *
 * This used to be the *calibration* guard: RiskProfile stated a return and a σ
 * per preset, the allocation table was fitted to reproduce them, and these tests
 * were the whole of that consistency. Both stated tables are gone — a preset now
 * states only where it sits on the glide path, and every figure blends from the
 * mix — so there is nothing left to reconcile and those two tests went with
 * them.
 *
 * What survives is the part that was never about calibration: the properties any
 * honest asset-class table has to have, whatever the numbers are. They are worth
 * more now than they were, because with the preset tables deleted these figures
 * are the only stated assumption left underneath every projection in the app.
 */
class MarketAssumptionsTest extends TestCase
{
    public function test_custom_sits_on_no_glide_path(): void
    {
        $this->assertNull(RiskProfile::Custom->equityShift());
        $this->assertNull(RiskProfile::Custom->allocation(0));
        $this->assertNull(RiskProfile::Custom->drawdownAllocation());
    }

    /**
     * The property that replaced the calibration tests, and the one that
     * actually matters once σ is read off a mix: a return the app can represent
     * always has a mix behind it, and volatilityForReturn() is that mix's own σ
     * rather than a second opinion about it.
     */
    public function test_a_return_resolves_to_the_volatility_of_a_real_mix(): void
    {
        foreach ([3.0, 3.5, 4.0, 5.0, 6.5, 8.0, 9.0] as $rate) {
            $sigma = RiskProfile::volatilityForReturn($rate);

            $this->assertGreaterThan(0, $sigma, $rate.'% claims no volatility');
            $this->assertLessThanOrEqual(
                AssetClass::Stocks->volatility() + 0.001,
                $sigma,
                $rate.'% bounces more than an all-stock portfolio',
            );
        }
    }

    /**
     * Outside what any mix can earn, the answer is that endpoint's own σ — which
     * is what replaced the old curve's hand-written clamps. Nothing reachable
     * earns more than all-stocks or less than all-cash.
     */
    public function test_an_unreachable_return_answers_the_endpoint_it_ran_past(): void
    {
        $this->assertEqualsWithDelta(
            AssetClass::Stocks->volatility(),
            RiskProfile::volatilityForReturn(30.0),
            0.001,
        );

        $this->assertEqualsWithDelta(
            AssetClass::Cash->volatility(),
            RiskProfile::volatilityForReturn(-3.0),
            0.001,
        );
    }

    /**
     * σ is **not** monotone in return at the low end, and that is the efficient
     * frontier rather than a defect: a small share sleeve genuinely lowers a
     * bond portfolio's variance, which is the whole content of the cross term in
     * volatilityFor(). Pinned because it looks like a bug to anyone who meets it
     * for the first time in a fan that got narrower as the rate went up.
     */
    public function test_a_little_equity_lowers_volatility_below_all_bonds(): void
    {
        $allBonds = RiskProfile::volatilityForReturn(AssetClass::Bonds->expectedReturn());
        $aLittleEquity = RiskProfile::volatilityForReturn(AssetClass::Bonds->expectedReturn() + 0.5);

        $this->assertLessThan(
            $allBonds,
            $aLittleEquity,
            'a small share sleeve should lower variance, not raise it',
        );
    }

    public function test_the_ceiling_is_the_all_stock_return(): void
    {
        $this->assertSame(AssetClass::Stocks->expectedReturn(), MarketAssumptions::ceiling());

        $this->assertEqualsWithDelta(
            MarketAssumptions::ceiling(),
            MarketAssumptions::returnFor(PortfolioAllocation::make(100, 0, 0)),
            0.0001,
        );
    }

    /**
     * The cross term is what makes a blend worth computing. Without it a 50/50
     * mix would report the weighted average of the two volatilities, which is
     * higher than any real balanced portfolio bounces.
     */
    public function test_a_mix_bounces_less_than_the_average_of_its_parts(): void
    {
        $mixed = MarketAssumptions::volatilityFor(PortfolioAllocation::make(50, 50, 0));

        $naive = 0.5 * AssetClass::Stocks->volatility() + 0.5 * AssetClass::Bonds->volatility();

        $this->assertLessThan($naive, $mixed);
    }

    public function test_a_richer_mix_earns_more_and_bounces_more(): void
    {
        $bold = PortfolioAllocation::make(100, 0, 0);
        $timid = PortfolioAllocation::make(0, 0, 100);

        $this->assertGreaterThan(MarketAssumptions::returnFor($timid), MarketAssumptions::returnFor($bold));
        $this->assertGreaterThan(MarketAssumptions::volatilityFor($timid), MarketAssumptions::volatilityFor($bold));
    }

    /**
     * Nothing depends on cash being volatile, but a zero would let an all-cash
     * account claim a certainty and a fan drawn from it would be a flat line.
     */
    public function test_no_asset_class_claims_certainty(): void
    {
        foreach (AssetClass::cases() as $class) {
            $this->assertGreaterThan(0, $class->volatility(), $class->label().' claims no volatility');
        }
    }
}
