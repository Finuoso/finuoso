<?php

namespace Tests\Feature;

use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DebtPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);
    }

    private function plan(array $attributes = []): DebtPlan
    {
        return DebtPlan::create($attributes + [
            'user_id' => $this->user->id,
            'name' => 'Pay more',
            'strategy' => 'avalanche',
            'monthly_pool' => 400,
            'rollover' => true,
        ]);
    }

    public function test_the_plans_tab_lists_the_baseline_first(): void
    {
        $this->plan();

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('Current course')
            ->assertSee('Pay more')
            ->assertSeeInOrder(['Current course', 'Pay more']);
    }

    public function test_the_tab_strip_renders_on_every_tab(): void
    {
        foreach (['/debt-advisor', '/debt-advisor/debts', '/debt-advisor/plans'] as $uri) {
            $this->get($uri)->assertOk()->assertSee('nav nav-tabs tab-strip', false);
        }
    }

    public function test_the_plans_tab_is_disabled_without_debts(): void
    {
        DebtAccount::query()->delete();

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('nav-link disabled', false);
    }

    public function test_plan_crud(): void
    {
        $this->post('/debt-plans', [
            'name' => 'Transfer idea', 'strategy' => 'snowball',
            'monthly_pool' => '$500.00', 'rollover_to' => 'high',
        ])->assertRedirect('/debt-advisor/plans');

        $plan = DebtPlan::firstOrFail();
        $this->assertSame($this->user->id, $plan->user_id);
        $this->assertSame('500.00', $plan->monthly_pool);
        $this->assertSame('8.0000', $plan->min_cascade_apr);

        $this->put("/debt-plans/{$plan->id}", [
            'name' => 'Transfer idea', 'strategy' => 'avalanche',
            'monthly_pool' => 600, 'rollover_to' => 'none',
        ])->assertRedirect('/debt-advisor/plans');
        $this->assertSame('600.00', $plan->refresh()->monthly_pool);
        $this->assertFalse($plan->rollover);

        $this->delete("/debt-plans/{$plan->id}")->assertRedirect('/debt-advisor/plans');
        $this->assertSame(0, DebtPlan::count());
    }

    public function test_a_plan_name_must_be_unique_per_user(): void
    {
        $this->plan(['name' => 'Taken']);

        $this->post('/debt-plans', [
            'name' => 'Taken', 'strategy' => 'avalanche', 'rollover_to' => 'all',
        ])->assertSessionHasErrors('name');
    }

    public function test_applying_a_plan_rewrites_the_debts_and_adopts_its_settings(): void
    {
        $visa = DebtAccount::whereName('Visa')->firstOrFail();
        $plan = $this->plan(['name' => 'Move it', 'strategy' => 'snowball', 'monthly_pool' => 500]);
        DebtPlanAction::forceCreate([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'type' => 'balance_transfer',
            'params' => [
                'from_debt_id' => $visa->id,
                'name' => 'Zero card',
                'fee_pct' => 3,
                'promo_months' => 12,
                'promo_apr_pct' => 0,
                'goto_apr_pct' => 19.99,
                'minimum_payment' => 150,
            ],
        ]);

        $this->post("/debt-plans/{$plan->id}/apply")->assertRedirect('/debt-advisor/plans');

        // The source is cleared but kept, and the new card is a real debt now.
        $this->assertSame('0.00', $visa->fresh()->balance);
        // Moved by the plan rather than paid down, so progress restarts here.
        $this->assertDatabaseHas('debt_balance_readings', [
            'debt_account_id' => $visa->id, 'balance' => 0, 'kind' => 'baseline',
        ]);
        $this->assertDatabaseHas('debt_accounts', [
            'user_id' => $this->user->id, 'name' => 'Zero card', 'balance' => 6180,
        ]);

        $settings = DebtPlanSetting::firstOrFail();
        $this->assertSame('snowball', $settings->strategy->value);
        $this->assertSame('500.00', $settings->monthly_pool);
        $this->assertNotNull($plan->fresh()->applied_at);
    }

    public function test_the_confirm_modal_names_every_change_before_anything_is_written(): void
    {
        $visa = DebtAccount::whereName('Visa')->firstOrFail();
        $plan = $this->plan(['name' => 'Windfall']);
        DebtPlanAction::forceCreate([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'type' => 'lump_sum',
            'params' => ['debt_id' => $visa->id, 'amount' => 1000],
        ]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('Apply to my debts')
            ->assertSee('cannot be undone')
            // The before and after of the one debt it touches.
            ->assertSeeInOrder(['Visa', '$6,000.00', '$5,000.00']);

        $this->assertSame('6000.00', $visa->fresh()->balance);
    }

    public function test_an_applied_plan_stays_live_and_says_so(): void
    {
        $this->plan(['name' => 'Done deal', 'applied_at' => now()]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('Done deal')
            ->assertSee('Applied')
            ->assertSee('already part of your debts');
    }

    public function test_the_removed_make_active_endpoint_is_gone(): void
    {
        // The pointer it wrote is gone with it; applying is the verb now.
        $this->put('/debt-advisor/active-plan', ['plan_id' => $this->plan()->id])->assertNotFound();
    }

    public function test_removing_a_plan_leaves_the_current_course_alone(): void
    {
        $plan = $this->plan();

        $this->delete("/debt-plans/{$plan->id}")->assertRedirect('/debt-advisor/plans');

        $this->assertDatabaseMissing('debt_plans', ['id' => $plan->id]);
        $this->get('/debt-advisor')->assertOk();
    }

    public function test_a_foreign_plan_is_not_reachable(): void
    {
        $foreign = DebtPlan::forceCreate([
            'user_id' => User::factory()->create()->id,
            'name' => 'Theirs', 'strategy' => 'avalanche', 'rollover' => true,
        ]);

        $this->delete("/debt-plans/{$foreign->id}")->assertNotFound();
        $this->post("/debt-plans/{$foreign->id}/apply")->assertNotFound();
    }

    public function test_a_balance_transfer_action_is_validated_by_its_own_handler(): void
    {
        $plan = $this->plan();
        $debt = DebtAccount::firstOrFail();

        // goto_apr_pct is required by BalanceTransfer::rules(), and the
        // controller never names it — the registry supplies the rules.
        $this->post("/debt-plans/{$plan->id}/actions", [
            'type' => 'balance_transfer',
            'params' => [
                'from_debt_id' => $debt->id, 'fee_pct' => 5,
                'promo_months' => 12, 'promo_apr_pct' => 0, 'minimum_payment' => 150,
            ],
        ])->assertSessionHasErrors('params.goto_apr_pct');

        $valid = [
            'type' => 'balance_transfer',
            'params' => [
                'from_debt_id' => $debt->id, 'name' => 'New card', 'fee_pct' => 5,
                'promo_months' => 12, 'promo_apr_pct' => 0, 'goto_apr_pct' => 24.99,
                'minimum_payment' => 150,
            ],
        ];

        // The note is held to the modal's own maxlength, and must be text.
        $this->post("/debt-plans/{$plan->id}/actions", $valid + ['note' => str_repeat('x', 256)])
            ->assertSessionHasErrors('note');
        $this->post("/debt-plans/{$plan->id}/actions", $valid + ['note' => ['x']])
            ->assertSessionHasErrors('note');

        $this->post("/debt-plans/{$plan->id}/actions", $valid)->assertRedirect();

        $action = DebtPlanAction::firstOrFail();
        $this->assertSame('balance_transfer', $action->type);
        $this->assertSame(24.99, (float) $action->params['goto_apr_pct']);
    }

    public function test_a_partial_transfer_shows_who_is_paid_what_on_the_card_and_before_applying(): void
    {
        $plan = $this->plan();
        $debt = DebtAccount::firstOrFail();
        $post = fn (mixed $stay) => $this->post("/debt-plans/{$plan->id}/actions", [
            'type' => 'balance_transfer',
            'params' => [
                'sources' => [3 => ['debt_id' => $debt->id, 'amount' => '3,000', 'stay_payment' => $stay]],
                'name' => 'New card', 'fee_pct' => 3, 'goto_apr_pct' => 9.99,
            ],
        ]);

        $post('0')->assertSessionHasErrors('params.sources.3.stay_payment');
        $post('$1,50.00')->assertSessionHasNoErrors();
        $this->assertSame(150.0, (float) DebtPlanAction::firstOrFail()->params['sources'][3]['stay_payment']);

        $sentence = 'At least $150.00 a month stays on Visa and $75.00 goes to New card. Together $225.00 a month, $75.00 more than today.';
        $page = $this->get('/debt-advisor/plans')->assertOk()
            ->assertSee('Still pay on Visa')
            ->assertSee('Anything above the minimums in the plan&rsquo;s $400.00 a month follows its payoff order.', false)
            ->assertSee('Edit this move');
        $this->assertSame(2, substr_count($page->getContent(), $sentence), 'the plan card and the Apply step');
    }

    public function test_a_balance_transfer_needs_no_promo_but_refuses_half_of_one(): void
    {
        $plan = $this->plan();
        $debt = DebtAccount::firstOrFail();
        $base = ['from_debt_id' => $debt->id, 'fee_pct' => 3, 'goto_apr_pct' => 9.99];

        // Half a promo is a mistake, not a choice: each half names the other.
        $this->post("/debt-plans/{$plan->id}/actions", [
            'type' => 'balance_transfer', 'params' => $base + ['promo_apr_pct' => 0],
        ])->assertSessionHasErrors('params.promo_months');

        $this->post("/debt-plans/{$plan->id}/actions", [
            'type' => 'balance_transfer', 'params' => $base + ['promo_months' => 12],
        ])->assertSessionHasErrors('params.promo_apr_pct');

        $this->post("/debt-plans/{$plan->id}/actions", [
            'type' => 'balance_transfer', 'params' => $base,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $params = DebtPlanAction::firstOrFail()->params;
        $this->assertArrayNotHasKey('promo_months', $params);
        $this->assertArrayNotHasKey('promo_apr_pct', $params);
    }

    public function test_an_unknown_action_type_is_rejected(): void
    {
        $plan = $this->plan();

        $this->post("/debt-plans/{$plan->id}/actions", ['type' => 'not_a_real_action'])
            ->assertSessionHasErrors('type');
    }

    public function test_the_overview_compares_a_plan_against_the_baseline(): void
    {
        $this->plan(['name' => 'Pay more', 'monthly_pool' => 400]);

        $response = $this->get('/debt-advisor')->assertOk()->assertSee('How your plans compare');

        $comparison = $response->viewData('comparison');
        $this->assertSame('Current course', $comparison['baseline']['name']);
        $this->assertCount(1, $comparison['plans']);
        // $400/mo against a $150 minimum clears the card sooner and cheaper
        $this->assertGreaterThan(0, $comparison['plans'][0]['saved']);
        $this->assertGreaterThan(0, $comparison['plans'][0]['months_saved']);
    }

    public function test_a_transfer_plan_reports_its_fee_separately_from_interest(): void
    {
        $plan = $this->plan(['name' => 'Transfer', 'monthly_pool' => null]);
        $debt = DebtAccount::firstOrFail();

        DebtPlanAction::forceCreate([
            'user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'balance_transfer', 'sort_order' => 1,
            'params' => [
                'from_debt_id' => $debt->id, 'name' => 'Promo card', 'amount' => null,
                'fee_pct' => 5, 'fee_min' => null, 'fee_max' => null,
                'promo_months' => 12, 'promo_apr_pct' => 0, 'goto_apr_pct' => 22,
                'deferred_interest' => false, 'minimum_payment' => 150,
            ],
        ]);

        $comparison = $this->get('/debt-advisor')->assertOk()->viewData('comparison');
        $row = $comparison['plans'][0];

        // 5% of $6,000, kept out of the interest figure and added to the total
        $this->assertSame(300.0, $row['fees']);
        $this->assertSame(round($row['total_interest'] + 300, 2), $row['total_cost']);
    }

    /**
     * The course's amount is offered as a *placeholder* and never as a value.
     * A value would post back and freeze the default into a stored choice,
     * which is the whole defect this inheritance closes — and it would do it
     * on every plan anyone ever created.
     */
    public function test_the_monthly_amount_offers_the_course_as_a_placeholder_not_a_value(): void
    {
        DebtPlanSetting::forceCreate([
            'user_id' => $this->user->id, 'strategy' => 'avalanche', 'monthly_pool' => 650,
            'extra_payment' => 0, 'rollover' => true, 'min_cascade_apr' => 0,
        ]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('id="debtPlanPool"', false)
            ->assertSee('placeholder="650"', false)
            ->assertDontSee('name="monthly_pool" value=', false)
            // A fragment, not the whole sentence: the help text wraps across
            // source lines, so the rendered HTML carries a newline inside it.
            ->assertSee('blank to follow your current course');
    }

    /**
     * A plan following the course and a plan that happens to name the same
     * amount read identically from the figure alone, and the blank field's
     * whole meaning is invisible without the line saying which this is.
     */
    public function test_a_plan_card_says_where_its_monthly_figure_came_from(): void
    {
        DebtPlanSetting::forceCreate([
            'user_id' => $this->user->id, 'strategy' => 'avalanche', 'monthly_pool' => 650,
            'extra_payment' => 0, 'rollover' => true, 'min_cascade_apr' => 0,
        ]);
        $this->plan(['name' => 'Follows', 'monthly_pool' => null]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('from your current course');

        DebtPlan::query()->update(['monthly_pool' => 900]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee("this plan's own amount")
            ->assertDontSee('from your current course');
    }

    public function test_no_screen_asks_the_user_to_pick_a_strategy(): void
    {
        // Both pickers went when every projection became avalanche: the choice
        // put an optimization question in front of the reader before they had
        // seen a number. The two orders survive as advice at the foot of the
        // Overview, which DebtAdvisorTest pins.
        $this->plan();

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertDontSee('name="strategy"', false)
            ->assertDontSee('id="courseStrategy"', false)
            ->assertDontSee('id="debtPlanStrategy"', false);
    }

    public function test_a_plan_saves_without_a_posted_strategy(): void
    {
        $this->post('/debt-plans', [
            'name' => 'No strategy', 'monthly_pool' => 500, 'rollover_to' => 'all',
        ])->assertRedirect();

        // The column keeps its default rather than becoming a required field
        // with no control anywhere that sets it.
        $this->assertSame('avalanche', DebtPlan::whereName('No strategy')->firstOrFail()->strategy->value);
    }

    public function test_no_screen_offers_an_extra_payment_field(): void
    {
        // Retired 2026-08-20: monthly_pool always overrode it, so it was a
        // second way to say the same thing. The column stays on debt_plans
        // (DebtPlanApplier still transplants whatever it holds), but nothing
        // sets it above its default any more.
        $this->plan();

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertDontSee('Extra monthly payment')
            ->assertDontSee('name="extra_payment"', false)
            ->assertDontSee('id="debtPlanExtra"', false);
    }

    public function test_a_plan_saves_without_a_posted_extra_payment(): void
    {
        $this->post('/debt-plans', [
            'name' => 'No extra field', 'monthly_pool' => 500, 'rollover_to' => 'all',
        ])->assertRedirect();

        $this->assertSame('0.00', DebtPlan::whereName('No extra field')->firstOrFail()->extra_payment);
    }
}
