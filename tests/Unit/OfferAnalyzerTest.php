<?php

namespace Tests\Unit;

use App\DebtPlanning\ActionRegistry;
use App\Enums\PaymentTier;
use App\Models\DebtAccount;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use App\Services\OfferAnalyzer;
use App\Services\PaymentAxis;
use App\Support\PaymentCapacity;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OfferAnalyzerTest extends TestCase
{
    private OfferAnalyzer $analyzer;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analyzer = new OfferAnalyzer(new PaymentAxis(
            new DebtPlanProjector(new DebtPayoffCalculator, new ActionRegistry(app())),
        ));
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function debt(array $attributes = []): DebtAccount
    {
        return (new DebtAccount)->forceFill($attributes + [
            'id' => 1,
            'name' => 'Visa',
            'balance' => 6000,
            'apr_pct' => 10.4,
            'promo_apr_pct' => null,
            'promo_ends_on' => null,
            'deferred_interest' => false,
            'minimum_payment' => 150,
            'balance_target' => null,
            'pay_by_date' => null,
        ]);
    }

    /** The worked example's terms: 5% fee, 0% for 12 months. */
    private function offer(array $overrides = []): array
    {
        return $overrides + [
            'sources' => [['debt_id' => 1, 'amount' => null]],
            'offer_kind' => 'balance_transfer',
            'name' => null,
            'lump_sum' => 0,
            'fee_pct' => 5,
            'fee_min' => null,
            'fee_max' => null,
            'promo_months' => 12,
            'promo_apr_pct' => 0,
            'goto_apr_pct' => 10.4,
            'term_months' => null,
            'deferred_interest' => false,
            'payment' => null,
        ];
    }

    private function capacity(
        ?float $debtBudget = 240,
        ?float $unallocated = 150,
        ?float $savings = 4200,
    ): PaymentCapacity {
        return PaymentCapacity::make(2026, 150, $debtBudget, $unallocated, $savings);
    }

    private function analyze(array $overrides = [], ?PaymentCapacity $capacity = null, ?DebtAccount $debt = null): array
    {
        return $this->analyzer->analyze(
            collect([$debt ?? $this->debt()]),
            $this->offer($overrides),
            $capacity ?? $this->capacity(),
            null,
            $this->today,
        );
    }

    /**
     * The same offer against a selection of several debts.
     *
     * @param  array<int, DebtAccount>  $debts
     */
    private function analyzeMany(array $debts, array $overrides = []): array
    {
        $sources = array_map(fn (DebtAccount $d) => ['debt_id' => $d->id, 'amount' => null], $debts);

        return $this->analyzer->analyze(
            collect($debts),
            $this->offer($overrides + ['sources' => $sources]),
            $this->capacity(2000, 2000, 4200),
            null,
            $this->today,
        );
    }

    /**
     * A card caps balance plus fee, and the fee is posted on top of what
     * moves, so the room under a limit is the limit over (1 + rate) unless
     * the fee's floor or cap binds, settled to the cent against the fee's own
     * rounding.
     */
    public function test_the_room_under_a_credit_limit_leaves_space_for_the_fee(): void
    {
        // The persona repro: 3% on a $10,000 limit. $9,708.74 + $291.26 fits
        // exactly; a cent more and the fee still rounds to $291.26, overflowing.
        $this->assertSame(9708.74, $this->analyzer->roomUnder(10000, $this->offer(['fee_pct' => 3])));

        // A flat floor binds on a small limit: $1,000 less the $75 minimum.
        $this->assertSame(925.0, $this->analyzer->roomUnder(1000, $this->offer(['fee_pct' => 3, 'fee_min' => 75])));

        // A cap binds on a large one: $50,000 less the $200 most it charges.
        $this->assertSame(49800.0, $this->analyzer->roomUnder(50000, $this->offer(['fee_pct' => 3, 'fee_max' => 200])));

        // No fee, no difference; and a limit the minimum fee fills has no room.
        $this->assertSame(10000.0, $this->analyzer->roomUnder(10000, $this->offer(['fee_pct' => 0])));
        $this->assertSame(0.0, $this->analyzer->roomUnder(50, $this->offer(['fee_pct' => 3, 'fee_min' => 50])));
    }

    public function test_the_worked_example_still_pins_through_the_new_engine(): void
    {
        // The regression pin the whole feature is anchored on. It survived the
        // move from overwriting each debt's minimum to driving the payment
        // through the plan's monthly pool, which is what makes that change safe.
        $analysis = $this->analyze();

        $this->assertSame(300.0, $analysis['fee']);
        $this->assertEqualsWithDelta(1399.35, $analysis['stay_now']['total_cost'], 0.01);
        $this->assertEqualsWithDelta(1034.05, $analysis['transfer_now']['total_cost'], 0.01);
        $this->assertEqualsWithDelta(5.8, $analysis['fee_in_months'], 0.05);

        $worse = $this->analyze(['goto_apr_pct' => 24.99]);
        $this->assertEqualsWithDelta(2933.64, $worse['transfer_now']['total_cost'], 0.01);
    }

    public function test_the_grid_samples_the_payments_whose_figures_get_printed(): void
    {
        $analysis = $this->analyze();
        $points = $analysis['curve']['points'];

        // Rounding these onto a neighboring step would have the page quote a
        // total for a payment it never simulated.
        $this->assertContains($analysis['current_payment'], $points, 'today\'s payment must be an exact sample');
        $this->assertContains($analysis['higher_payment'], $points, 'the offer\'s asking payment must be sampled');
        $this->assertContains(
            $analysis['capacity']->fundedCeiling(),
            $points,
            'the budget ceiling must be sampled — the best-move card prints its figures',
        );
    }

    public function test_the_grid_is_ordered_bounded_and_starts_at_the_current_payment(): void
    {
        $points = $this->analyze()['curve']['points'];

        $this->assertLessThanOrEqual(OfferAnalyzer::MAX_POINTS, count($points));
        $this->assertGreaterThan(20, count($points), 'too coarse to read as a curve');
        $this->assertSame(150.0, $points[0]);

        $sorted = $points;
        sort($sorted);
        $this->assertSame($sorted, $points);
        $this->assertSame(array_values(array_unique($points)), $points);
    }

    public function test_the_curve_is_sampled_not_interpolated(): void
    {
        $analysis = $this->analyze();
        $curve = $analysis['curve'];

        $index = array_search($analysis['current_payment'], $curve['points'], true);
        $stay = $curve['series'][0]['values'][$index];
        $offer = $curve['series'][1]['values'][$index];

        // The 2x2 is projected separately from the sweep, so agreeing to the
        // cent is a real cross-check that a curve point is a real simulation.
        $this->assertSame($analysis['stay_now']['total_cost'], $stay['total_cost']);
        $this->assertSame($analysis['transfer_now']['total_cost'], $offer['total_cost']);
        $this->assertSame($analysis['stay_now']['months'], $stay['months']);
    }

    public function test_total_cost_falls_as_the_payment_rises(): void
    {
        $curve = $this->analyze()['curve'];

        $previous = null;
        foreach ($curve['series'][0]['values'] as $value) {
            if ($value === null) {
                continue;
            }
            if ($previous !== null) {
                $this->assertLessThanOrEqual($previous + 0.01, $value['total_cost']);
            }
            $previous = $value['total_cost'];
        }
    }

    public function test_a_payment_that_never_clears_the_balance_is_null(): void
    {
        // $10/mo against $6,000 at 25% does not cover the interest, so there is
        // no total — a null, never a plotted number.
        $debt = $this->debt(['balance' => 6000, 'apr_pct' => 25, 'minimum_payment' => 10]);
        $curve = $this->analyze(['goto_apr_pct' => 25], $this->capacity(2000, 2000, null), $debt)['curve'];

        $this->assertNull($curve['series'][0]['values'][0], 'the lowest payment never pays off');
        $this->assertNotNull(
            $curve['series'][0]['values'][count($curve['points']) - 1],
            'the highest payment on the axis must pay off, or the axis is wrong',
        );
    }

    public function test_the_bands_are_contiguous_ordered_and_gapless(): void
    {
        $curve = $this->analyze()['curve'];
        $zones = $curve['zones'];

        $this->assertNotEmpty($zones);
        $this->assertSame($curve['floor'], $zones[0]['from']);
        $this->assertSame($curve['top'], $zones[count($zones) - 1]['to']);

        foreach ($zones as $i => $zone) {
            $this->assertGreaterThan($zone['from'], $zone['to'], 'a zero-width band cannot be drawn');
            if ($i > 0) {
                $this->assertSame($zones[$i - 1]['to'], $zone['from'], 'bands must not leave a gap');
                $this->assertNotSame($zones[$i - 1]['tier'], $zone['tier'], 'runs must be collapsed');
            }
        }
    }

    public function test_the_bands_step_down_and_never_step_back_up(): void
    {
        // draw x months is not monotone in the payment, so an honest per-point
        // scan can dip back under the savings balance and produce stripes. The
        // clamp is what keeps the band one contiguous region a reader can act on.
        // PaymentTier::rank() is the ordering the clamp itself uses, so this
        // reads the same declaration rather than keeping a second copy of it
        // that a new tier could be added to only one of.
        $previous = -1;
        foreach ($this->analyze()['curve']['zones'] as $zone) {
            $rank = PaymentTier::from($zone['tier'])->rank();
            $this->assertGreaterThan($previous, $rank);
            $previous = $rank;
        }
    }

    public function test_the_first_two_bands_end_where_the_ceilings_are(): void
    {
        $curve = $this->analyze()['curve'];
        $byTier = collect($curve['zones'])->keyBy('tier');

        // committed 150 + debtBudget 240 = 390; + unallocated 150 = 540.
        $this->assertSame(390.0, $byTier[PaymentTier::DebtBudget->value]['to']);
        $this->assertSame(540.0, $byTier[PaymentTier::Unallocated->value]['to']);
    }

    public function test_a_blind_capacity_draws_no_bands_at_all(): void
    {
        // A band built from the minimums alone would claim the budget covers
        // exactly the minimums, which is not what having no budget means.
        $curve = $this->analyze([], PaymentCapacity::make(2026, 150, null, null, null))['curve'];

        $this->assertSame([], $curve['zones']);
        $this->assertTrue($curve['capacity']['blind']);
    }

    public function test_the_crossover_is_flagged_approximate(): void
    {
        $markers = collect($this->analyze()['curve']['markers']);
        $crossover = $markers->firstWhere('key', 'crossover');

        $this->assertNotNull($crossover, 'the worked example swaps courses on the way up');
        $this->assertTrue($crossover['approximate'], 'a scanned sign change is only good to one grid step');
    }

    public function test_the_markers_are_ordered_and_name_the_current_payment(): void
    {
        $markers = $this->analyze()['curve']['markers'];

        $payments = array_column($markers, 'payment');
        $sorted = $payments;
        sort($sorted);
        $this->assertSame($sorted, $payments);
        $this->assertSame(150.0, $markers[0]['payment']);
    }

    /**
     * The reach is what the reader could plausibly pay — but on this page one
     * of those things is the offer's own asking price, so the axis has to be
     * told to stretch to it or the marker naming it falls off the edge.
     */
    public function test_the_axis_reaches_what_the_offer_asks_for(): void
    {
        $curve = $this->analyze()['curve'];
        $clearing = collect($curve['markers'])->firstWhere('key', 'clearing');

        $this->assertNotNull($clearing);
        $this->assertGreaterThanOrEqual($curve['floor'], $clearing['payment']);
        $this->assertLessThanOrEqual($curve['top'], $clearing['payment']);
    }

    public function test_the_best_move_never_recommends_spending_savings(): void
    {
        // The savings band is shown and described; calling one *best* would be
        // the instruction the debt-savings contact rule declines to issue.
        $best = $this->analyze()['best_move'];

        $this->assertNotNull($best);
        $this->assertLessThanOrEqual(540.0, $best['payment'], 'the funded ceiling is the ceiling on advice');
        $this->assertSame(540.0, $best['payment'], 'cost falls with payment, so the best funded point is the top one');
        $this->assertNotNull($best['saved_vs_today']);
    }

    /**
     * Two cards at $310/mo and a budget that covers $1,110: the transfer is
     * the best move, and nearly all of what that saves against today is the
     * bigger payment, which staying put could have had too.
     */
    public function test_the_best_move_credits_the_offer_only_with_the_same_payment_saving(): void
    {
        $analysis = $this->analyzer->analyze(
            collect([
                $this->debt(['id' => 1, 'name' => 'Card A', 'balance' => 8450, 'apr_pct' => 27.49, 'minimum_payment' => 255]),
                $this->debt(['id' => 2, 'name' => 'Store card', 'balance' => 1380, 'apr_pct' => 29.99, 'minimum_payment' => 55]),
            ]),
            $this->offer([
                'sources' => [['debt_id' => 1, 'amount' => null], ['debt_id' => 2, 'amount' => null]],
                'fee_pct' => 3, 'promo_months' => 18, 'goto_apr_pct' => 24.99, 'credit_limit' => 10000,
            ]),
            PaymentCapacity::make(2026, 310, 310, 490, null),
            null,
            $this->today,
        );
        $best = $analysis['best_move'];

        $this->assertSame('offer', $best['course']);
        $this->assertSame(1110.0, $best['payment']);
        $this->assertSame(294.04, $best['total_cost']);
        $this->assertSame(1287.05, $best['stay_cost_same_payment']);
        $this->assertSame(993.01, $best['saved_vs_same_payment']);
        $this->assertSame(8095.21, $analysis['stay_now']['total_cost']);
        $this->assertSame(7801.17, $best['saved_vs_today']);
    }

    public function test_the_same_payment_saving_is_null_when_staying_put_never_pays_off(): void
    {
        // At 40% on $6,000 the interest alone is $200 a month, and $150 is all
        // the budget covers.
        $best = $this->analyze(
            ['goto_apr_pct' => 5],
            PaymentCapacity::make(2026, 150, 0, 0, null),
            $this->debt(['apr_pct' => 40]),
        )['best_move'];

        $this->assertSame('offer', $best['course']);
        $this->assertSame(150.0, $best['payment']);
        $this->assertNull($best['stay_cost_same_payment']);
        $this->assertNull($best['saved_vs_same_payment']);
        $this->assertNull($best['saved_vs_today']);

        // At $300 staying put does clear, so the offer has a saving there and
        // still none against today, where there is no total to subtract from.
        $best = $this->analyze(
            ['goto_apr_pct' => 5],
            PaymentCapacity::make(2026, 150, 150, 0, null),
            $this->debt(['apr_pct' => 40]),
        )['best_move'];

        $this->assertSame(300.0, $best['payment']);
        $this->assertGreaterThan(0, $best['saved_vs_same_payment']);
        $this->assertNull($best['saved_vs_today']);
    }

    public function test_staying_put_as_the_best_move_saves_nothing_at_its_own_payment(): void
    {
        $best = $this->analyze(['fee_pct' => 30])['best_move'];

        $this->assertSame('stay', $best['course']);
        $this->assertSame(0.0, $best['saved_vs_same_payment']);
        $this->assertGreaterThan(0, $best['saved_vs_today']);
    }

    public function test_there_is_no_best_move_without_a_budget_to_be_best_within(): void
    {
        $this->assertNull(
            $this->analyze([], PaymentCapacity::make(2026, 150, null, null, null))['best_move'],
        );
    }

    public function test_the_slider_opens_on_the_best_affordable_move(): void
    {
        $analysis = $this->analyze();

        $this->assertSame(
            $analysis['best_move']['index'],
            $analysis['curve']['selected'],
            'the page should lead with an answer the reader can act on',
        );
        $this->assertSame($analysis['best_move']['payment'], $analysis['selected_payment']);
    }

    public function test_a_requested_payment_snaps_to_the_nearest_sampled_point(): void
    {
        $analysis = $this->analyzer->analyze(
            collect([$this->debt()]),
            $this->offer(),
            $this->capacity(),
            412.37,
            $this->today,
        );

        $selected = $analysis['selected_payment'];
        $this->assertContains($selected, $analysis['curve']['points']);
        $this->assertLessThan(30, abs($selected - 412.37));
    }

    public function test_a_loan_course_does_not_exist_below_its_contractual_payment(): void
    {
        $analysis = $this->analyze([
            'offer_kind' => 'consolidation_loan',
            'fee_pct' => 1,
            'goto_apr_pct' => 11,
            'term_months' => 36,
            'promo_months' => null,
            'promo_apr_pct' => null,
        ]);

        $loan = $analysis['curve']['series'][1];
        $contractual = $this->analyzer->clearingPayment(6060, 11, 36);

        // Not the same statement as "never pays off": the course is unavailable,
        // and available_from is what tells the renderer which it is.
        $this->assertEqualsWithDelta($contractual, $loan['available_from'], 0.01);
        $this->assertNull($loan['values'][0], 'below its own payment the loan is not on offer');
        $this->assertSame('Take the loan', $loan['label']);
    }

    public function test_a_lump_sum_is_charged_to_both_courses(): void
    {
        // Money the user holds can be spent either way. Charging it only to the
        // offer would flatter it exactly as omitting the fee would.
        $without = $this->analyze();
        $with = $this->analyze(['lump_sum' => 2000]);

        $this->assertLessThan($without['stay_now']['total_cost'], $with['stay_now']['total_cost']);
        $this->assertLessThan($without['transfer_now']['total_cost'], $with['transfer_now']['total_cost']);
    }

    public function test_a_lump_sum_is_taken_before_the_transfer_so_the_fee_is_smaller(): void
    {
        // The fee is a percentage of what moves, so paying down first is the
        // cheaper ordering and the tool models the cheaper one.
        $this->assertSame(200.0, $this->analyze(['lump_sum' => 2000])['fee']);
    }

    public function test_a_lump_sum_cannot_also_fund_the_monthly_payment(): void
    {
        $analysis = $this->analyze(['lump_sum' => 2000]);

        $this->assertSame(2200.0, $analysis['capacity']->savings, '$4,200 less the $2,000 already spent');
    }

    public function test_a_partial_transfer_leaves_two_debts_sharing_one_payment(): void
    {
        // The invariant the pool exists to hold: both courses are paid the same
        // each month. Two debts each carrying the whole payment as a minimum
        // would compare a $340/mo course against a $680/mo one.
        $analysis = $this->analyze(['sources' => [['debt_id' => 1, 'amount' => 3000]]]);

        $this->assertSame(150.0, $analysis['fee'], '5% of the $3,000 that actually moves');
        $this->assertSame(
            $analysis['current_payment'],
            $analysis['curve']['series'][1]['available_from'],
            'the old card and the new one share the payment, so the course starts at today\'s',
        );
        $this->assertFalse($analysis['needs_more']);
        $this->assertEqualsWithDelta(150.0, $analysis['transfer_now']['monthly_total'], 0.01);
    }

    /**
     * The reported case, a loan whose contract is more than the card costs
     * today: the headline subtracted a course paid at the loan's figure from
     * one paid at today's, and called the difference a saving.
     */
    public function test_an_offer_needing_more_than_today_is_compared_at_what_it_needs(): void
    {
        $analysis = $this->analyze([
            'offer_kind' => 'consolidation_loan', 'term_months' => 12, 'goto_apr_pct' => 8, 'fee_pct' => 0,
        ]);
        $least = $analysis['least_payment'];

        $this->assertTrue($analysis['needs_more']);
        $this->assertGreaterThan($analysis['current_payment'], $least);
        $this->assertNull($analysis['transfer_now'], 'there is no such course at today\'s payment');
        $this->assertEqualsWithDelta($least, $analysis['stay_least']['monthly_total'], 0.01);
        $this->assertEqualsWithDelta($least, $analysis['transfer_least']['monthly_total'], 0.01);
        $this->assertGreaterThanOrEqual($least, $analysis['higher_payment']);

        $saving = round($analysis['stay_least']['total_cost'] - $analysis['transfer_least']['total_cost'], 2);
        $this->assertStringContainsString('at $'.number_format($least, 2).'/mo', $analysis['verdict']->headline);
        $this->assertStringContainsString('$'.number_format($saving, 2), $analysis['verdict']->headline);
    }

    public function test_a_debt_on_a_deadline_counts_at_what_the_deadline_needs(): void
    {
        $debt = $this->debt(['pay_by_date' => Carbon::create(2027, 7, 1)]);
        $analysis = $this->analyze([], null, $debt);

        $this->assertGreaterThan(500, $analysis['current_payment']);
        $this->assertEqualsWithDelta($analysis['current_payment'], $analysis['stay_now']['monthly_total'], 0.01);
        $this->assertFalse($analysis['needs_more']);
    }

    public function test_one_offer_charges_one_fee_across_every_ticked_balance(): void
    {
        // The whole reason a transfer takes a list. Spelt as three actions it
        // charged the floor three times, pushed three hypothetical cards, and
        // committed three copies of the same payment.
        $analysis = $this->analyzeMany([
            $this->debt(['id' => 1, 'balance' => 2000, 'minimum_payment' => 50]),
            $this->debt(['id' => 2, 'name' => 'Store', 'balance' => 1000, 'minimum_payment' => 30]),
            $this->debt(['id' => 3, 'name' => 'Amex', 'balance' => 500, 'minimum_payment' => 20]),
        ], ['fee_min' => 400]);

        $this->assertSame(400.0, $analysis['fee'], 'the floor is charged once on the aggregate');
        $this->assertSame(3500.0, $analysis['moved']);
    }

    public function test_the_new_card_is_paid_what_the_ticked_balances_already_cost(): void
    {
        // No minimum_payment is posted; MinimumRule falls back to the sources'
        // own sum, so the two surfaces cannot disagree about where it comes from.
        $analysis = $this->analyzeMany([
            $this->debt(['id' => 1, 'balance' => 2000, 'minimum_payment' => 50]),
            $this->debt(['id' => 2, 'name' => 'Store', 'balance' => 1000, 'minimum_payment' => 30]),
        ]);

        $this->assertSame(80.0, $analysis['current_payment']);
        $this->assertSame(80.0, $analysis['curve']['series'][1]['available_from']);
    }

    public function test_both_courses_are_paid_the_same_each_month_across_a_selection(): void
    {
        // The pool invariant, which is what a selection leans on hardest: the
        // stay course holds two debts and the offer course holds one new card,
        // and neither may quietly outspend the other.
        $analysis = $this->analyzeMany([
            $this->debt(['id' => 1, 'balance' => 2000, 'minimum_payment' => 50]),
            $this->debt(['id' => 2, 'name' => 'Store', 'balance' => 1000, 'minimum_payment' => 30]),
        ]);

        $this->assertSame(
            $analysis['stay_now']['monthly_total'],
            $analysis['transfer_now']['monthly_total'],
        );
    }

    public function test_a_lump_sum_is_apportioned_in_the_plans_own_payment_order(): void
    {
        // Invisible on the offer course — the same total moves however the cash
        // was split — so it is the stay column this decides. Paying the cheap
        // debt down first there would flatter the offer.
        $analysis = $this->analyzeMany([
            $this->debt(['id' => 1, 'name' => 'Cheap', 'balance' => 2000, 'apr_pct' => 5, 'minimum_payment' => 50]),
            $this->debt(['id' => 2, 'name' => 'Dear', 'balance' => 2000, 'apr_pct' => 25, 'minimum_payment' => 50]),
        ], ['lump_sum' => 1500]);

        // The dearest debt is paid first, and takes the whole lump.
        $sources = $analysis['sources'];
        $this->assertSame('Dear', $sources[0]['debt']->name);
        $this->assertSame(1500.0, $sources[0]['lump']);
        $this->assertSame(500.0, $sources[0]['after_lump']);
        $this->assertSame('Cheap', $sources[1]['debt']->name);
        $this->assertSame(0.0, $sources[1]['lump']);
    }

    public function test_the_payload_carries_no_schedules_payoffs_or_models(): void
    {
        // One projector result holds a row per month and a collection of live
        // Eloquent models. Shipping either into the page would balloon it and
        // serialize framework internals; this is the pin that says so.
        $json = json_encode($this->analyze()['curve']);

        $this->assertStringNotContainsString('schedule', $json);
        $this->assertStringNotContainsString('payoffs', $json);
        $this->assertStringNotContainsString('minimum_payment', $json);
        $this->assertLessThan(60_000, strlen($json), 'the curve is embedded in the page');
    }

    public function test_each_sampled_point_carries_only_scalars(): void
    {
        foreach ($this->analyze()['curve']['series'] as $series) {
            foreach ($series['values'] as $value) {
                if ($value === null) {
                    continue;
                }
                $this->assertSame(
                    ['total_cost', 'total_interest', 'months', 'debt_free_date', 'held_balance', 'fees', 'deferred_at_risk'],
                    array_keys($value),
                );
            }
        }
    }
}
