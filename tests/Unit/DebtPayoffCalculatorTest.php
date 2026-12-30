<?php

namespace Tests\Unit;

use App\Models\DebtAccount;
use App\Services\DebtPayoffCalculator;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtPayoffCalculatorTest extends TestCase
{
    private DebtPayoffCalculator $calculator;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new DebtPayoffCalculator;
        $this->today = Carbon::create(2026, 7, 1);
    }

    private int $nextId = 1;

    private function debt(array $attributes): DebtAccount
    {
        $id = $this->nextId++;

        return (new DebtAccount)->forceFill($attributes + ['id' => $id, 'name' => 'Debt '.$id]);
    }

    public function test_single_debt_matches_hand_computed_amortization(): void
    {
        // $1,200 at 12% APR (1%/mo), $200 minimum:
        // hand-computed: paid off in month 7, total interest ≈ $43.86
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertFalse($result['never_pays_off']);
        $this->assertSame(7, $result['months']);
        $this->assertEqualsWithDelta(43.86, $result['total_interest'], 0.05);
        $this->assertSame('Feb 2027', $result['debt_free_date']);
    }

    public function test_avalanche_targets_highest_apr_and_snowball_smallest_balance(): void
    {
        // Enough extra that the cascade target decides who finishes first
        $debts = collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 22, 'minimum_payment' => 50]),  // high APR
            $this->debt(['balance' => 1500, 'apr_pct' => 5, 'minimum_payment' => 50]),   // small balance
        ]);

        $avalanche = $this->calculator->simulate($debts, 'avalanche', 500, $this->today);
        $snowball = $this->calculator->simulate($debts, 'snowball', 500, $this->today);

        // Avalanche clears the 22% card first; snowball clears the smaller balance first
        $this->assertSame('Debt 1', $avalanche['payoffs'][0]['name']);
        $this->assertSame('Debt 2', $snowball['payoffs'][0]['name']);
        // Avalanche never costs more interest than snowball
        $this->assertLessThanOrEqual($snowball['total_interest'], $avalanche['total_interest']);
    }

    public function test_freed_minimums_cascade_to_next_debt(): void
    {
        $debts = collect([
            $this->debt(['balance' => 100, 'apr_pct' => 0, 'minimum_payment' => 100]),
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'snowball', 0, $this->today);

        // Month 1: debt1 dies (100), debt2 gets 50 → 950 left
        // Months 2+: full 150/mo pool → ceil(950/150) = 7 more months
        $this->assertSame(8, $result['months']);
        $this->assertSame(1, $result['payoffs'][0]['month']);
    }

    public function test_never_pays_off_detected_with_increase_hint(): void
    {
        // Interest 41.67/mo > 25 minimum: balance grows forever
        $debt = $this->debt(['balance' => 2500, 'apr_pct' => 20, 'minimum_payment' => 25]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertTrue($result['never_pays_off']);
        $this->assertNotNull($result['monthly_increase_needed']);
        $this->assertGreaterThan(16, $result['monthly_increase_needed']); // ≈ 41.67 − 25 + 1
    }

    public function test_extra_payment_shortens_payoff(): void
    {
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $without = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);
        $with = $this->calculator->simulate(collect([$debt]), 'avalanche', 200, $this->today);

        $this->assertLessThan($without['months'], $with['months']);
        $this->assertLessThan($without['total_interest'], $with['total_interest']);
    }

    public function test_promo_rate_applies_until_end_date(): void
    {
        // 0% promo covers the whole payoff: $1,200 at $200/mo = 6 months, no interest
        $debt = $this->debt([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01',
        ]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertSame(6, $result['months']);
        $this->assertSame(0.0, $result['total_interest']);
    }

    public function test_promo_reverts_to_regular_apr_after_end_date(): void
    {
        // Promo covers months 1-3 only; 12% interest accrues from month 4 on
        $promo = $this->debt([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-09-01',
        ]);
        $plain = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $with = $this->calculator->simulate(collect([$promo]), 'avalanche', 0, $this->today);
        $without = $this->calculator->simulate(collect([$plain]), 'avalanche', 0, $this->today);

        $this->assertGreaterThan(0, $with['total_interest']);
        $this->assertLessThan($without['total_interest'], $with['total_interest']);
    }

    public function test_expired_promo_is_ignored(): void
    {
        $expired = $this->debt([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-06-30',
        ]);
        $plain = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $withExpired = $this->calculator->simulate(collect([$expired]), 'avalanche', 0, $this->today);
        $without = $this->calculator->simulate(collect([$plain]), 'avalanche', 0, $this->today);

        $this->assertSame($without['months'], $withExpired['months']);
        $this->assertSame($without['total_interest'], $withExpired['total_interest']);
    }

    public function test_avalanche_deprioritizes_promo_debt_while_promo_lasts(): void
    {
        $debts = collect([
            $this->debt(['balance' => 3000, 'apr_pct' => 25, 'minimum_payment' => 50,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-07-01']),
            $this->debt(['balance' => 3000, 'apr_pct' => 15, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'avalanche', 300, $this->today);

        // 15% beats a 25% card sitting at 0% promo, so debt 2 dies first
        $this->assertSame('Debt 2', $result['payoffs'][0]['name']);
    }

    public function test_balance_target_is_plan_endpoint_and_payment_stays_reserved(): void
    {
        $debts = collect([
            $this->debt(['balance' => 500, 'apr_pct' => 0, 'minimum_payment' => 100, 'balance_target' => 400]),
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'snowball', 0, $this->today);

        // Debt 1 hits its $400 target in month 1; its $100 payment stays
        // reserved for the kept balance instead of cascading, so debt 2
        // still only gets $50/mo: 1000 / 50 = 20 months
        $this->assertSame(1, $result['payoffs'][0]['month']);
        $this->assertSame(400.0, $result['payoffs'][0]['target']);
        $this->assertSame(20, $result['months']);
        // Month 20 is when the targets were met, not when the debts were
        // cleared: $400 is still owed, and the screens say so.
        $this->assertSame(400.0, $result['held_balance']);
    }

    public function test_held_balance_is_zero_without_targets_and_counts_a_debt_already_below_its_target(): void
    {
        $plain = $this->calculator->simulate(collect([
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]), 'avalanche', 0, $this->today);

        $this->assertSame(0.0, $plain['held_balance']);

        // A debt that already sits under its target never enters the run, but
        // its balance is still owed and the date is still "targets met".
        $below = $this->calculator->simulate(collect([
            $this->debt(['balance' => 300, 'apr_pct' => 0, 'minimum_payment' => 50, 'balance_target' => 400]),
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]), 'avalanche', 0, $this->today);

        $this->assertSame(300.0, $below['held_balance']);
    }

    public function test_pay_by_date_forces_required_payment(): void
    {
        // $1,200 at 0% due in 6 months needs $200/mo despite the $10 minimum
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 0, 'minimum_payment' => 10,
            'pay_by_date' => '2027-01-01']);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertSame(6, $result['months']);
        $this->assertSame(200.0, $result['payoffs'][0]['monthly_payment']);
        $this->assertSame(200.0, $result['monthly_total']);
    }

    public function test_pay_by_date_respects_target_and_promo_rate(): void
    {
        // Reach the $400 target from $1,000 in 6 months, all inside the 0%
        // promo window → ($1,000 − $400) / 6 = $100/mo
        $debt = $this->debt(['balance' => 1000, 'apr_pct' => 20, 'minimum_payment' => 25,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-07-01',
            'balance_target' => 400, 'pay_by_date' => '2027-01-01']);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertSame(6, $result['months']);
        $this->assertSame(100.0, $result['payoffs'][0]['monthly_payment']);
        $this->assertSame(400.0, $result['held_balance']);
    }

    public function test_a_payment_past_the_promo_end_accrues_the_regular_rate(): void
    {
        // The regression this pins: promoMonths() used to read 1 + floor(months
        // to the end date) while the pay-by window reads a bare floor, so the
        // promo covered the whole window plus a spare month and a debt paid
        // *past* its promo end still reported no interest at all.
        //
        // 0% ending 2026-08-15 is one charge away (month 1 falls on 2026-08-01);
        // a pay-by of 2026-09-15 needs two, and the second one lands after the
        // promo lapsed, so it accrues at the regular 24%.
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 24, 'minimum_payment' => 10,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-08-15',
            'pay_by_date' => '2026-09-15']);
        $noPromo = $this->debt(['balance' => 1200, 'apr_pct' => 24, 'minimum_payment' => 10,
            'pay_by_date' => '2026-09-15']);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);
        $without = $this->calculator->simulate(collect([$noPromo]), 'avalanche', 0, $this->today);

        $this->assertSame(2, $result['months']);
        $this->assertGreaterThan(0, $result['total_interest']);
        // Still worth something: month 1 is covered, so it beats no promo at all
        $this->assertLessThan($without['total_interest'], $result['total_interest']);
    }

    public function test_minimum_wins_when_required_payment_is_smaller(): void
    {
        // Due in 12 months needs only $100/mo; the $200 minimum pays it in 6
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 0, 'minimum_payment' => 200,
            'pay_by_date' => '2027-07-01']);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertSame(6, $result['months']);
        $this->assertSame(200.0, $result['monthly_total']);
    }

    public function test_first_month_payment_includes_cascade_for_strategy_target(): void
    {
        $debts = collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 22, 'minimum_payment' => 50]),
            $this->debt(['balance' => 1500, 'apr_pct' => 5, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'avalanche', 500, $this->today);

        $payments = collect($result['payoffs'])->keyBy('name');
        $this->assertSame(550.0, $payments['Debt 1']['monthly_payment']); // minimum + extra
        $this->assertSame(50.0, $payments['Debt 2']['monthly_payment']);
    }

    public function test_compare_reports_avalanche_savings(): void
    {
        $debts = collect([
            $this->debt(['balance' => 5000, 'apr_pct' => 22, 'minimum_payment' => 100]),
            $this->debt(['balance' => 500, 'apr_pct' => 5, 'minimum_payment' => 25]),
        ]);

        $comparison = $this->calculator->compare($debts, 100, $this->today);

        $this->assertGreaterThanOrEqual(0, $comparison['interest_saved_by_avalanche']);
        $this->assertArrayHasKey('avalanche', $comparison);
        $this->assertArrayHasKey('snowball', $comparison);
    }

    public function test_year_start_balances_match_hand_amortized_values(): void
    {
        // $12,000 at 0% APR, $1,000/mo starting July: six payments by Jan 1,
        // paid off after month 12 — so 2028 never gets a key (reads as 0)
        $debt = $this->debt(['balance' => 12000, 'apr_pct' => 0, 'minimum_payment' => 1000]);

        $balances = $this->calculator->yearStartBalances($debt, $this->today);

        $this->assertSame([2026 => 12000.0, 2027 => 6000.0], $balances);
    }

    public function test_year_start_balances_accrue_interest(): void
    {
        // From Nov: m1 10000×1.01−200 = 9900, m2 9900×1.01−200 = 9799 (Jan 1)
        $debt = $this->debt(['balance' => 10000, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $balances = $this->calculator->yearStartBalances($debt, Carbon::create(2026, 11, 15));

        $this->assertSame(10000.0, $balances[2026]);
        $this->assertEqualsWithDelta(9799.0, $balances[2027], 0.01);
    }

    public function test_year_start_balances_honor_promo_rate(): void
    {
        // 0% promo covers months 1–7 (ends mid-July): 1200 − 7×100 = 500,
        // then 1%/mo on the rest → 15.40 by Jan 1
        $debt = $this->debt([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-08-15',
        ]);

        $balances = $this->calculator->yearStartBalances($debt, Carbon::create(2026, 1, 15));

        $this->assertEqualsWithDelta(15.40, $balances[2027], 0.01);
    }

    public function test_year_start_balances_use_pay_by_required_payment(): void
    {
        // Required payment 1200/12 = $100/mo beats the $10 minimum; six
        // payments by Jan 1
        $debt = $this->debt([
            'balance' => 1200, 'apr_pct' => 0, 'minimum_payment' => 10,
            'pay_by_date' => Carbon::create(2026, 7, 1)->addMonths(12)->toDateString(),
        ]);

        $balances = $this->calculator->yearStartBalances($debt, $this->today);

        $this->assertSame(600.0, $balances[2027]);
    }

    public function test_year_start_balances_hold_at_balance_target(): void
    {
        // Paid down to the $500 target and held there
        $debt = $this->debt([
            'balance' => 1500, 'apr_pct' => 0, 'minimum_payment' => 500, 'balance_target' => 500,
        ]);

        $balances = $this->calculator->yearStartBalances($debt, $this->today);

        $this->assertSame(500.0, $balances[2027]);
        $this->assertSame(500.0, $balances[2028]);
    }

    public function test_rollover_off_keeps_freed_payments_out_of_the_plan(): void
    {
        $debts = collect([
            $this->debt(['balance' => 100, 'apr_pct' => 0, 'minimum_payment' => 100]),
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'snowball', 0, $this->today, rollover: false);

        // Debt 1 dies in month 1 but its $100 leaves the plan: debt 2
        // amortizes standalone at $50/mo → month 1 leaves 950, +19 months
        $this->assertSame(20, $result['months']);
        $this->assertSame(1, $result['payoffs'][0]['month']);
    }

    public function test_rollover_off_still_directs_extra_by_strategy(): void
    {
        $debts = collect([
            $this->debt(['balance' => 100, 'apr_pct' => 0, 'minimum_payment' => 100]),
            $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'snowball', 50, $this->today, rollover: false);

        // Month 1: debt 2 gets 50 + 50 extra → 900 left; months 2+: 100/mo
        $this->assertSame(10, $result['months']);
    }

    /**
     * The payoff month itself. The first debt needs only $50 of its $100 in
     * month 2, and with rollover off the other $50 leaves the plan rather than
     * spilling onto the second debt once before the reservation takes over.
     */
    public function test_rollover_off_withholds_what_the_payoff_month_leaves_unused(): void
    {
        $first = $this->debt(['balance' => 150, 'apr_pct' => 0, 'minimum_payment' => 100]);
        $second = $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]);
        $debts = collect([$first, $second]);

        foreach (['avalanche', 'snowball'] as $strategy) {
            $off = $this->calculator->simulate($debts, $strategy, 0, $this->today, rollover: false);
            $on = $this->calculator->simulate($debts, $strategy, 0, $this->today);

            $this->assertSame(2, $off['payoffs'][0]['month'], $strategy);
            $this->assertEquals([$first->id => 50.0, $second->id => 50.0], $off['schedule'][1]['payments'], $strategy);
            $this->assertSame([50.0], collect($off['schedule'])->pluck('payments.'.$second->id)->unique()->values()->all(), $strategy);
            $this->assertSame(20, $off['months'], $strategy);

            // Rolling on: the unused $50 spills that month, then the whole $100.
            $this->assertEquals([$first->id => 50.0, $second->id => 100.0], $on['schedule'][1]['payments'], $strategy);
            $this->assertSame(150.0, $on['schedule'][2]['payments'][$second->id], $strategy);
        }
    }

    public function test_rollover_off_still_moves_the_extra_on_in_the_payoff_month(): void
    {
        $first = $this->debt(['balance' => 170, 'apr_pct' => 0, 'minimum_payment' => 100]);
        $second = $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]);

        $result = $this->calculator->simulate(collect([$first, $second]), 'snowball', 30, $this->today, rollover: false);

        // Month 2: the first debt needs $40 of its $100. The $60 it leaves is
        // gone, and the $30 extra, which was never its payment, moves on.
        $this->assertSame(130.0, $result['schedule'][0]['payments'][$first->id]);
        $this->assertEquals([$first->id => 40.0, $second->id => 80.0], $result['schedule'][1]['payments']);
    }

    public function test_rollover_off_withholds_the_unused_payment_of_a_debt_reaching_its_target(): void
    {
        $first = $this->debt(['balance' => 550, 'apr_pct' => 0, 'minimum_payment' => 100, 'balance_target' => 400]);
        $second = $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]);

        $result = $this->calculator->simulate(collect([$first, $second]), 'snowball', 0, $this->today, rollover: false);

        $this->assertEquals([$first->id => 50.0, $second->id => 50.0], $result['schedule'][1]['payments']);
        $this->assertSame(20, $result['months']);
    }

    /**
     * Found with a sample household: the minivan clears in Feb 2029 with
     * $112.03 of its $498 unused, which used to reach the mortgage and
     * understate the interest by $171.08.
     */
    public function test_rollover_off_keeps_a_cleared_car_loan_off_the_mortgage(): void
    {
        $today = Carbon::create(2026, 12, 29);
        $mortgage = $this->debt(['name' => 'Mortgage', 'balance' => 306312.57, 'apr_pct' => 4.625, 'minimum_payment' => 1840]);
        $minivan = $this->debt(['name' => 'Minivan', 'balance' => 11962.85, 'apr_pct' => 6.4, 'minimum_payment' => 498]);
        $debts = collect([$mortgage, $minivan]);

        $off = $this->calculator->compare($debts, today: $today, rollover: false, pool: 2338);

        foreach (['avalanche', 'snowball'] as $strategy) {
            $this->assertSame(185398.86, $off[$strategy]['total_interest'], $strategy);
            $this->assertSame('Mar 2049', $off[$strategy]['debt_free_date'], $strategy);
            $this->assertSame('Feb 2029', $off[$strategy]['payoffs'][0]['date'], $strategy);
            $this->assertSame('Feb 2029', $off[$strategy]['schedule'][25]['date'], $strategy);
            $this->assertSame(1840.0, $off[$strategy]['schedule'][25]['payments'][$mortgage->id], $strategy);
            $this->assertSame(385.97, $off[$strategy]['schedule'][25]['payments'][$minivan->id], $strategy);
        }

        // Rolling on, the same month's spill is the point, and nothing moved.
        $on = $this->calculator->simulate($debts, 'avalanche', 0, $today, pool: 2338);
        $this->assertSame(134260.06, $on['total_interest']);
        $this->assertSame(194, $on['months']);
        $this->assertSame(1952.03, $on['schedule'][25]['payments'][$mortgage->id]);
        $this->assertSame('Feb 2043', $on['debt_free_date']);

        foreach ([$on, $off['avalanche'], $off['snowball']] as $plan) {
            $expected = Carbon::create(2027, 1, 1);
            foreach ($plan['schedule'] as $row) {
                $this->assertSame($expected->format('M Y'), $row['date']);
                $expected->addMonth();
            }
        }
    }

    public function test_month_end_payments_do_not_skip_shorter_months(): void
    {
        $debt = $this->debt(['balance' => 200, 'apr_pct' => 0, 'minimum_payment' => 100]);
        foreach ([28, 29, 30, 31] as $day) {
            $plan = $this->calculator->simulate(collect([$debt]), 'avalanche', today: Carbon::create(2026, 12, $day));
            $this->assertSame(['Jan 2027', 'Feb 2027'], array_column($plan['schedule'], 'date'));
            $this->assertSame('Feb 2027', $plan['payoffs'][0]['date']);
            $this->assertSame('Feb 2027', $plan['debt_free_date']);
        }
    }

    /** A deadline on a shorter month's last day covers the payment made that day. */
    public function test_a_month_end_deadline_counts_the_payment_that_falls_on_it(): void
    {
        foreach ([28, 29, 30, 31] as $day) {
            $today = Carbon::create(2026, 12, $day);
            $payBy = $this->debt(['balance' => 4000, 'apr_pct' => 0, 'minimum_payment' => 100, 'pay_by_date' => '2027-02-28']);
            $this->assertSame(2000.0, $this->calculator->payByRequirement($payBy, $today)['required']);
            $plan = $this->calculator->simulate(collect([$payBy]), 'avalanche', today: $today);
            $this->assertSame('Feb 2027', $plan['debt_free_date']);

            $promo = $this->debt(['balance' => 4000, 'apr_pct' => 24, 'minimum_payment' => 100,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-02-28']);
            $this->assertSame(2, $this->calculator->payByRequirement($promo, $today)['promo_months']);

            // A day before the charge is still a month short.
            $short = $this->debt(['balance' => 4000, 'apr_pct' => 0, 'minimum_payment' => 100, 'pay_by_date' => '2027-02-27']);
            $this->assertSame(4000.0, $this->calculator->payByRequirement($short, $today)['required']);
        }
    }

    public function test_promo_pay_by_relief_reports_payment_drop(): void
    {
        // Pay $1,200 by Jan 1 (6 months). Promo covers all 6 → $200/mo flat;
        // at 12% the same target needs $207.06/mo
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 10,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01', 'pay_by_date' => '2027-01-01']);

        $relief = $this->calculator->promoPayByRelief(collect([$debt]), $this->today);

        $this->assertCount(1, $relief);
        $this->assertSame(200.0, $relief[0]['committed']);
        $this->assertSame(207.06, $relief[0]['without_promo']);
        $this->assertSame(7.06, $relief[0]['delta']);
    }

    public function test_promo_pay_by_relief_requires_pay_by_and_active_promo(): void
    {
        $noPayBy = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 10,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01']);
        $expiredPromo = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 10,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-06-30', 'pay_by_date' => '2027-01-01']);
        $noPromo = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 10,
            'pay_by_date' => '2027-01-01']);
        // Minimum dominates both computations → promo frees nothing
        $bigMinimum = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 300,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01', 'pay_by_date' => '2027-01-01']);

        $relief = $this->calculator->promoPayByRelief(
            collect([$noPayBy, $expiredPromo, $noPromo, $bigMinimum]), $this->today);

        $this->assertSame([], $relief);
    }

    public function test_promo_raising_total_interest_is_the_pool_shrinking_not_the_math(): void
    {
        // Regression for the counterintuitive report that a 0% promo *raises*
        // total interest: the promo lowers the pay-by required payment, so the
        // whole plan spends less per month and the other debt pays off slower.
        // With the freed difference re-committed as extra (equal monthly
        // budget), the promo scenario is strictly better. Do not "fix" this in
        // the engine — the pay-by payment is correct.
        $mk = fn (bool $promo) => collect([
            $this->debt(['balance' => 5004, 'apr_pct' => 17, 'minimum_payment' => 130,
                'pay_by_date' => '2028-04-01'] + ($promo
                    ? ['promo_apr_pct' => 0, 'promo_ends_on' => '2027-07-01'] : [])),
            $this->debt(['balance' => 10445, 'apr_pct' => 26, 'minimum_payment' => 127]),
        ]);

        $without = $this->calculator->simulate($mk(false), 'avalanche', 0, $this->today);
        $with = $this->calculator->simulate($mk(true), 'avalanche', 0, $this->today);
        $poolDiff = $without['monthly_total'] - $with['monthly_total'];
        $equalBudget = $this->calculator->simulate($mk(true), 'avalanche', $poolDiff, $this->today);

        $this->assertGreaterThan(0, $poolDiff);
        $this->assertGreaterThan($without['total_interest'], $with['total_interest']);
        $this->assertLessThan($without['total_interest'], $equalBudget['total_interest']);
    }

    public function test_schedule_pays_at_least_the_minimum_every_month(): void
    {
        // Avalanche pours everything at the 30% card, but the cheap debt must
        // still get its full minimum every month (last payment may be smaller
        // only because less than the minimum is owed)
        $expensive = $this->debt(['balance' => 5000, 'apr_pct' => 30, 'minimum_payment' => 100]);
        $cheap = $this->debt(['balance' => 1000, 'apr_pct' => 1, 'minimum_payment' => 50]);

        $result = $this->calculator->simulate(collect([$expensive, $cheap]), 'avalanche', 200, $this->today);

        $cheapPayments = collect($result['schedule'])->pluck("payments.{$cheap->id}")->filter()->values();
        $this->assertGreaterThan(1, $cheapPayments->count());
        foreach ($cheapPayments->slice(0, -1) as $payment) {
            $this->assertGreaterThanOrEqual(50, $payment + 0.005);
        }
    }

    public function test_schedule_payments_reconcile_with_principal_plus_interest(): void
    {
        $debts = collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 22, 'minimum_payment' => 50]),
            $this->debt(['balance' => 1500, 'apr_pct' => 5, 'minimum_payment' => 50]),
        ]);

        $result = $this->calculator->simulate($debts, 'avalanche', 500, $this->today);

        $paid = collect($result['schedule'])->sum(fn ($row) => array_sum($row['payments']));
        $this->assertEqualsWithDelta(3500 + $result['total_interest'], $paid, 0.05);
        $this->assertCount($result['months'], $result['schedule']);
        $this->assertSame('Aug 2026', $result['schedule'][0]['date']);
    }

    public function test_schedule_shows_freed_payment_stepping_into_next_debt(): void
    {
        $small = $this->debt(['balance' => 100, 'apr_pct' => 0, 'minimum_payment' => 100]);
        $large = $this->debt(['balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 50]);
        $debts = collect([$small, $large]);

        $on = $this->calculator->simulate($debts, 'snowball', 0, $this->today);
        $off = $this->calculator->simulate($debts, 'snowball', 0, $this->today, rollover: false);

        // Month 2: the small debt's freed $100 rolls in — or doesn't
        $this->assertSame(150.0, $on['schedule'][1]['payments'][$large->id]);
        $this->assertSame(50.0, $off['schedule'][1]['payments'][$large->id]);
        $this->assertArrayNotHasKey($small->id, $on['schedule'][1]['payments']);
    }

    public function test_cascade_apr_threshold_keeps_cheap_debt_at_committed_payment(): void
    {
        $paidOff = $this->debt(['balance' => 100, 'apr_pct' => 0, 'minimum_payment' => 100]);
        $cheap = $this->debt(['balance' => 1000, 'apr_pct' => 4, 'minimum_payment' => 50]);

        $together = $this->calculator->simulate(
            collect([$paidOff, $cheap]), 'snowball', 0, $this->today, minCascadeApr: 6);
        $standalone = $this->calculator->simulate(
            collect([$this->debt(['balance' => 1000, 'apr_pct' => 4, 'minimum_payment' => 50])]),
            'snowball', 0, $this->today);

        // 4% < 6% threshold: the freed $100 never cascades, so the cheap debt
        // amortizes exactly as if it were alone
        $this->assertSame($standalone['months'], $together['months']);
    }

    public function test_cascade_apr_threshold_uses_promo_aware_rate(): void
    {
        // 0% promo covers months 1-3: below the 5% threshold, so the $100
        // extra sits out; from month 4 the 12% regular rate qualifies
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-10-01']);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 100, $this->today, minCascadeApr: 5);

        $this->assertSame(100.0, $result['schedule'][0]['payments'][$debt->id]);
        $this->assertSame(100.0, $result['schedule'][2]['payments'][$debt->id]);
        $this->assertSame(200.0, $result['schedule'][3]['payments'][$debt->id]);
    }

    public function test_cascade_apr_threshold_of_zero_matches_default_behavior(): void
    {
        $debts = fn () => collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 22, 'minimum_payment' => 50]),
            $this->debt(['balance' => 1500, 'apr_pct' => 5, 'minimum_payment' => 50]),
        ]);

        $default = $this->calculator->simulate($debts(), 'avalanche', 500, $this->today);
        $explicit = $this->calculator->simulate($debts(), 'avalanche', 500, $this->today, minCascadeApr: 0);

        $this->assertSame($default['months'], $explicit['months']);
        $this->assertSame($default['total_interest'], $explicit['total_interest']);
    }

    public function test_year_start_balances_cap_when_payment_never_covers_interest(): void
    {
        // 2%/mo on $10,000 accrues $200 against a $100 payment: the balance
        // only grows and the series stops at MAX_MONTHS (50 years)
        $debt = $this->debt(['balance' => 10000, 'apr_pct' => 24, 'minimum_payment' => 100]);

        $balances = $this->calculator->yearStartBalances($debt, $this->today);

        $this->assertGreaterThan($balances[2027], $balances[2028]);
        $this->assertSame(2076, max(array_keys($balances)));
    }

    public function test_total_paid_reconciles_to_principal_plus_interest(): void
    {
        $debt = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertEqualsWithDelta(
            1200 + $result['total_interest'],
            $result['total_paid'],
            0.01,
        );
    }

    public function test_pool_is_floored_at_the_committed_total(): void
    {
        // Minimums are not optional: a pool below them is raised to meet them
        $debts = fn () => collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 50]),
            $this->debt(['balance' => 1500, 'apr_pct' => 9, 'minimum_payment' => 50]),
        ]);

        $starved = $this->calculator->simulate($debts(), 'avalanche', 0, $this->today, pool: 60);
        $minimums = $this->calculator->simulate($debts(), 'avalanche', 0, $this->today);

        $this->assertSame(100.0, $starved['monthly_total']);
        $this->assertSame($minimums['months'], $starved['months']);
        $this->assertSame($minimums['total_interest'], $starved['total_interest']);
    }

    public function test_pool_replaces_rather_than_adds_to_the_extra_payment(): void
    {
        $debts = fn () => collect([
            $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 50]),
            $this->debt(['balance' => 1500, 'apr_pct' => 9, 'minimum_payment' => 50]),
        ]);

        // Committed total is $100, so a $500 pool is the same plan as $400 extra
        $byPool = $this->calculator->simulate($debts(), 'avalanche', 0, $this->today, pool: 500);
        $byExtra = $this->calculator->simulate($debts(), 'avalanche', 400, $this->today);

        $this->assertSame(500.0, $byPool['monthly_total']);
        $this->assertSame($byExtra['months'], $byPool['months']);
        $this->assertSame($byExtra['total_interest'], $byPool['total_interest']);
    }

    public function test_a_pool_keeps_a_promo_from_shrinking_the_plan(): void
    {
        // The defect promoPayByRelief() reports: a promo lowers the pay-by
        // requirement, which lowers the committed total, which shrinks an
        // extra-derived pool — handing the saving back instead of redirecting
        // it. An absolute pool is the user's own budget and does not move.
        $promo = fn () => collect([
            $this->debt([
                'balance' => 6000, 'apr_pct' => 24, 'minimum_payment' => 50,
                'promo_apr_pct' => 0, 'promo_ends_on' => '2027-06-01',
                'pay_by_date' => '2028-07-01',
            ]),
            $this->debt(['balance' => 3000, 'apr_pct' => 18, 'minimum_payment' => 60]),
        ]);
        $plain = fn () => collect([
            $this->debt([
                'balance' => 6000, 'apr_pct' => 24, 'minimum_payment' => 50,
                'pay_by_date' => '2028-07-01',
            ]),
            $this->debt(['balance' => 3000, 'apr_pct' => 18, 'minimum_payment' => 60]),
        ]);

        $extraWith = $this->calculator->simulate($promo(), 'avalanche', 100, $this->today);
        $extraWithout = $this->calculator->simulate($plain(), 'avalanche', 100, $this->today);
        $this->assertLessThan($extraWithout['monthly_total'], $extraWith['monthly_total']);

        $poolWith = $this->calculator->simulate($promo(), 'avalanche', 0, $this->today, pool: 1000);
        $poolWithout = $this->calculator->simulate($plain(), 'avalanche', 0, $this->today, pool: 1000);
        $this->assertSame(1000.0, $poolWith['monthly_total']);
        $this->assertSame($poolWithout['monthly_total'], $poolWith['monthly_total']);

        // The promo still helps — it just no longer shrinks the plan to do it
        $this->assertLessThan($poolWithout['total_interest'], $poolWith['total_interest']);
    }

    public function test_deferred_interest_is_charged_in_full_when_the_balance_is_not_cleared(): void
    {
        // $1,000 at 12% (1%/mo), 0% promo covering months 1-3, $100/mo.
        // Shadow accrual: 10.00 + 9.00 + 8.00 = 27.00, charged in month 4
        // because $700 is still outstanding when the promo ends.
        $deferred = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-10-01',
            'deferred_interest' => true,
        ]);
        $waived = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-10-01',
        ]);

        $this->assertSame(27.0, $this->calculator->deferredInterestAtRisk($deferred, $this->today));

        $withDeferral = $this->calculator->simulate(collect([$deferred]), 'avalanche', 0, $this->today);
        $withWaiver = $this->calculator->simulate(collect([$waived]), 'avalanche', 0, $this->today);

        $this->assertGreaterThan($withWaiver['total_interest'], $withDeferral['total_interest']);
        $this->assertGreaterThanOrEqual(27.0, $withDeferral['total_interest'] - $withWaiver['total_interest']);
    }

    public function test_deferred_interest_costs_nothing_when_cleared_before_the_promo_ends(): void
    {
        // Same promo, $400/mo: $1,000 is gone in month 3, so the deferral
        // never posts and the promo is worth exactly what it appeared to be.
        $debt = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 400,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-10-01',
            'deferred_interest' => true,
        ]);

        $this->assertSame(0.0, $this->calculator->deferredInterestAtRisk($debt, $this->today));

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertSame(3, $result['months']);
        $this->assertSame(0.0, $result['total_interest']);
    }

    public function test_deferred_interest_is_ignored_without_a_running_promo(): void
    {
        $noPromo = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 100,
            'deferred_interest' => true,
        ]);
        $expired = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-01-01',
            'deferred_interest' => true,
        ]);

        $this->assertSame(0.0, $this->calculator->deferredInterestAtRisk($noPromo, $this->today));
        $this->assertSame(0.0, $this->calculator->deferredInterestAtRisk($expired, $this->today));
    }

    public function test_a_deferred_posting_does_not_read_as_never_paying_off(): void
    {
        // The retroactive charge lands in one month and can exceed that
        // month's payment. It is a one-off, so the plan must carry on rather
        // than being abandoned as unpayable.
        $debt = $this->debt([
            'balance' => 5000, 'apr_pct' => 26, 'minimum_payment' => 120,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-06-01',
            'deferred_interest' => true,
        ]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 400, $this->today);

        $this->assertFalse($result['never_pays_off']);
        $this->assertNotNull($result['months']);
    }

    public function test_year_start_balances_carry_the_deferred_charge(): void
    {
        $deferred = $this->debt([
            'balance' => 5000, 'apr_pct' => 24, 'minimum_payment' => 150,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-06-01',
            'deferred_interest' => true,
        ]);
        $waived = $this->debt([
            'balance' => 5000, 'apr_pct' => 24, 'minimum_payment' => 150,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-06-01',
        ]);

        $with = $this->calculator->yearStartBalances($deferred, $this->today);
        $without = $this->calculator->yearStartBalances($waived, $this->today);

        // Identical through the promo, then the deferral lands
        $this->assertSame($without[2027], $with[2027]);
        $this->assertGreaterThan($without[2028], $with[2028]);
    }

    // ---- ongoing charges --------------------------------------------------

    /**
     * The guarantee every existing pin in this file rests on: a debt that
     * models no charges is simulated exactly as it was before the column
     * existed. Asserted against a second run rather than against literals, so
     * it keeps holding as the rest of the engine changes.
     */
    public function test_a_debt_with_no_charge_simulates_identically(): void
    {
        $bare = $this->debt(['balance' => 4000, 'apr_pct' => 18, 'minimum_payment' => 150]);
        $zero = $this->debt([
            'balance' => 4000, 'apr_pct' => 18, 'minimum_payment' => 150, 'monthly_charge' => 0,
        ]);

        $a = $this->calculator->simulate(collect([$bare]), 'avalanche', 0, $this->today);
        $b = $this->calculator->simulate(collect([$zero]), 'avalanche', 0, $this->today);

        $this->assertSame($a['months'], $b['months']);
        $this->assertSame($a['total_interest'], $b['total_interest']);
        $this->assertSame(0.0, $a['total_charged']);
        $this->assertNull($a['charge_reduction_needed']);
    }

    /**
     * Hand-computed. $1,200 at 12% APR (1%/mo), $200 minimum, $50/mo charged:
     * each month the balance takes 1% interest, adds $50, then pays $200 — so
     * net progress is about $150 rather than $188, and the payoff runs long.
     */
    public function test_a_charge_lengthens_the_payoff(): void
    {
        $without = $this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200]);
        $with = $this->debt([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200, 'monthly_charge' => 50,
        ]);

        $plain = $this->calculator->simulate(collect([$without]), 'avalanche', 0, $this->today);
        $charged = $this->calculator->simulate(collect([$with]), 'avalanche', 0, $this->today);

        $this->assertSame(7, $plain['months']);
        $this->assertSame(9, $charged['months']);
        // Nine months of $50, less whatever the final month did not need.
        $this->assertGreaterThan(350, $charged['total_charged']);
        $this->assertLessThanOrEqual(450, $charged['total_charged']);
        // Longer at the same rate means more interest, and the charge is not
        // folded into it — the two totals answer different questions.
        $this->assertGreaterThan($plain['total_interest'], $charged['total_interest']);
    }

    /**
     * The never-pays-off guard reads interest *and* charges. $2,000 at 0% with
     * $100 charged and $100 paid makes no progress at all — the balance is
     * static, which the old test (interest only) would have called convergent.
     */
    public function test_a_charge_that_matches_the_payment_never_pays_off(): void
    {
        $debt = $this->debt([
            'balance' => 2000, 'apr_pct' => 0, 'minimum_payment' => 100, 'monthly_charge' => 100,
        ]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertTrue($result['never_pays_off']);
        $this->assertSame(1.0, $result['monthly_increase_needed']);
        $this->assertSame(1.0, $result['charge_reduction_needed']);
    }

    /**
     * The second lever is capped at what is actually being charged: cutting
     * more than that is not available, and the copy has to be able to tell
     * "stop charging and you are fine" from "stop charging and you still need
     * to pay more".
     */
    public function test_the_charge_lever_is_capped_at_what_is_charged(): void
    {
        // Interest alone ($100/mo at 24% on $5,000) already outruns the $60
        // payment, so no amount of not-charging closes the gap.
        $debt = $this->debt([
            'balance' => 5000, 'apr_pct' => 24, 'minimum_payment' => 60, 'monthly_charge' => 20,
        ]);

        $result = $this->calculator->simulate(collect([$debt]), 'avalanche', 0, $this->today);

        $this->assertTrue($result['never_pays_off']);
        $this->assertSame(20.0, $result['charge_reduction_needed']);
        $this->assertGreaterThan($result['charge_reduction_needed'], $result['monthly_increase_needed']);
    }

    /**
     * A cleared card that is still being charged has freed only the part of
     * its payment that was reducing the balance. The rest now pays the card in
     * full each month, so it stays reserved instead of cascading — otherwise
     * the plan spends money on a second debt that is really still going onto
     * the first.
     */
    public function test_a_cleared_charging_card_keeps_its_charge_reserved(): void
    {
        $card = $this->debt([
            'balance' => 600, 'apr_pct' => 0, 'minimum_payment' => 300, 'monthly_charge' => 100,
        ]);
        $other = $this->debt(['balance' => 5000, 'apr_pct' => 0, 'minimum_payment' => 100]);

        $charged = $this->calculator->simulate(collect([$card, $other]), 'avalanche', 0, $this->today);

        // The same pair with the card frozen: its whole $300 cascades once
        // cleared, so the second debt finishes sooner.
        $frozen = $this->debt(['balance' => 600, 'apr_pct' => 0, 'minimum_payment' => 300]);
        $other2 = $this->debt(['balance' => 5000, 'apr_pct' => 0, 'minimum_payment' => 100]);
        $plain = $this->calculator->simulate(collect([$frozen, $other2]), 'avalanche', 0, $this->today);

        $this->assertGreaterThan($plain['months'], $charged['months']);
    }

    /**
     * A pay-by date's required payment rises by exactly the charge. The
     * algebra collapses to that (see requiredPayment()), and this is what pins
     * it — the modal quotes this figure, so a drift here is a number on screen
     * the engine would not honour.
     */
    public function test_a_pay_by_requirement_rises_by_the_charge(): void
    {
        $attributes = [
            'balance' => 2400, 'apr_pct' => 0, 'minimum_payment' => 10,
            'pay_by_date' => '2027-07-01',
        ];

        $plain = $this->calculator->payByRequirement($this->debt($attributes), $this->today);
        $charged = $this->calculator->payByRequirement(
            $this->debt($attributes + ['monthly_charge' => 75]),
            $this->today,
        );

        $this->assertSame(200.0, $plain['required']);
        $this->assertSame(275.0, $charged['required']);
    }

    /**
     * yearStartBalances() is a separate walk feeding linked insurance line
     * items, so it has to post charges in the same slot or the same card owes
     * two different figures on two screens.
     */
    public function test_year_start_balances_carry_ongoing_charges(): void
    {
        $attributes = ['balance' => 6000, 'apr_pct' => 12, 'minimum_payment' => 300];

        $plain = $this->calculator->yearStartBalances($this->debt($attributes), $this->today);
        $charged = $this->calculator->yearStartBalances(
            $this->debt($attributes + ['monthly_charge' => 100]),
            $this->today,
        );

        $this->assertSame($plain[2026], $charged[2026]);
        $this->assertGreaterThan($plain[2027], $charged[2027]);
    }

    /**
     * The pin on the walk() extraction: balanceAfterMonths() and
     * yearStartBalances() are two entry points onto one recurrence, so they
     * must agree at every January the series reports. A second copy of this
     * arithmetic is what would have a linked insurance line item and the debt
     * advisor owing two different figures for one card.
     */
    public function test_balance_after_months_agrees_with_the_year_series(): void
    {
        $debt = $this->debt([
            'balance' => 18000, 'apr_pct' => 9.5, 'minimum_payment' => 320,
            'monthly_charge' => 40,
        ]);

        $series = $this->calculator->yearStartBalances($debt, $this->today);

        foreach ($series as $year => $expected) {
            if ($year === $this->today->year) {
                continue;
            }

            $months = $this->today->diffInMonths(Carbon::create($year, 1, 1));

            $this->assertEqualsWithDelta(
                $expected,
                $this->calculator->balanceAfterMonths($debt, $this->today, (int) $months),
                0.01,
                "January {$year} disagrees between the two entry points",
            );
        }
    }

    public function test_balance_after_months_honours_a_promo_rate_from_the_anchor(): void
    {
        // The promo runs three months past the anchor, so months 1-3 accrue at
        // 0% and months 4-6 at 24%. Anchoring on `$from` rather than on today
        // is the whole point: a promo that lapsed after the last confirmation
        // is honored for exactly the months it covered.
        $debt = $this->debt([
            'balance' => 6000, 'apr_pct' => 24, 'minimum_payment' => 300,
            'promo_apr_pct' => 0, 'promo_ends_on' => $this->today->copy()->addMonths(3),
        ]);

        $free = $this->calculator->balanceAfterMonths($debt, $this->today, 3);
        $this->assertEqualsWithDelta(6000 - 900, $free, 0.01);

        // Three more months, now accruing — so more than three payments' worth
        // is still owed against the interest-free run.
        $after = $this->calculator->balanceAfterMonths($debt, $this->today, 6);
        $this->assertGreaterThan($free - 900, $after);
    }

    public function test_balance_after_months_holds_at_a_balance_target(): void
    {
        $debt = $this->debt([
            'balance' => 5000, 'apr_pct' => 0, 'minimum_payment' => 1000,
            'balance_target' => 2000,
        ]);

        $this->assertEqualsWithDelta(2000, $this->calculator->balanceAfterMonths($debt, $this->today, 24), 0.01);
    }

    public function test_balance_after_months_projects_upward_when_the_minimum_cannot_cover_interest(): void
    {
        // The case the review exists to surface: a reader who has "kept paying"
        // for a year may owe more than the figure they typed, not less.
        $debt = $this->debt(['balance' => 10000, 'apr_pct' => 29.99, 'minimum_payment' => 50]);

        $this->assertGreaterThan(10000, $this->calculator->balanceAfterMonths($debt, $this->today, 12));
    }

    public function test_balance_after_months_returns_the_stored_figure_for_no_elapsed_time(): void
    {
        $debt = $this->debt(['balance' => 4200, 'apr_pct' => 15, 'minimum_payment' => 100]);

        $this->assertEqualsWithDelta(4200, $this->calculator->balanceAfterMonths($debt, $this->today, 0), 0.01);
    }
}
