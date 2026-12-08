<?php

namespace Tests\Unit;

use App\DebtPlanning\ActionRegistry;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class DebtPlanProjectorTest extends TestCase
{
    private DebtPlanProjector $projector;

    private Carbon $today;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projector = new DebtPlanProjector(
            new DebtPayoffCalculator,
            new ActionRegistry(app()),
        );
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function debt(array $attributes): DebtAccount
    {
        $id = $this->nextId++;

        return (new DebtAccount)->forceFill($attributes + ['id' => $id, 'name' => 'Debt '.$id]);
    }

    private function settings(array $attributes = []): DebtPlanSetting
    {
        return (new DebtPlanSetting)->forceFill($attributes + [
            'strategy' => 'avalanche',
            'monthly_pool' => null,
            'extra_payment' => 0,
            'rollover' => true,
            'min_cascade_apr' => 0,
        ]);
    }

    private function plan(array $attributes, array $actions = []): DebtPlan
    {
        $plan = (new DebtPlan)->forceFill($attributes + [
            'id' => 100 + $this->nextId++,
            'name' => 'Plan',
            'strategy' => 'avalanche',
            'monthly_pool' => null,
            'extra_payment' => 0,
            'rollover' => true,
            'min_cascade_apr' => 0,
        ]);

        $plan->setRelation('actions', new Collection(array_map(
            fn (array $a, int $i) => (new DebtPlanAction)->forceFill([
                'id' => $i + 1, 'plan_id' => $plan->id, 'sort_order' => $i,
            ] + $a),
            $actions,
            array_keys($actions),
        )));

        return $plan;
    }

    public function test_the_baseline_projects_the_debts_as_they_stand(): void
    {
        $debts = collect([$this->debt(['balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200])]);

        $baseline = $this->projector->project(null, $debts, $this->settings(), $this->today);

        $this->assertTrue($baseline['is_baseline']);
        $this->assertSame('Current course', $baseline['name']);
        $this->assertSame(7, $baseline['months']);
        $this->assertSame(0.0, $baseline['fees']);
        $this->assertSame($baseline['total_interest'], $baseline['total_cost']);
    }

    /**
     * The Overview's one-line pointer reads the course's own projection, while
     * the Debts tab renders the avalanche run of strategies(). The two are only
     * the same run because project() runs avalanche with the same settings;
     * this pins that, so the Overview and the Debts tab cannot come to name
     * different debts.
     */
    public function test_the_course_payoff_order_is_the_debts_tab_payoff_order(): void
    {
        $debts = collect([
            $this->debt(['name' => 'Car', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250]),
            $this->debt(['name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90]),
            $this->debt(['name' => 'Store', 'balance' => 600, 'apr_pct' => 25, 'minimum_payment' => 30]),
        ]);
        $settings = $this->settings(['extra_payment' => 150, 'min_cascade_apr' => 0]);

        $course = $this->projector->project(null, $debts, $settings, $this->today);
        $advice = $this->projector->strategies(null, $debts, $settings, $this->today);

        $this->assertSame($advice['avalanche']['payoffs'], $course['payoffs']);
        $this->assertSame(['Store', 'Visa', 'Car'], array_column($course['payoffs'], 'name'));
    }

    /**
     * Where the extra goes is not the order the debts finish in. With nothing
     * past the minimums, a $250/mo car loan clears before a $90/mo card at
     * 22% — so `payoffs` leads with the car, while the avalanche the course
     * pays in puts anything extra on the card. Caught in a browser: the
     * Overview's next-step line used to read `payoffs` and said "toward Car".
     */
    public function test_focus_is_the_ranking_the_extra_goes_to_not_the_finishing_order(): void
    {
        $debts = collect([
            $this->debt(['name' => 'Car', 'balance' => 7400, 'apr_pct' => 6, 'minimum_payment' => 250]),
            $this->debt(['name' => 'Visa', 'balance' => 2600, 'apr_pct' => 22, 'minimum_payment' => 90]),
        ]);
        $settings = $this->settings(['extra_payment' => 0, 'min_cascade_apr' => 0]);

        $course = $this->projector->project(null, $debts, $settings, $this->today);

        $this->assertSame('Car', $course['payoffs'][0]['name']);
        $this->assertSame(['Visa', 'Car'], $course['focus']);
    }

    /**
     * The Debts tab's list and the payoff-order explainer both say "pay the top
     * one first", so both read `ranked()`: the finishing list re-sorted into
     * `focus` order, each debt keeping its own clearing date. Checked on both
     * strategies, since snowball's fixed smallest-balance order disagrees with
     * its finishing order the same way — a $1,200 loan at $600/mo clears in
     * two months, ahead of the $1,000 card the extra is going to.
     */
    public function test_ranked_lists_payoffs_in_the_order_the_extra_goes(): void
    {
        $debts = collect([
            $this->debt(['name' => 'Car', 'balance' => 7400, 'apr_pct' => 6, 'minimum_payment' => 250]),
            $this->debt(['name' => 'Visa', 'balance' => 2600, 'apr_pct' => 22, 'minimum_payment' => 90]),
        ]);
        $settings = $this->settings(['extra_payment' => 0, 'min_cascade_apr' => 0]);

        $avalanche = $this->projector->strategies(null, $debts, $settings, $this->today)['avalanche'];
        $ranked = DebtPayoffCalculator::ranked($avalanche);

        $this->assertSame(['Visa', 'Car'], array_column($ranked, 'name'));
        // Re-sorted, not rebuilt: every payoff keeps its own date and payment.
        $byName = array_column($avalanche['payoffs'], null, 'name');
        foreach ($ranked as $payoff) {
            $this->assertSame($byName[$payoff['name']], $payoff);
        }

        $debts = collect([
            $this->debt(['name' => 'Loan', 'balance' => 1200, 'apr_pct' => 5, 'minimum_payment' => 600]),
            $this->debt(['name' => 'Store', 'balance' => 1000, 'apr_pct' => 10, 'minimum_payment' => 25]),
        ]);
        $snowball = $this->projector->strategies(null, $debts, $settings, $this->today)['snowball'];

        $this->assertSame('Loan', $snowball['payoffs'][0]['name']);
        $this->assertSame(['Store', 'Loan'], array_column(DebtPayoffCalculator::ranked($snowball), 'name'));
    }

    public function test_projecting_a_plan_leaves_the_real_debts_untouched(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 10.4, 'minimum_payment' => 150]);
        $debts = collect([$card]);

        $plan = $this->plan([], [[
            'type' => 'balance_transfer',
            'params' => [
                'from_debt_id' => $card->id, 'name' => 'Transfer', 'amount' => null,
                'fee_pct' => 5, 'fee_min' => null, 'fee_max' => null,
                'promo_months' => 12, 'promo_apr_pct' => 0, 'goto_apr_pct' => 10.4,
                'deferred_interest' => false, 'minimum_payment' => 150,
            ],
        ]]);

        $this->projector->project($plan, $debts, $this->settings(), $this->today);

        $this->assertSame('6000.00', $card->balance);
        $this->assertSame(1, $debts->count());
    }

    public function test_the_worked_balance_transfer_example(): void
    {
        // $6,000 at 10.4%, $150/mo, against a 0%-for-12-months offer with a 5%
        // ($300) fee. The whole feature exists because the verdict flips on the
        // go-to rate, which no offer advertises — so these four figures are the
        // regression pin for it.
        $offer = fn (float $goto) => [[
            'type' => 'balance_transfer',
            'params' => [
                'from_debt_id' => 1, 'name' => 'Transfer', 'amount' => null,
                'fee_pct' => 5, 'fee_min' => null, 'fee_max' => null,
                'promo_months' => 12, 'promo_apr_pct' => 0, 'goto_apr_pct' => $goto,
                'deferred_interest' => false, 'minimum_payment' => 150,
            ],
        ]];
        $card = fn (float $payment = 150) => collect([
            (new DebtAccount)->forceFill([
                'id' => 1, 'name' => 'Card', 'balance' => 6000,
                'apr_pct' => 10.4, 'minimum_payment' => $payment,
            ]),
        ]);

        $stay = $this->projector->project(null, $card(), $this->settings(), $this->today);
        $this->assertSame(50, $stay['months']);
        $this->assertEqualsWithDelta(1399.35, $stay['total_cost'], 0.01);

        $cheap = $this->projector->project($this->plan([], $offer(10.4)), $card(), $this->settings(), $this->today);
        $this->assertSame(47, $cheap['months']);
        $this->assertSame(300.0, $cheap['fees']);
        $this->assertEqualsWithDelta(1034.05, $cheap['total_cost'], 0.01);

        // Same offer, same fee, ordinary go-to rate: $1,534 worse than doing nothing
        $dear = $this->projector->project($this->plan([], $offer(24.99)), $card(), $this->settings(), $this->today);
        $this->assertSame(60, $dear['months']);
        $this->assertEqualsWithDelta(2933.64, $dear['total_cost'], 0.01);
        $this->assertGreaterThan($stay['total_cost'], $dear['total_cost']);

        // And the honest advice: paying more beats every version of the offer
        $more = $this->projector->project(null, $card(250), $this->settings(), $this->today);
        $this->assertSame(28, $more['months']);
        $this->assertEqualsWithDelta(755.88, $more['total_cost'], 0.01);
        $this->assertLessThan($cheap['total_cost'], $more['total_cost']);
    }

    public function test_a_lump_sum_applies_before_the_simulation(): void
    {
        $card = $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 100]);
        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $card->id, 'amount' => 1500],
        ]]);

        $baseline = $this->projector->project(null, collect([$card]), $this->settings(), $this->today);
        $withLump = $this->projector->project($plan, collect([$card]), $this->settings(), $this->today);

        $this->assertLessThan($baseline['months'], $withLump['months']);
        $this->assertLessThan($baseline['total_interest'], $withLump['total_interest']);
        $this->assertSame(0.0, $withLump['fees']);
    }

    public function test_a_lump_sum_that_clears_a_debt_removes_it_from_the_plan(): void
    {
        $card = $this->debt(['balance' => 500, 'apr_pct' => 18, 'minimum_payment' => 50]);
        $other = $this->debt(['balance' => 2000, 'apr_pct' => 9, 'minimum_payment' => 60]);
        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $card->id, 'amount' => 500],
        ]]);

        $projection = $this->projector->project($plan, collect([$card, $other]), $this->settings(), $this->today);

        $this->assertCount(1, $projection['debts']);
        $this->assertSame($other->id, $projection['debts']->first()->id);
    }

    public function test_an_action_naming_a_missing_debt_does_nothing(): void
    {
        $card = $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 100]);
        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => 9999, 'amount' => 1500],
        ]]);

        $baseline = $this->projector->project(null, collect([$card]), $this->settings(), $this->today);
        $broken = $this->projector->project($plan, collect([$card]), $this->settings(), $this->today);

        $this->assertSame($baseline['months'], $broken['months']);
    }

    public function test_an_unknown_action_type_is_skipped_rather_than_fataling(): void
    {
        $card = $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 100]);
        $plan = $this->plan([], [[
            'type' => 'retired_action_from_an_older_release',
            'params' => ['anything' => 1],
        ]]);

        $projection = $this->projector->project($plan, collect([$card]), $this->settings(), $this->today);

        $this->assertNotNull($projection['months']);
    }

    public function test_compare_measures_every_plan_against_the_baseline(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $debts = collect([$card]);

        $aggressive = $this->plan(['name' => 'Pay more', 'monthly_pool' => 400]);
        $lazy = $this->plan(['name' => 'Minimums']);

        $comparison = $this->projector->compare(
            collect([$aggressive, $lazy]),
            $debts,
            $this->settings(),
            $this->today,
        );

        $this->assertSame('Current course', $comparison['baseline']['name']);
        $this->assertSame(1, $comparison['baseline']['slot']);

        [$first, $second] = $comparison['plans'];
        $this->assertSame(2, $first['slot']);
        $this->assertSame(3, $second['slot']);

        // The $400 pool beats doing nothing; the minimums plan matches it
        $this->assertGreaterThan(0, $first['months_saved']);
        $this->assertGreaterThan(0, $first['saved']);
        $this->assertSame(0, $second['months_saved']);
    }

    /**
     * A blank monthly amount means *follow my current course*, not "pay the
     * minimums". It meant the latter by accident for a release: null fell
     * through to the calculator's committedTotal, so a plan left blank was
     * compared — in the same table, on the same page — against a baseline
     * running at a much larger figure, and looked worse for a reason that had
     * nothing to do with its actions.
     */
    public function test_a_plan_that_names_no_amount_follows_the_current_course(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $settings = $this->settings(['monthly_pool' => 400]);

        $inheriting = $this->projector->project($this->plan([]), collect([$card]), $settings, $this->today);
        $baseline = $this->projector->project(null, collect([$card]), $settings, $this->today);

        $this->assertSame(400.0, $inheriting['monthly_total']);
        $this->assertSame($baseline['monthly_total'], $inheriting['monthly_total']);
        $this->assertSame($baseline['months'], $inheriting['months']);
        $this->assertTrue($inheriting['pool_inherited']);
    }

    public function test_a_plan_that_names_its_own_amount_overrides_the_course(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $settings = $this->settings(['monthly_pool' => 400]);

        $own = $this->projector->project(
            $this->plan(['monthly_pool' => 700]),
            collect([$card]),
            $settings,
            $this->today,
        );

        $this->assertSame(700.0, $own['monthly_total']);
        $this->assertFalse($own['pool_inherited']);
    }

    /**
     * Both blank names no figure at all, and the calculator's own committed
     * floor is the right answer — inheritance must not invent one.
     */
    public function test_a_blank_plan_over_a_blank_course_still_pays_the_minimums(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $projection = $this->projector->project($this->plan([]), collect([$card]), $this->settings(), $this->today);

        $this->assertSame(150.0, $projection['monthly_total']);
        $this->assertTrue($projection['pool_inherited']);
    }

    /** The baseline is nobody's inheritor — it *is* the course. */
    public function test_the_baseline_is_never_marked_as_inheriting(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $baseline = $this->projector->project(null, collect([$card]), $this->settings(['monthly_pool' => 400]), $this->today);

        $this->assertFalse($baseline['pool_inherited']);
    }

    /**
     * The current course carries a strategy and a pool of its own now, because
     * applying a plan transplants those onto it — a baseline that could only
     * be expressed as extra-over-minimums had nowhere to put them.
     */
    public function test_the_baseline_honours_the_settings_strategy_and_pool(): void
    {
        $card = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $lazy = $this->projector->project(null, collect([$card]), $this->settings(), $this->today);
        $funded = $this->projector->project(
            null,
            collect([$card]),
            $this->settings(['strategy' => 'snowball', 'monthly_pool' => 400]),
            $this->today,
        );

        $this->assertSame('avalanche', $lazy['strategy']);
        $this->assertSame('snowball', $funded['strategy']);
        $this->assertSame(400.0, $funded['monthly_total']);
        $this->assertLessThan($lazy['months'], $funded['months']);
    }

    public function test_a_ninth_plan_keeps_its_figures_but_surrenders_its_colour(): void
    {
        $card = $this->debt(['balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 200]);
        $plans = collect(array_map(fn (int $i) => $this->plan(['name' => "Plan {$i}"]), range(1, 9)));

        $comparison = $this->projector->compare($plans, collect([$card]), $this->settings(), $this->today);

        $this->assertSame(8, $comparison['plans'][6]['slot']);
        $this->assertNull($comparison['plans'][7]['slot']);
        $this->assertNotNull($comparison['plans'][8]['months']);
    }

    public function test_deferred_interest_at_risk_is_reported_on_the_projection(): void
    {
        $card = $this->debt([
            'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2026-10-01',
            'deferred_interest' => true,
        ]);

        $projection = $this->projector->project(null, collect([$card]), $this->settings(), $this->today);

        $this->assertSame(27.0, $projection['deferred_at_risk']);
    }
}
