<?php

namespace Tests\Unit;

use App\InvestmentPerformance\Percent;
use App\InvestmentPerformance\PerformanceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The investment performance arithmetic (docs/investment-performance-rules.md):
 * the month formula, fees left out of it, the carried balance, the chained year
 * and the combined total. Every figure here is invented.
 */
class PerformanceCalculatorTest extends TestCase
{
    private PerformanceCalculator $calc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calc = new PerformanceCalculator;
    }

    private function row(int $year, int $month, ?float $end, ?float $start = null, float $in = 0, float $out = 0, float $fees = 0): array
    {
        return ['year' => $year, 'month' => $month, 'start' => $start, 'contributions' => $in, 'fees' => $fees, 'withdrawals' => $out, 'end' => $end];
    }

    public function test_a_contribution_counts_as_invested_from_the_start_of_the_month(): void
    {
        [$m] = $this->calc->resolve([$this->row(2025, 1, 1155, 1000, in: 100)]);

        $this->assertEqualsWithDelta(0.05, $m->return, 1e-12);
        $this->assertSame(55.0, $m->gain);
    }

    public function test_a_withdrawal_counts_as_leaving_at_the_end_of_the_month(): void
    {
        [$m] = $this->calc->resolve([$this->row(2025, 1, 1900, 2000, out: 200)]);

        $this->assertEqualsWithDelta(0.05, $m->return, 1e-12);
        $this->assertSame(100.0, $m->gain);
    }

    public function test_fees_are_recorded_and_never_subtracted_again(): void
    {
        [$m] = $this->calc->resolve([$this->row(2025, 1, 1040, 1000, fees: 10)]);

        $this->assertEqualsWithDelta(0.04, $m->return, 1e-12);
        $this->assertSame(10.0, $m->fees);
    }

    public function test_a_blank_start_carries_the_last_ending_balance_across_the_year_end(): void
    {
        $months = $this->calc->resolve([
            $this->row(2025, 1, 1000, in: 1000),   // a new account, funded by its contribution
            $this->row(2025, 12, 1200),
            $this->row(2026, 1, 1260),
        ]);

        $this->assertSame(0.0, $months[0]->start);
        $this->assertFalse($months[0]->startTyped);
        $this->assertEqualsWithDelta(0.0, $months[0]->return, 1e-12);
        $this->assertSame(1000.0, $months[1]->start);
        $this->assertSame(1200.0, $months[2]->start);
        $this->assertEqualsWithDelta(0.05, $months[2]->return, 1e-12);
    }

    public function test_a_typed_start_wins_over_the_carried_one(): void
    {
        $months = $this->calc->resolve([$this->row(2025, 1, 1000, 900), $this->row(2025, 2, 1100, 1050)]);

        $this->assertTrue($months[1]->startTyped);
        $this->assertSame(1050.0, $months[1]->start);
    }

    public function test_a_month_with_no_ending_balance_has_no_return_and_passes_on_the_money_moved(): void
    {
        // 1,000, then 150 in and 50 out with no statement: March starts from 1,100.
        $months = $this->calc->resolve([$this->row(2025, 1, 1000, 1000), $this->row(2025, 2, null, in: 150, out: 50, fees: 5), $this->row(2025, 3, 1155)]);

        $this->assertNull($months[1]->return);
        $this->assertNull($months[1]->gain);
        $this->assertSame(1000.0, $months[1]->start);
        $this->assertSame(1100.0, $months[2]->start);
        $this->assertSame(55.0, $months[2]->gain);
        $this->assertEqualsWithDelta(0.05, $months[2]->return, 1e-12);
    }

    public function test_money_moved_in_skipped_months_is_never_growth(): void
    {
        // Two skipped months over a year end, and no real growth at all.
        $months = $this->calc->resolve([
            $this->row(2024, 11, 1000, 1000),
            $this->row(2024, 12, null, in: 100),
            $this->row(2025, 1, null, in: 200),
            $this->row(2025, 2, 1300),
        ]);
        $year = $this->calc->year($months, 2025);

        $this->assertSame(1300.0, $months[3]->start);
        $this->assertEqualsWithDelta(0.0, $year->timeWeighted, 1e-12);
        $this->assertEqualsWithDelta(0.0, $year->onTotals, 1e-12);
        $this->assertSame(0.0, $year->gain);
        // The year opens before January's deposit, so its totals add up.
        $this->assertSame(1100.0, $year->start);
        $this->assertSame($year->end, $year->start + $year->contributions - $year->withdrawals + $year->gain);
    }

    public function test_a_typed_start_in_a_skipped_month_is_passed_on_with_the_money_moved(): void
    {
        $months = $this->calc->resolve([$this->row(2025, 1, null, 500, in: 100), $this->row(2025, 2, 660)]);
        $year = $this->calc->year($months, 2025);

        $this->assertSame(600.0, $months[1]->start);
        $this->assertEqualsWithDelta(0.10, $year->timeWeighted, 1e-12);
        $this->assertSame(500.0, $year->start);
        $this->assertEqualsWithDelta(0.10, $year->onTotals, 1e-12);
    }

    public function test_the_year_chains_its_months_rather_than_adding_them(): void
    {
        $year = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, 1100, 1000),
            $this->row(2025, 2, 990),
        ]), 2025);

        // +10% then -10% sums to zero and is really -1%.
        $this->assertEqualsWithDelta(-0.01, $year->timeWeighted, 1e-12);
        $this->assertEqualsWithDelta(0.10, $year->cumulative[1], 1e-12);
        $this->assertEqualsWithDelta(-0.01, $year->cumulative[2], 1e-12);
        $this->assertNull($year->cumulative[3]);
        $this->assertSame(1000.0, $year->start);
        $this->assertSame(990.0, $year->end);
        $this->assertSame(-10.0, $year->gain);
    }

    public function test_the_year_on_its_totals_is_kept_beside_the_chained_figure(): void
    {
        // A large deposit just before a fall: the chained return sees the fall
        // once, the totals see it weighted by the new money.
        $year = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, 1100, 1000),
            $this->row(2025, 2, 9900, in: 9900),
        ]), 2025);

        $this->assertEqualsWithDelta(1.10 * 0.90 - 1, $year->timeWeighted, 1e-12);
        $this->assertEqualsWithDelta(9900 / 10900 - 1, $year->onTotals, 1e-12);
        $this->assertSame(9900.0, $year->contributions);
    }

    public function test_the_year_on_its_totals_leaves_out_money_moved_after_the_last_ending_balance(): void
    {
        // 1,000 grew to 1,100. March's deposit is typed and its statement is not in yet.
        $year = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, 1050, 1000),
            $this->row(2025, 2, 1100),
            $this->row(2025, 3, null, in: 500, out: 20),
        ]), 2025);

        $this->assertEqualsWithDelta(0.10, $year->onTotals, 1e-12);
        $this->assertSame(500.0, $year->contributions, 'the totals row still shows every deposit typed');
    }

    public function test_the_year_on_its_totals_leaves_out_money_a_typed_start_already_holds(): void
    {
        // February's typed start is the balance after January's deposit.
        $year = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, null, in: 200),
            $this->row(2025, 2, 1320, 1200),
        ]), 2025);

        $this->assertEqualsWithDelta(0.10, $year->onTotals, 1e-12);
    }

    public function test_the_year_on_its_totals_counts_money_moved_in_a_gap(): void
    {
        // Between two ending balances, and before the first one.
        $between = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, 1000, 1000),
            $this->row(2025, 2, null, in: 100),
            $this->row(2025, 3, 1210),
        ]), 2025);
        $before = $this->calc->year($this->calc->resolve([
            $this->row(2025, 1, null, in: 1000),
            $this->row(2025, 2, 1100),
        ]), 2025);

        $this->assertEqualsWithDelta(0.10, $between->onTotals, 1e-12);
        $this->assertEqualsWithDelta(0.10, $before->onTotals, 1e-12);
        // The chained headline agrees, since no money moved while it was growing.
        $this->assertEqualsWithDelta(0.10, $between->timeWeighted, 1e-12);
        $this->assertEqualsWithDelta(0.10, $before->timeWeighted, 1e-12);
    }

    public function test_an_empty_year_is_empty_and_has_no_figures(): void
    {
        $year = $this->calc->year($this->calc->resolve([$this->row(2024, 6, 1000, 1000)]), 2025);

        $this->assertTrue($year->isEmpty());
        $this->assertNull($year->timeWeighted);
        $this->assertNull($year->onTotals);
        $this->assertNull($year->start);
    }

    public function test_nothing_invested_means_no_return(): void
    {
        $this->assertNull(PerformanceCalculator::periodReturn(0.0, 0.0, 0.0, 0.0));
        $this->assertNull(PerformanceCalculator::periodReturn(100.0, 0.0, 0.0, null));
    }

    public function test_history_chains_each_year_and_all_of_them(): void
    {
        $history = $this->calc->history($this->calc->resolve([
            $this->row(2024, 12, 1100, 1000),
            $this->row(2025, 1, 1210),
            $this->row(2025, 2, 1331),
        ]));

        $this->assertEqualsWithDelta(0.10, $history['years'][2024], 1e-12);
        $this->assertEqualsWithDelta(0.21, $history['years'][2025], 1e-12);
        $this->assertEqualsWithDelta(0.331, $history['overall'], 1e-12);
    }

    public function test_combine_sums_accounts_and_skips_a_month_missing_a_balance(): void
    {
        $a = $this->calc->resolve([$this->row(2025, 1, 1100, 1000), $this->row(2025, 2, 1210)]);
        $b = $this->calc->resolve([$this->row(2025, 1, 3000, 3000), $this->row(2025, 2, null)]);

        $combined = $this->calc->combine([$a, $b]);

        $this->assertCount(1, $combined);
        $this->assertSame(4000.0, $combined[0]->start);
        $this->assertSame(4100.0, $combined[0]->end);
        $this->assertEqualsWithDelta(0.025, $combined[0]->return, 1e-12);
    }

    public function test_percent_writes_a_sign_and_a_dash(): void
    {
        $this->assertSame('+5.00%', Percent::format(0.05));
        $this->assertSame("\u{2212}1.00%", Percent::format(-0.01));
        $this->assertSame('0.00%', Percent::format(0.0));
        $this->assertSame("\u{2014}", Percent::format(null));
    }
}
