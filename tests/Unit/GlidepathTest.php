<?php

namespace Tests\Unit;

use App\Enums\AssetClass;
use App\Enums\RiskProfile;
use App\Models\RetirementPlan;
use App\Support\Glidepath;
use App\Support\MarketAssumptions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The path itself, and the properties it must keep whatever the anchors move to.
 *
 * Two kinds of test here, deliberately mixed. The anchor tests pin the *numbers*
 * against the published guidance they were blended from, so revising them is a
 * decision somebody has to make on purpose. The property tests pin the *shape* —
 * monotone, ordered, summing to 100 — and would survive a revision, which is
 * what makes them the ones that catch a mistake rather than a change of mind.
 *
 * A Laravel TestCase rather than a plain one, unlike MarketAssumptionsTest
 * beside it: yearsToRetirement() takes a RetirementPlan, and an Eloquent model
 * cannot be constructed without a booted app even when nothing is saved. No
 * RefreshDatabase, since nothing here touches the database.
 */
class GlidepathTest extends TestCase
{
    /**
     * The published anchors this path is blended from: Vanguard holds 90%
     * equity in early accumulation, 50% at the target date and lands at 30%
     * about seven years later.
     */
    public function test_the_middle_path_reproduces_its_published_anchors(): void
    {
        $this->assertSame('90/10/0', Glidepath::at(25)->shorthand(), 'early accumulation');
        $this->assertSame('50/40/10', Glidepath::at(0)->shorthand(), 'at the target date');
        $this->assertSame('30/50/20', Glidepath::landing()->shorthand(), 'the landing point');
    }

    /**
     * The four rows of the table in docs/retirement-rules.md, which is the
     * document this is the source of truth for. If these move, that moves.
     */
    public function test_every_preset_lands_where_the_rule_doc_says(): void
    {
        $expected = [
            // years => [conservative, moderate, aggressive]
            25 => ['72/28/0', '90/10/0', '100/0/0'],
            10 => ['48/52/0', '66/34/0', '84/16/0'],
            0 => ['32/58/10', '50/40/10', '68/22/10'],
            -7 => ['12/68/20', '30/50/20', '48/32/20'],
        ];

        foreach ($expected as $years => $mixes) {
            foreach ([RiskProfile::Conservative, RiskProfile::Moderate, RiskProfile::Aggressive] as $i => $profile) {
                $this->assertSame(
                    $mixes[$i],
                    $profile->allocation($years)?->shorthand(),
                    $profile->label().' at '.$years.' years out',
                );
            }
        }
    }

    /**
     * The measurement that set TIER_SHIFT to 18 rather than a rounder 15: the
     * presets have to be far enough apart that switching between them visibly
     * changes the answer. At ±15 the top two sat 0.25 points apart at long
     * horizons, which is nothing.
     *
     * Checked away from the plateau, where Aggressive clamps at all-stocks and
     * the gap necessarily narrows — that clamp is tested on its own below.
     */
    public function test_adjacent_presets_are_meaningfully_far_apart(): void
    {
        foreach ([10, 5, 0, -5] as $years) {
            $rates = array_map(
                fn (RiskProfile $p) => MarketAssumptions::returnFor($p->allocation($years)),
                [RiskProfile::Conservative, RiskProfile::Moderate, RiskProfile::Aggressive],
            );

            $this->assertEqualsWithDelta(0.90, $rates[1] - $rates[0], 0.01, 'conservative to moderate at '.$years);
            $this->assertEqualsWithDelta(0.90, $rates[2] - $rates[1], 0.01, 'moderate to aggressive at '.$years);
        }
    }

    /** Nothing is more equity than all equity. */
    public function test_the_boldest_preset_clamps_at_all_stocks(): void
    {
        $this->assertSame('100/0/0', RiskProfile::Aggressive->allocation(25)?->shorthand());
        $this->assertSame('100/0/0', RiskProfile::Aggressive->allocation(40)?->shorthand());
    }

