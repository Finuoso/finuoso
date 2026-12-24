<?php

namespace Tests\Unit;

use App\Portfolio\RebalanceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The portfolio arithmetic (docs/portfolio-rules.md): drift against target,
 * the threshold, the sell list, sleeves, cash, and the overview's split. Every
 * symbol and figure here is invented.
 */
class RebalanceCalculatorTest extends TestCase
{
    private RebalanceCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new RebalanceCalculator;
    }

    private function holding(string $symbol, float $shares, float $price, float $target, string $class = 'stocks', string $sleeve = 'Stocks', ?float $cost = null): array
    {
        return ['id' => $symbol, 'sleeve' => $sleeve, 'asset_class' => $class, 'symbol' => $symbol, 'name' => "{$symbol} fund",
            'shares' => $shares, 'price' => $price, 'cost_per_share' => $cost, 'target_pct' => $target];
    }

    public function test_a_holding_past_the_threshold_is_traded_back_to_target(): void
    {
        $r = $this->calc->account([
            $this->holding('TSTA', 55, 100, 60),                       // 55% of 10,000, aiming for 60%
            $this->holding('TSTB', 400, 10, 35, 'bonds', 'Bonds'),     // 40%, aiming for 35%
        ], 500, 2.0);

        $this->assertSame(10000.0, $r->total);
        [$a, $b] = $r->lines;

        $this->assertEqualsWithDelta(0.55, $a->actual, 1e-12);
        $this->assertEqualsWithDelta(0.05, $a->drift, 1e-12);
        $this->assertTrue($a->trade);
        $this->assertSame(500.0, $a->tradeAmount);
        $this->assertEqualsWithDelta(5.0, $a->tradeShares, 1e-9);
        $this->assertSame(5, $a->wholeShares);

        $this->assertTrue($b->trade);
        $this->assertSame(-500.0, $b->tradeAmount);
        $this->assertSame(-50, $b->wholeShares);

        $this->assertSame(500.0, $r->buys);
        $this->assertSame(500.0, $r->sells);
        $this->assertSame(500.0, $r->cashAfter);
        $this->assertEqualsWithDelta(0.05, $r->cashTarget, 1e-12);
        $this->assertEqualsWithDelta(0.05, $r->cashActual, 1e-12);
        $this->assertCount(2, $r->trades());
    }

    public function test_a_drift_inside_the_threshold_is_left_alone(): void
    {
        $r = $this->calc->account([$this->holding('TSTA', 585, 10, 60)], 4150, 2.0); // 58.5% vs 60%

        $this->assertFalse($r->lines[0]->trade);
        $this->assertSame(0.0, $r->lines[0]->tradeAmount);
        $this->assertSame([], $r->trades());
    }

    public function test_the_threshold_is_strictly_more_than(): void
    {
        // Exactly 2 points off with a 2-point threshold: not yet worth a trade.
        $r = $this->calc->account([$this->holding('TSTA', 58, 100, 60)], 4200, 2.0);

        $this->assertFalse($r->lines[0]->trade);
    }

    public function test_a_zero_target_is_the_sell_list_and_is_sold_in_full(): void
    {
        $r = $this->calc->account([
            $this->holding('TSTA', 90, 100, 90),
            $this->holding('TSTX', 12.5, 40, 0),   // 500, 5% of the account, being sold out of
        ], 500, 10.0);

        $x = $r->lines[1];
        $this->assertTrue($x->selling);
        $this->assertTrue($x->trade);
        $this->assertSame(-500.0, $x->tradeAmount);
        $this->assertSame(-12, $x->wholeShares);
        $this->assertEqualsWithDelta(-12.5, $x->tradeShares, 1e-9);
        $this->assertCount(1, $r->sellList());
        // The sell list is not a sleeve.
        $this->assertSame(['Stocks'], array_keys($r->sleeves));
    }

    public function test_sleeves_sum_their_holdings_and_the_split_counts_cash_with_bonds(): void
    {
        $r = $this->calc->account([
            $this->holding('TSTA', 40, 100, 40),
            $this->holding('TSTB', 200, 10, 20),
            $this->holding('TSTC', 300, 10, 30, 'bonds', 'Bonds'),
        ], 1000, 2.0);

        $this->assertEqualsWithDelta(0.60, $r->sleeves['Stocks']['target'], 1e-12);
        $this->assertEqualsWithDelta(0.60, $r->sleeves['Stocks']['actual'], 1e-12);
        $this->assertSame(6000.0, $r->sleeves['Stocks']['value']);
        $this->assertSame(6000.0, $r->stocks);
        $this->assertSame(4000.0, $r->bondsAndCash);
        $this->assertEqualsWithDelta(0.10, $r->cashTarget, 1e-12);
    }

    public function test_targets_past_one_hundred_percent_are_flagged(): void
    {
        $r = $this->calc->account([$this->holding('TSTA', 1, 100, 70), $this->holding('TSTB', 1, 100, 40)], 0, 2.0);

        $this->assertTrue($r->overTarget());
        $this->assertSame(0.0, $r->cashTarget);
    }

    public function test_cash_after_is_the_cash_less_buys_plus_sales(): void
    {
        $r = $this->calc->account([$this->holding('TSTA', 50, 100, 100)], 5000, 2.0);

        $this->assertSame(5000.0, $r->lines[0]->tradeAmount);
        $this->assertSame(0.0, $r->cashAfter);

        // Targets that add up to 110% ask for more than the account holds.
        $short = $this->calc->account([$this->holding('TSTA', 50, 100, 70), $this->holding('TSTB', 0, 50, 40)], 0, 2.0);
        $this->assertSame(2000.0, $short->buys);
        $this->assertSame(1500.0, $short->sells);
        $this->assertSame(-500.0, $short->cashAfter);
    }

    public function test_gain_needs_a_cost(): void
    {
        $r = $this->calc->account([
            $this->holding('TSTA', 10, 120, 50, cost: 100),
            $this->holding('TSTB', 10, 120, 50),
        ], 0, 2.0);

        $this->assertSame(200.0, $r->lines[0]->gain);
        $this->assertEqualsWithDelta(0.20, $r->lines[0]->gainPct, 1e-12);
        $this->assertNull($r->lines[1]->gain);
        $this->assertNull($r->lines[1]->gainPct);
    }

    public function test_an_empty_account_has_no_shares_to_divide_by(): void
    {
        $r = $this->calc->account([$this->holding('TSTA', 0, 100, 50)], 0, 2.0);

        $this->assertSame(0.0, $r->total);
        $this->assertFalse($r->lines[0]->trade);
        $this->assertSame(0.0, $r->cashActual);
    }

    public function test_the_overview_splits_by_group_and_says_what_to_move(): void
    {
        $a = $this->calc->account([$this->holding('TSTA', 70, 100, 70), $this->holding('TSTB', 300, 10, 30, 'bonds', 'Bonds')], 0, 2.0);
        $b = $this->calc->account([$this->holding('TSTA', 100, 100, 100)], 0, 2.0);

        $o = $this->calc->overview([
            ['name' => 'Retirement Account 1', 'group' => 'Retirement', 'rebalance' => $a],
            ['name' => 'Brokerage A', 'group' => null, 'rebalance' => $b],
        ], 80.0);

        $this->assertSame(17000.0, $o->stocks);
        $this->assertSame(20000.0, $o->total);
        $this->assertEqualsWithDelta(0.85, $o->actual, 1e-12);
        $this->assertEqualsWithDelta(-0.05, $o->gap, 1e-12);
        $this->assertSame(-1000.0, $o->stocksToMove);
        $this->assertSame(['Retirement', ''], array_keys($o->groups));
        $this->assertTrue($o->hasGroups());
        $this->assertNull($this->calc->overview([], null)->actual);
    }

    public function test_a_symbol_in_more_than_one_account_is_named(): void
    {
        $repeated = $this->calc->repeated([
            'Brokerage A' => ['TSTA', 'tstb', null],
            'Retirement Account 1' => ['TSTB', 'TSTC'],
            'Health Savings Account 1' => ['TSTB', 'TSTB'],
        ]);

        $this->assertSame(['TSTB' => ['Brokerage A', 'Retirement Account 1', 'Health Savings Account 1']], $repeated);
    }
}
