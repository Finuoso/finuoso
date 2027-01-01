<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\User;
use App\Support\ViewPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Overview's payment axis: the same engine the offer analyzer draws on,
 * asked of the whole portfolio and of no offer at all.
 *
 * This is the third payment mode made reachable. A balance target and a pay-by
 * date constrain one debt; how much to put toward the debts at all is a budget
 * question, and it was a bare number field with nothing showing what the number
 * bought.
 */
class PortfolioPaymentAxisTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function debts(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
    }

    /** A budget the capacity service can see, or the bands are suppressed. */
    private function budget(): void
    {
        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200,
        ]);
    }

    public function test_the_overview_draws_the_axis_over_every_debt(): void
    {
        $this->debts();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertNotNull($curve);
        $this->assertCount(1, $curve['series'], 'plans are off by default');
        $this->assertSame('course', $curve['series'][0]['key']);
        $this->assertGreaterThan(20, count($curve['points']), 'too coarse to read as a curve');

        // Sampled, not interpolated: every plotted point is a real projection.
        $last = $curve['series'][0]['values'][count($curve['points']) - 1];
        $this->assertNotNull($last);
        $this->assertArrayHasKey('total_cost', $last);
    }

    public function test_the_axis_floor_is_what_the_debts_already_cost(): void
    {
        $this->debts();

        $response = $this->get('/debt-advisor')->assertOk();
        $curve = $response->viewData('curve');

        // 90 + 250 committed, which is also what the projection reports.
        $this->assertEqualsWithDelta(340.0, $curve['floor'], 0.01);
        $this->assertEqualsWithDelta(
            $response->viewData('comparison')['baseline']['monthly_total'],
            $curve['floor'],
            0.01,
        );
    }

    /**
     * The ROADMAP'd floor bug, now portfolio-wide. The floor used to be the sum
     * of the `minimum_payment` columns, while DebtPayoffCalculator commits
     * max(minimum, required-for-pay-by) — so a debt carrying a pay-by date was
     * drawn from a payment the engine silently raises, and the leftmost points
     * on the curve were unreachable in practice.
     */
    public function test_the_floor_honours_a_pay_by_date_the_minimum_does_not_meet(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store card', 'balance' => 6000, 'apr_pct' => 18,
            'minimum_payment' => 50,
            'pay_by_date' => Carbon::today()->addMonths(12)->toDateString(),
        ]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        // Clearing $6,000 inside a year costs far more than $50/mo, so the old
        // column-derived floor would have started the axis at 50.
        $this->assertGreaterThan(400, $curve['floor']);
        $this->assertEqualsWithDelta($curve['floor'], $curve['series'][0]['available_from'], 0.01);
    }

    public function test_paying_more_costs_less_across_the_axis(): void
    {
        $this->debts();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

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

    /**
     * A band built from the minimums alone would tell a user who has budgeted
     * nothing that every payment they make is unfunded — this feature's own
     * failure mode, inverted.
     */
    public function test_no_budget_draws_no_bands(): void
    {
        $this->debts();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertTrue($curve['capacity']['blind']);
        $this->assertSame([], $curve['zones']);
    }

    public function test_a_budget_draws_funding_bands(): void
    {
        $this->debts();
        $this->budget();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertFalse($curve['capacity']['blind']);
        $this->assertNotEmpty($curve['zones']);
    }

    public function test_plan_series_are_opt_in_and_keep_their_comparison_colours(): void
    {
        $this->debts();

        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Snowball it', 'monthly_pool' => 500,
            'extra_payment' => 0, 'rollover' => true, 'min_cascade_apr' => 0,
        ]);
        DebtPlanAction::create([
            'plan_id' => $plan->id, 'type' => 'lump_sum', 'sort_order' => 1,
            'params' => ['debt_id' => DebtAccount::query()->first()->id, 'amount' => 500],
        ]);

        $this->assertCount(1, $this->get('/debt-advisor')->viewData('curve')['series']);

        $this->put('/settings/view-preference', ['key' => 'debt.axis_plans', 'value' => true])
            ->assertOk();

        $response = $this->get('/debt-advisor')->assertOk();
        $curve = $response->viewData('curve');
        $comparison = $response->viewData('comparison');

        $this->assertCount(2, $curve['series']);
        $this->assertSame('Snowball it', $curve['series'][1]['label']);
        // One color per plan across both surfaces.
        $this->assertSame($comparison['plans'][0]['slot'], $curve['series'][1]['slot']);
    }

    /**
     * The baseline line and the current-course card above it are two readings
     * of one projection, which is why the impact row deliberately carries that
     * card's stats in that card's order. The axis used to force rollover on for
     * every course, so with the switch off the two disagreed on screen.
     */
    public function test_the_baseline_line_honours_the_courses_own_rollover_switch(): void
    {
        $this->debts();

        $this->put('/debt-advisor/settings', ['monthly_pool' => 600, 'rollover_to' => 'none'])
            ->assertRedirect('/debt-advisor');

        $response = $this->get('/debt-advisor')->assertOk();
        $curve = $response->viewData('curve');
        $baseline = $response->viewData('comparison')['baseline'];

        $here = $curve['series'][0]['values'][$curve['current_index']];

        $this->assertNotNull($here);
        $this->assertSame($baseline['months'], $here['months']);
        $this->assertSame(
            round((float) $baseline['total_interest'], 2),
            $here['total_interest'],
        );
    }

    /**
     * The reported symptom: a plan's switch moved its comparison-table row and
     * left its line on the chart beside it untouched, because the only thing a
     * course carried out of a plan was its actions.
     */
    public function test_a_plans_rollover_switch_moves_its_own_line(): void
    {
        $this->debts();

        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Stop rolling', 'monthly_pool' => null,
            'extra_payment' => 0, 'rollover' => false, 'min_cascade_apr' => 0,
        ]);

        $this->put('/settings/view-preference', ['key' => 'debt.axis_plans', 'value' => true])
            ->assertOk();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertCount(2, $curve['series']);

        // The plan carries no actions at all, so its debts are the course's
        // debts and the switch is the only difference there is between the two
        // lines. Identical values would mean it was never read.
        $this->assertNotSame(
            $curve['series'][0]['values'],
            $curve['series'][1]['values'],
        );

        $plan->update(['rollover' => true]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertSame(
            $curve['series'][0]['values'],
            $curve['series'][1]['values'],
            'with nothing left to differ on, the plan is the course',
        );
    }

    /**
     * A marker says "this plan intends a different payment". A plan following
     * the current course intends the same one, so its dashed line would land on
     * the course's own — and several such plans stacked N identical lines on one
     * x, each labeled with a different name.
     */
    public function test_only_a_plan_with_its_own_amount_earns_a_marker(): void
    {
        $this->debts();
        $debt = DebtAccount::query()->first();

        $inheriting = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Follows the course', 'monthly_pool' => null,
            'extra_payment' => 0, 'rollover' => true, 'min_cascade_apr' => 0,
        ]);
        DebtPlanAction::create([
            'plan_id' => $inheriting->id, 'type' => 'lump_sum', 'sort_order' => 1,
            'params' => ['debt_id' => $debt->id, 'amount' => 500],
        ]);

        $this->put('/settings/view-preference', ['key' => 'debt.axis_plans', 'value' => true])->assertOk();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        // The series is still drawn — only the marker is withheld.
        $this->assertCount(2, $curve['series']);
        $this->assertSame([], array_values(array_filter(
            $curve['markers'] ?? [],
            fn (array $m) => ($m['label'] ?? null) === 'Follows the course',
        )));

        $inheriting->update(['monthly_pool' => 900]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertNotEmpty(array_filter(
            $curve['markers'] ?? [],
            fn (array $m) => ($m['label'] ?? null) === 'Follows the course',
        ));
    }

    public function test_the_chosen_payment_can_be_committed_as_the_monthly_amount(): void
    {
        $this->debts();

        $this->put('/debt-advisor/settings', ['monthly_pool' => 600, 'rollover_to' => 'all'])
            ->assertRedirect('/debt-advisor');

        $this->assertDatabaseHas('debt_plan_settings', [
            'user_id' => $this->user->id, 'monthly_pool' => '600.00',
        ]);
    }

    /**
     * The axis stops where the reader does, not where the debts do.
     *
     * A mortgage in the portfolio caps the arithmetic at six figures a month,
     * and the top used to be pulled up by an anchor at "clear every balance
     * within a year". On real data that drew $3,145 to $29,500 against a funded
     * ceiling of $2,455, which spent nine tenths of the chart on payments
     * nobody could make.
     */
    public function test_the_axis_stops_near_what_could_actually_be_paid(): void
    {
        $this->debts();
        $this->budget();

        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Mortgage', 'balance' => 285000, 'apr_pct' => 4.25, 'minimum_payment' => 1850,
        ]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        // The old anchor: one twelfth of every balance.
        $this->assertLessThan(296000 / 12, $curve['top'], 'the axis still reaches for the balances');

        // A doubling of the entry payment is the floor on the reach, and with a
        // budget this thin it is also what sets it.
        $this->assertGreaterThan($curve['floor'], $curve['top']);
        $this->assertLessThanOrEqual($curve['floor'] * 2 + $curve['step'], $curve['top']);
    }

    /** A doubling is drawn even when the budget cannot fund a cent of it. */
    public function test_a_budget_with_no_headroom_still_gets_somewhere_to_go(): void
    {
        $this->debts();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertGreaterThanOrEqual($curve['floor'] * 2 - $curve['step'], $curve['top']);

        // And what it buys is worth drawing: the far end must beat the near one
        // by a wide margin, or the chart is a flat line.
        $values = $curve['series'][0]['values'];
        $near = $values[0]['months'];
        $far = $values[count($values) - 1]['months'];
        $this->assertLessThan($near * 0.75, $far);
    }

    /**
     * The card's whole job is the difference between two points, so both of
     * them have to be in the payload: interest per point, and where today's
     * payment lands on the grid.
     */
    public function test_every_point_carries_what_the_impact_row_prints(): void
    {
        $this->debts();

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertArrayHasKey('current_index', $curve);
        $this->assertNotNull($curve['series'][0]['values'][$curve['current_index']]);

        foreach ($curve['series'][0]['values'] as $value) {
            if ($value === null) {
                continue;
            }
            $this->assertArrayHasKey('total_interest', $value);
            $this->assertArrayHasKey('debt_free_date', $value);
            $this->assertLessThanOrEqual($value['total_cost'] + 0.01, $value['total_interest']);
        }
    }

    /**
     * Opening on the axis floor made the impact figures a difference from a
     * payment the reader is not making. The two coincide when the monthly
     * amount is only the minimums, which is why it went unnoticed.
     */
    public function test_the_slider_opens_on_what_is_paid_today(): void
    {
        $this->debts();
        $this->put('/debt-advisor/settings', ['monthly_pool' => 700, 'rollover_to' => 'all']);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $this->assertSame($curve['current_index'], $curve['selected']);
        $this->assertGreaterThan($curve['floor'], $curve['points'][$curve['selected']]);
        $this->assertEqualsWithDelta(700, $curve['points'][$curve['selected']], $curve['step']);
    }

    /** The impact row and the commit button are what the card is read for. */
    public function test_the_card_shows_the_impact_and_names_what_it_would_save(): void
    {
        $this->debts();

        $this->get('/debt-advisor')->assertOk()
            ->assertSee('data-curve-impact', false)
            ->assertSee('data-impact-delta="date"', false)
            ->assertSee('data-impact-delta="interest"', false)
            ->assertSee('data-curve-commit', false)
            ->assertSee('as my monthly amount')
            ->assertSee('Monthly amount for debt')
            ->assertSee('Your debts, plans and budget are not touched.');
    }

    /**
     * The reach must reliably clear the funded ceiling by more than a rounding
     * error. Multiplying the largest candidate by 1.15 alone can round away to
     * nothing once the grid quantizes — a chart with real headroom that never
     * shows a "can't cover" band reads as "there is no limit", which is a
     * confident wrong answer from the tool that draws the limit.
     */
    public function test_the_axis_dips_into_the_red_once_the_budget_can_speak_to_it(): void
    {
        $this->debts();

        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $expense->id, 'year' => now()->year, 'amount' => 7200,
        ]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 60000,
        ]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        $fundedCeiling = $curve['capacity']['funded_ceiling'];
        $this->assertGreaterThan($fundedCeiling, $curve['top']);

        $tiers = array_column($curve['zones'], 'tier');
        $this->assertContains('unfunded', $tiers);
    }

    /**
     * The mirror image: a portfolio small enough to clear well inside the
     * funded ceiling must never be dragged out past its own payoff just to
     * manufacture a red band — paying more than the balance in one month buys
     * nothing, and stretching the axis past that draws a curve that is flat at
     * its far end for no reason a reader could act on.
     */
    public function test_the_axis_never_reaches_past_where_the_debt_already_clears(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Small card', 'balance' => 1500, 'apr_pct' => 20, 'minimum_payment' => 50,
        ]);

        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $expense->id, 'year' => now()->year, 'amount' => 7200,
        ]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 120000,
        ]);

        $curve = $this->get('/debt-advisor')->assertOk()->viewData('curve');

        // Plenty of headroom in the budget, none of it worth drawing past the
        // debt's own balance.
        $this->assertGreaterThan(9000, $curve['capacity']['funded_ceiling']);
        $this->assertLessThanOrEqual(1500, $curve['top']);

        $tiers = array_column($curve['zones'], 'tier');
        $this->assertNotContains('unfunded', $tiers);
    }

    public function test_the_axis_is_absent_without_debts(): void
    {
        $this->assertNull($this->get('/debt-advisor')->assertOk()->viewData('curve'));
    }

    /** One line in the registry, so it validates like every other toggle. */
    public function test_the_plan_series_preference_is_a_registry_key(): void
    {
        $this->assertTrue(ViewPreference::has('debt.axis_plans'));
        $this->assertFalse(ViewPreference::default('debt.axis_plans'));
    }

    /** After "Raise it to your budget" the button offered to set the figure just set. */
    public function test_the_button_offers_nothing_on_the_amount_already_stored(): void
    {
        $this->debts();
        $this->put('/debt-advisor/settings', ['monthly_pool' => 700, 'rollover_to' => 'all']);

        $html = $this->get('/debt-advisor')->assertOk()
            ->assertSee('data-curve-committed="700.00" disabled', false)
            ->assertDontSee('as my monthly amount')
            ->getContent();

        $this->assertMatchesRegularExpression('/\$700\.00\s+is your monthly amount/', strip_tags($html));
    }
}