    /**
     * The property that makes it a glide path at all. Checked on every preset,
     * because a tier shift large enough to hit a clamp could flatten or invert
     * the descent without touching the middle path.
     */
    public function test_equity_never_rises_as_retirement_approaches(): void
    {
        foreach ([-Glidepath::TIER_SHIFT, 0.0, Glidepath::TIER_SHIFT] as $shift) {
            $previous = 101.0;

            for ($years = 40; $years >= -20; $years--) {
                $equity = Glidepath::at($years, $shift)->weight(AssetClass::Stocks);

                $this->assertLessThanOrEqual(
                    $previous + 0.001,
                    $equity,
                    'equity rose between '.($years + 1).' and '.$years.' years out at shift '.$shift,
                );

                $previous = $equity;
            }
        }
    }

    /** A bolder preset holds more shares than a milder one, at every horizon. */
    public function test_the_presets_stay_in_order_at_every_horizon(): void
    {
        for ($years = 40; $years >= -20; $years--) {
            $shares = array_map(
                fn (RiskProfile $p) => $p->allocation($years)->weight(AssetClass::Stocks),
                [RiskProfile::Conservative, RiskProfile::Moderate, RiskProfile::Aggressive],
            );

            $this->assertLessThanOrEqual($shares[1], $shares[0], 'at '.$years.' years out');
            $this->assertLessThanOrEqual($shares[2], $shares[1], 'at '.$years.' years out');
        }
    }

    /**
     * PortfolioAllocation normalizes on construction, so a mix that did not add
     * up would be silently rescaled rather than throwing — which would hide a
     * clamp driving one share negative. Checked against the raw weights.
     */
    public function test_no_share_is_negative_and_they_always_total_one_hundred(): void
    {
        foreach ([-Glidepath::TIER_SHIFT, 0.0, Glidepath::TIER_SHIFT] as $shift) {
            for ($years = 40; $years >= -20; $years--) {
                $mix = Glidepath::at($years, $shift);
                $total = 0.0;

                foreach (AssetClass::cases() as $class) {
                    $weight = $mix->weight($class);
                    $this->assertGreaterThanOrEqual(0, $weight, $class->label().' at '.$years.' years, shift '.$shift);
                    $total += $weight;
                }

                $this->assertEqualsWithDelta(100.0, $total, 0.01, 'at '.$years.' years, shift '.$shift);
            }
        }
    }

    /**
     * Cash is a near-term spending buffer, so it is absent while withdrawals are
     * far off — the reason it is keyed to the horizon rather than to the equity
     * share. A *young* conservative investor holds bonds, not cash.
     */
    public function test_cash_appears_only_as_withdrawals_approach(): void
    {
        $this->assertSame(
            0.0,
            RiskProfile::Conservative->allocation(20)->weight(AssetClass::Cash),
            'a cautious investor twenty years out holds no cash',
        );

        $this->assertGreaterThan(
            0,
            RiskProfile::Aggressive->allocation(0)->weight(AssetClass::Cash),
            'even a bold investor at retirement holds a buffer',
        );
    }

    /**
     * Keyed on years to retirement rather than on age, which is what makes it
     * right for somebody retiring at 55 or 70 rather than assuming 65.
     */
    public function test_the_horizon_follows_the_retirement_age_the_user_chose(): void
    {
        $early = $this->plan(birthYear: 1990, retireAt: 55);
        $late = $this->plan(birthYear: 1990, retireAt: 70);

        $this->assertLessThan(
            Glidepath::yearsToRetirement($late),
            Glidepath::yearsToRetirement($early),
            'retiring earlier is fewer years away',
        );
    }

    /** Past the retirement date the horizon goes negative rather than flooring. */
    public function test_the_horizon_runs_past_the_retirement_date(): void
    {
        $retired = $this->plan(birthYear: 1950, retireAt: 65);

        $this->assertLessThan(0, Glidepath::yearsToRetirement($retired));
    }

    private function plan(int $birthYear, int $retireAt): RetirementPlan
    {
        return (new RetirementPlan)->forceFill([
            'birth_date' => Carbon::create($birthYear, 1, 1),
            'target_retirement_age' => $retireAt,
        ]);
    }
}
