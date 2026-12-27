<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\RetirementTaxTreatment;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\RetirementProjector;
use App\Situation\SituationFact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetirementPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    /**
     * What the planner's situation modal posts: the values, and the names of the
     * facts they answer (SituationController).
     *
     * @return array<string, mixed>
     */
    private function situation(array $overrides = []): array
    {
        $values = $overrides + [
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            // Blank: the ordinary post. The target is derived unless the user
            // typed one, and an empty field is how they say so — which
            // ConvertEmptyStringsToNull turns into the null the column stores.
            'target_amount' => '',
            'spend_growth_pct' => 2.5,
        ];

        return $values + ['facts' => array_values(array_filter(
            array_keys($values),
            fn (string $name) => SituationFact::tryFrom($name) !== null,
        ))];
    }

    // ---- An empty plan -----------------------------------------------------

    public function test_a_plan_with_nothing_saved_says_so_on_every_surface(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => now()->subYears(24), 'target_retirement_age' => 67,
            'life_expectancy' => 90, 'retirement_spend_monthly' => 3000,
        ]);

        $this->get('/retirement')->assertOk()
            ->assertSee('Nothing saved yet.')
            ->assertSee(route('retirement.accounts'), false)
            ->assertDontSee('This runs out before')
            ->assertDontSee('a month less');
        $this->get('/retirement/strategies')->assertOk()
            ->assertSee('Nothing saved yet')
            ->assertDontSee('and runs out in');
        $this->get('/dashboard')->assertOk()->assertDontSee('Money runs out in');
    }

    /** 0% and "off track" above "Nothing saved yet" graded a plan that had not started. */
    public function test_a_plan_with_nothing_saved_is_not_scored(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => now()->subYears(24), 'target_retirement_age' => 67,
            'life_expectancy' => 90, 'retirement_spend_monthly' => 3000, 'target_amount' => 1000,
        ]);

        $this->get('/retirement')->assertOk()
            ->assertSee('(not scored yet)')
            ->assertDontSee('(off track)')
            ->assertDontSee('data-explain="retirement.health"', false)
            ->assertDontSee('The score above is measured');

        RetirementAccount::factory()->for($this->user)->create(['balance' => 1000, 'monthly_contribution' => 0]);

        $this->get('/retirement')->assertOk()
            ->assertDontSee('(not scored yet)')
            ->assertSee('data-explain="retirement.health"', false)
            ->assertSee('The score above is measured');
    }

    // ---- The derived target ------------------------------------------------

    /**
     * Blank means *work it out for me*, and it is the state an ordinary save
     * leaves the plan in.
     *
     * The trap this guards is the reason the field renders empty rather than
     * pre-filled with the recommendation: someone opening this form to change
     * their birth date would otherwise post the derived figure back and
     * silently freeze it into an override that no longer tracks their spending.
     */
    public function test_a_blank_target_stores_null(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation())->assertRedirect('/retirement');

        $plan = RetirementPlan::first();

        $this->assertNull($plan->target_amount);
        $this->assertFalse($plan->hasTargetOverride());
    }

    public function test_a_typed_target_is_kept_as_an_override(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation(['target_amount' => '$2,400,000']))
            ->assertRedirect('/retirement');

        $plan = RetirementPlan::first();

        $this->assertSame('2400000.00', $plan->target_amount);
        $this->assertTrue($plan->hasTargetOverride());
    }

    /** The second submit on the same form hands the figure back to the app. */
    public function test_use_recommended_clears_an_override(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation(['target_amount' => 2400000]));
        $this->assertTrue(RetirementPlan::first()->hasTargetOverride());

        $this->from('/retirement')->put('/situation', $this->situation([
            'target_amount' => 2400000,
            'target_source' => 'derived',
        ]))->assertRedirect('/retirement');

        $this->assertNull(RetirementPlan::first()->target_amount);
    }

    public function test_a_zero_target_is_still_refused(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation(['target_amount' => 0]))
            ->assertSessionHasErrors('target_amount');
    }

    /**
     * The defect this whole shape closed, asserted where a reader would meet
     * it: the badge and the comparison table on one screen, agreeing.
     */
    public function test_a_plan_that_runs_dry_says_so_rather_than_scoring_well(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            // A target small enough to clear many times over, and a spend the
            // pot cannot carry. Before the rebasing this page read 200% and
            // "on track" directly above a table saying the money ran out.
            'target_amount' => 1000,
            'retirement_spend_monthly' => 9000,
            'spend_growth_pct' => 2.5,
        ]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 40000, 'monthly_contribution' => 200, 'expected_return_pct' => 6,
        ]);

        $this->get('/retirement')
            ->assertOk()
            ->assertDontSee('(on track)')
            ->assertSee('This runs out before your plan until age.')
            ->assertSee('To make it last:');
    }

    /**
     * With nothing said about what retirement costs there is no question to
     * answer, and the page says that instead of inventing a score.
     */
    public function test_the_outlook_waits_for_a_spend_figure(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'retirement_spend_monthly' => null,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 40000]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('(unknown)')
            ->assertSee('Retirement health waits on one figure');
    }

    public function test_page_prompts_for_plan_when_none_exists(): void
    {
        $this->get('/retirement')
            ->assertOk()
            ->assertSee('Retirement Planner')
            ->assertSee('the age you mean to stop at and how long the money has to last');
    }

    public function test_plan_upserts_and_projection_renders(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation())->assertRedirect('/retirement');

        $this->assertSame(1, RetirementPlan::count());

        // Updating replaces, not duplicates
        $this->from('/retirement')->put('/situation', $this->situation([
            'target_retirement_age' => 62,
        ]))->assertRedirect('/retirement');
        $this->assertSame(1, RetirementPlan::count());
        $this->assertSame(62, RetirementPlan::first()->target_retirement_age);

        RetirementAccount::factory()->for($this->user)->create(['name' => 'My 401k']);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('Retirement health')
            ->assertSee('How each course compares')
            ->assertSee('Current course')
            ->assertSee('id="retirementChart"', false);
    }

    /**
     * The two sliders are server-rendered at their opening positions and the
     * comparison table is rendered from the same figures, so the page is right
     * before any script runs. Pinning the hidden fields as well because they
     * are what each commit button actually posts — a slider whose handle moved
     * but whose field did not would save the figure the page opened on.
     */
    public function test_the_overview_renders_both_sliders_and_their_commit_fields(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="contributionSlider"', false)
            ->assertSee('id="spendSlider"', false)
            ->assertSee('data-curve-contribution', false)
            ->assertSee('data-curve-spend', false)
            // One button for the pair. Two stood here, and each wrote half the
            // curve the other one had just helped draw.
            ->assertSee('Save these settings')
            ->assertDontSee('Set as my contribution')
            ->assertDontSee('Set as my retirement spending');
    }

    /**
     * Committing the contribution slider splits it across the accounts the same
     * way an applied strategy does — one writer for the figure, so the number
     * the chart drew is the number the accounts hold.
     */
    public function test_setting_the_contribution_splits_it_across_the_accounts(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => 4200]);
        $a = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'A', 'monthly_contribution' => 300,
        ]);
        $b = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'B', 'monthly_contribution' => 100,
        ]);

        $this->put('/retirement/model', [
            'monthly_contribution' => 800,
            'retirement_spend_monthly' => 4200,
        ])->assertRedirect('/retirement');

        $this->assertSame('600.00', $a->refresh()->monthly_contribution);
        $this->assertSame('200.00', $b->refresh()->monthly_contribution);
    }

    /**
     * The point of the unified commit: one press writes whatever the reader
     * moved, so an exploration across both handles is not half-committed.
     */
    public function test_one_commit_writes_both_halves(): void
    {
        $plan = RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => 4200]);
        $account = RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 300]);

        $this->put('/retirement/model', [
            'monthly_contribution' => 900,
            'retirement_spend_monthly' => 5100,
        ])->assertRedirect('/retirement');

        $this->assertSame('900.00', $account->refresh()->monthly_contribution);
        $this->assertSame('5100.00', $plan->refresh()->retirement_spend_monthly);
    }

    /**
     * Re-splitting an unchanged total would hand the rounding remainder to the
     * last account again, so a save that moved only the spend handle must not
     * touch the accounts at all.
     */
    public function test_an_unchanged_contribution_leaves_every_account_alone(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => 4200]);
        $a = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'A', 'monthly_contribution' => 333.33,
        ]);
        $b = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'B', 'monthly_contribution' => 333.34,
        ]);

        $this->put('/retirement/model', [
            'monthly_contribution' => 666.67,
            'retirement_spend_monthly' => 5000,
        ])->assertRedirect('/retirement');

        $this->assertSame('333.33', $a->refresh()->monthly_contribution);
        $this->assertSame('333.34', $b->refresh()->monthly_contribution);
    }

    /**
     * Nothing moved, nothing written — and the flash says so rather than
     * claiming a save.
     */
    public function test_saving_an_unmoved_model_changes_nothing(): void
    {
        $plan = RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => 4200]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);
        $before = $plan->updated_at;

        $this->put('/retirement/model', [
            'monthly_contribution' => 500,
            'retirement_spend_monthly' => 4200,
        ])->assertRedirect('/retirement')->assertSessionHas('status', 'Nothing to change.');

        $this->assertEquals($before, $plan->refresh()->updated_at);
    }

    /**
     * Both buttons open disabled and the committed figures are on the form, so
     * the browser can tell whether anything is actually pending. With
     * JavaScript dead the sliders do not move either, which is why disabled is
     * the honest markup default rather than a flash to be undone.
     */
    public function test_the_commit_buttons_open_disabled_against_the_committed_figures(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'retirement_spend_monthly' => 4200,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('data-model-save disabled', false)
            ->assertSee('data-model-reset disabled', false)
            ->assertSee('data-model-committed-contribution="500.00"', false)
            ->assertSee('data-model-committed-spend="4200.00"', false)
            ->assertSee('data-model-estimate hidden', false);
    }

    /**
     * A spend nobody has saved is not a spend of zero: the attribute is empty,
     * which is what tells the browser that saving would write something and the
     * page therefore opens pending.
     */
    public function test_a_never_saved_spend_renders_as_an_empty_baseline(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'retirement_spend_monthly' => null,
        ]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('data-model-committed-spend=""', false);
    }

    /**
     * The worksheet link sits with the handle it fills rather than up in the
     * form's button row, and the unsaved tag sits with the link. Reset took the
     * place the link vacated.
     */
    public function test_the_worksheet_link_and_its_tag_sit_under_the_spend_slider(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);

        $html = $this->get('/retirement')->assertOk()->getContent();

        $this->assertStringContainsString('retirement-spend-actions', $html);
        $this->assertStringContainsString('data-model-estimate-tag', $html);
        $this->assertStringContainsString('Not saved yet', $html);

        // Inside the axis partial's spend column, which closes well before the
        // model form opens — the assertion that actually pins the placement.
        $this->assertLessThan(
            strpos($html, 'id="modelForm"'),
            strpos($html, 'retirement-spend-actions'),
        );
    }

    /**
     * The end-to-end form of the double-inflation bug.
     *
     * The spend handle used to open on today's budget *grown to the retirement
     * year* — a figure in retirement-year dollars sitting on an axis, and in a
     * column, that are both in today's. Pressing Save on an untouched page then
     * stored it, and RetirementProjector inflated it a second time. Here that
     * is a $4,000 budget being saved as $4,000 rather than as $7,412.
     */
    public function test_saving_an_untouched_page_stores_todays_budget_not_the_inflated_one(): void
    {
        $plan = RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'spend_growth_pct' => 2.5,
            'retirement_spend_monthly' => null,
        ]);

        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 48000,
        ]);

        // Whatever the page rendered onto the handle is what a Save would post.
        $curve = $this->get('/retirement')->assertOk()->viewData('curve');

        $this->assertSame(4000.0, $curve['spend']['current']);
        $this->assertGreaterThan(1.0, $curve['spend']['inflation_factor']);

        $this->put('/retirement/model', ['retirement_spend_monthly' => $curve['spend']['current']])
            ->assertRedirect('/retirement');

        $this->assertSame('4000.00', $plan->refresh()->retirement_spend_monthly);
    }

    /**
     * The unit, on the control. Its absence is what let a retirement-year
     * marker sit on a today's-dollars axis without anyone noticing.
     */
    public function test_the_spend_slider_names_its_unit_and_its_value_at_retirement(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);

        $this->get('/retirement')
            ->assertOk()
            // false: the apostrophe is literal in the markup, and assertSee
            // would otherwise escape the needle to today&#039;s.
            ->assertSee("in today's money", false)
            ->assertSee('id="spendFutureValue"', false)
            ->assertDontSee('That budget at retirement');
    }

    /**
     * The span picker is offered while there are saving years to zoom to, opens
     * on the stored choice, and is gone once retired — there is nothing to zoom
     * to, and a control that changes nothing is worse than none.
     */
    public function test_the_chart_span_is_offered_only_before_retirement(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => now()->subYears(30)->toDateString(),
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['retirement.chart_span' => 'whole_plan'],
        ]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('data-view-pref="retirement.chart_span"', false)
            ->assertSee('<option value="whole_plan" selected>', false);

        RetirementPlan::first()->update(['birth_date' => now()->subYears(70)->toDateString()]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="retirementChart"', false)
            ->assertDontSee('data-view-pref="retirement.chart_span"', false);
    }

    /**
     * "Save these settings" opens a confirm modal instead of posting straight
     * away; the button is not a submit.
     */
    public function test_the_save_button_opens_a_confirm_modal_rather_than_posting(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="modelForm"', false)
            ->assertSee('data-bs-target="#modelConfirmModal"', false)
            ->assertSee('id="modelConfirmModal"', false)
            ->assertSee('form="modelForm"', false)
            ->assertDontSee('<button type="submit" class="btn btn-sm btn-primary">Save these settings', false);
    }

    /**
     * A user with no accounts still has a spend to commit, so the modal and its
     * form must both be there — and the contribution field must not, since
     * there is nothing to split it across.
     */
    public function test_the_commit_survives_having_no_accounts(): void
    {
        RetirementPlan::factory()->for($this->user)->create();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="modelForm"', false)
            ->assertSee('id="modelConfirmModal"', false)
            ->assertSee('data-curve-spend', false)
            ->assertDontSee('data-curve-contribution', false);

        $this->put('/retirement/model', ['retirement_spend_monthly' => 3300])
            ->assertRedirect('/retirement');

        $this->assertSame('3300.00', RetirementPlan::first()->retirement_spend_monthly);
    }

    /**
     * The confirm modal's preview runs the exact same split the real write
     * uses, so what it shows is what committing would actually do.
     */
    public function test_the_contribution_preview_shows_the_same_split_the_write_would_make(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'A', 'monthly_contribution' => 300,
        ]);
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'B', 'monthly_contribution' => 100,
        ]);

        $response = $this
            ->getJson('/retirement/model/preview?monthly_contribution=800&retirement_spend_monthly=4200')
            ->assertOk()
            ->json();

        $this->assertTrue($response['contribution']['changed']);
        $this->assertSame([
            ['name' => 'A', 'current' => 300, 'target' => 600],
            ['name' => 'B', 'current' => 100, 'target' => 200],
        ], $response['contribution']['rows']);
    }

    /**
     * The modal shows an unchanged half rather than hiding it: the reader is
     * confirming a pair, and being told the handle they did not move is not
     * moving is what makes one button safe to press.
     */
    public function test_the_preview_reports_a_half_that_is_not_moving(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => 4200]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $response = $this
            ->getJson('/retirement/model/preview?monthly_contribution=500&retirement_spend_monthly=5000')
            ->assertOk()
            ->json();

        $this->assertFalse($response['contribution']['changed']);
        $this->assertSame(500, $response['contribution']['from']);
        $this->assertTrue($response['spend']['changed']);
        $this->assertSame(4200, $response['spend']['from']);
        $this->assertSame(5000, $response['spend']['to']);
    }

    /**
     * The spend figure is a fact about the person, so it lands on the situation
     * rather than on any strategy.
     */
    public function test_setting_the_spend_stores_it_on_the_situation(): void
    {
        $plan = RetirementPlan::factory()->for($this->user)->create();

        $this->put('/retirement/model', ['retirement_spend_monthly' => 4200])
            ->assertRedirect('/retirement');

        $this->assertSame('4200.00', $plan->refresh()->retirement_spend_monthly);
    }

    /**
     * The horizon has to reach past the retirement date, or the drawdown half
     * has nothing to draw and the curve stops at the kink.
     */
    public function test_life_expectancy_must_exceed_the_retirement_age(): void
    {
        $this->from('/retirement')
            ->put('/situation', $this->situation([
                'target_retirement_age' => 70, 'life_expectancy' => 65,
            ]))
            ->assertRedirect('/retirement')
            ->assertSessionHasErrors('life_expectancy');

        $this->assertSame(0, RetirementPlan::count());
    }

    /**
     * A rejected save with no referer to go back to. Worth its own test because
     * the redirect-back lands on the landing page rather than on this one, and
     * that path renders a different view than the form was submitted from.
     */
    public function test_a_rejected_save_with_no_referer_does_not_error(): void
    {
        $response = $this->put('/situation', [
            'birth_date' => '1986-01-15',
            'facts' => ['birth_date', 'target_retirement_age', 'life_expectancy'],
        ]);

        $this->assertTrue($response->isRedirect(), 'expected a redirect, got '.$response->status());
        $response->assertSessionHasErrors(['target_retirement_age', 'life_expectancy']);
        $this->assertSame(0, RetirementPlan::count());
    }

    public function test_accounts_live_on_their_own_tab(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create(['name' => 'My 401k']);

        // The Overview is about the answer, not the inputs.
        $this->get('/retirement')->assertOk()->assertDontSee('Add Account');

        $this->get('/retirement/accounts')
            ->assertOk()
            ->assertSee('My 401k')
            ->assertSee('Add Account');
    }

    public function test_the_account_list_headings_sort_on_click(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create(['name' => 'My 401k', 'balance' => 12345.5]);

        $this->get('/retirement/accounts')
            ->assertOk()
            ->assertSee('data-sortable', false)
            ->assertSee('data-sort-type="number"', false)
            ->assertSee('data-sort-value="12345.50"', false);
    }

    public function test_account_crud_returns_to_the_accounts_tab(): void
    {
        $this->post('/retirement-accounts', [
            'name' => 'Roth IRA', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
        ])->assertRedirect('/retirement/accounts');

        $account = RetirementAccount::firstOrFail();
        $this->assertSame($this->user->id, $account->user_id);

        $this->put("/retirement-accounts/{$account->id}", [
            'name' => 'Roth IRA', 'balance' => 25000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
        ])->assertRedirect('/retirement/accounts');
        $this->assertSame('25000.00', $account->refresh()->balance);

        $this->delete("/retirement-accounts/{$account->id}")->assertRedirect('/retirement/accounts');
        $this->assertSame(0, RetirementAccount::count());
    }

    // ---- The retirement tax ---------------------------------------------------

    /**
     * 15% and pre-tax until said otherwise, so an older form posting neither
     * field still saves; each is stored once it is sent.
     */
    public function test_the_retirement_tax_rate_and_an_accounts_treatment_are_stored(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation())->assertRedirect('/retirement');
        $this->assertSame('15.00', RetirementPlan::firstOrFail()->retirement_tax_rate_pct);

        $this->from('/retirement')->put('/situation', $this->situation(['retirement_tax_rate_pct' => 22]))->assertRedirect('/retirement');
        $this->assertSame('22.00', RetirementPlan::firstOrFail()->retirement_tax_rate_pct);

        $this->from('/retirement')->put('/situation', $this->situation(['retirement_tax_rate_pct' => 75]))
            ->assertSessionHasErrors('retirement_tax_rate_pct');

        $row = [
            'name' => '401(k)', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
        ];
        $this->post('/retirement-accounts', $row)->assertRedirect('/retirement/accounts');
        $account = RetirementAccount::firstOrFail();
        $this->assertSame(RetirementTaxTreatment::PreTax, $account->tax_treatment);

        $this->put("/retirement-accounts/{$account->id}", $row + ['tax_treatment' => 'roth'])
            ->assertRedirect('/retirement/accounts');
        $this->assertSame(RetirementTaxTreatment::Roth, $account->refresh()->tax_treatment);

        $this->put("/retirement-accounts/{$account->id}", $row + ['tax_treatment' => 'hsa'])
            ->assertSessionHasErrors('tax_treatment');
    }

    /** The pot is quoted after tax, and the Overview says so only when a tax applies. */
    public function test_the_overview_says_the_pot_is_after_tax(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation())->assertRedirect('/retirement');
        $account = RetirementAccount::factory()->for($this->user)->create(['name' => 'My 401k']);

        $this->get('/retirement')->assertOk()
            ->assertSee('data-retirement-tax', false)
            ->assertSee('After 15% tax on pre-tax accounts');

        $account->update(['tax_treatment' => RetirementTaxTreatment::Roth]);

        $this->get('/retirement')->assertOk()->assertDontSee('data-retirement-tax', false);
    }

    // ---- The employer match ---------------------------------------------------

    /** A rate up to a limit; 100% when a caller posts only the limit. */
    public function test_the_match_rate_is_stored_beside_its_limit(): void
    {
        $row = [
            'name' => '401(k)', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 200, 'expected_return_pct' => 7,
        ];
        $this->post('/retirement-accounts', $row)->assertRedirect('/retirement/accounts');
        $account = RetirementAccount::firstOrFail();
        $this->assertSame('100.00', $account->employer_match_rate_pct);

        $this->put("/retirement-accounts/{$account->id}", $row + ['employer_match_rate_pct' => 50])
            ->assertRedirect('/retirement/accounts');
        $this->assertSame('50.00', $account->refresh()->employer_match_rate_pct);

        $this->put("/retirement-accounts/{$account->id}", $row + ['employer_match_rate_pct' => 400])
            ->assertSessionHasErrors('employer_match_rate_pct');
    }

    /**
     * $300 in at 50% earns $150 of a $200 match: $50 a month is left unpaid,
     * and the full match needs $400. Said per account, and under the slider.
     */
    public function test_the_match_left_unclaimed_is_shown(): void
    {
        $this->from('/retirement')->put('/situation', $this->situation(['retirement_spend_monthly' => 4000]))->assertRedirect('/retirement');
        RetirementAccount::factory()->for($this->user)->create([
            'name' => '401(k)', 'monthly_contribution' => 300,
            'employer_match_monthly' => 200, 'employer_match_rate_pct' => 50,
        ]);

        $this->get('/retirement/accounts')->assertOk()
            ->assertSee('50% up to')
            ->assertSeeInOrder(['$50', '/mo unclaimed; the full match needs', '$400'], false);

        $page = $this->get('/retirement')->assertOk();
        $page->assertSee('data-match-unclaimed', false)
            ->assertSee('Full employer match');
        $this->assertStringNotContainsString('data-match-unclaimed hidden', $page->getContent());
    }

    /**
     * The ordinary post for someone who states a mix: three shares, and the
     * return field left blank. Null is the provenance — it means "work it out"
     * — so no second column has to record which of the two was meant.
     */
    public function test_a_stated_mix_derives_the_return(): void
    {
        $this->post('/retirement-accounts', [
            'name' => 'Index fund', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => '',
            'allocation' => ['stocks' => 90, 'bonds' => 10, 'cash' => 0],
        ])->assertRedirect('/retirement/accounts');

        $account = RetirementAccount::firstOrFail();

        $this->assertNull($account->expected_return_pct);
        $this->assertSame('90/10/0', $account->mix->shorthand());
        $this->assertEqualsWithDelta(8.5, $account->resolvedReturn(), 0.01);
    }

    /**
     * A typed rate beside a stated mix is an override, and the order matters:
     * the rate wins. That is what makes the whole change a no-op for everyone
     * who already had a rate and no mix.
     */
    public function test_a_typed_rate_overrides_the_mix(): void
    {
        $this->post('/retirement-accounts', [
            'name' => 'Index fund', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 5,
            'allocation' => ['stocks' => 90, 'bonds' => 10, 'cash' => 0],
        ])->assertRedirect('/retirement/accounts');

        $account = RetirementAccount::firstOrFail();

        $this->assertEqualsWithDelta(5.0, $account->resolvedReturn(), 0.01);
        $this->assertTrue($account->overridesAllocation());
    }

    /**
     * Stating neither would project the balance flat and silently understate
     * everything, so the form refuses it rather than storing a zero that looks
     * deliberate.
     */
    public function test_an_account_must_state_a_rate_or_a_mix(): void
    {
        $this->from('/retirement/accounts')
            ->post('/retirement-accounts', [
                'name' => 'Mystery', 'balance' => 20000, 'monthly_contribution' => 300,
                'employer_match_monthly' => 0, 'expected_return_pct' => '',
            ])
            ->assertSessionHasErrors('expected_return_pct');

        $this->assertSame(0, RetirementAccount::count());
    }

    /**
     * The sum is enforced rather than normalized away. Normalizing is the right
     * degrade for a blob already on disk; doing it to a form post would tell
     * somebody 60/30/20 was accepted as entered when it was stored rescaled.
     */
    public function test_a_mix_that_does_not_add_up_is_refused(): void
    {
        $this->from('/retirement/accounts')
            ->post('/retirement-accounts', [
                'name' => 'Index fund', 'balance' => 20000, 'monthly_contribution' => 300,
                'employer_match_monthly' => 0, 'expected_return_pct' => '',
                'allocation' => ['stocks' => 60, 'bonds' => 30, 'cash' => 20],
            ])
            ->assertSessionHasErrors('allocation');

        $this->assertSame(0, RetirementAccount::count());
    }

    /**
     * The two ways a browser says "I did not fill this in" — three blanks, and
     * a partly-filled mix — must both pass, and both used to fail.
     *
     * Three blanks are a non-empty array summing to zero, which the sum check
     * read as a mix that does not add up while the normaliser beside it was
     * already storing the same post as null. And a share left empty was refused
     * outright by a bare `numeric` rule, so 60/40 with cash blank could not be
     * saved at all. Both are ValidatesAllocations' now, so fixing them here
     * fixed them for a strategy's two mixes at the same time.
     */
    public function test_an_untouched_or_partial_mix_is_not_an_error(): void
    {
        $this->post('/retirement-accounts', [
            'name' => 'Blank mix', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
            'allocation' => ['stocks' => '', 'bonds' => '', 'cash' => ''],
        ])->assertRedirect('/retirement/accounts');

        $account = RetirementAccount::firstOrFail();
        $this->assertNull($account->allocation, 'three blanks store nothing, never all-cash');
        $this->assertNull($account->mix);

        // A share left empty reads as zero, so 60/40 is a complete answer.
        $this->post('/retirement-accounts', [
            'name' => 'Partial mix', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => '',
            'allocation' => ['stocks' => 60, 'bonds' => 40, 'cash' => ''],
        ])->assertRedirect('/retirement/accounts');

        $partial = RetirementAccount::where('name', 'Partial mix')->firstOrFail();
        $this->assertSame('60/40/0', $partial->mix?->shorthand());
    }

    /**
     * The field is blank with the derived figure as a placeholder, never
     * pre-filled. Pre-filling is what silently froze the derived retirement
     * target into an override every time somebody opened the form to change
     * something else — the derived-target rule, whose lesson this inherits.
     */
    public function test_the_return_field_is_not_pre_filled(): void
    {
        $this->get('/retirement/accounts')
            ->assertOk()
            ->assertDontSee('name="expected_return_pct" value="7"', false)
            ->assertSee('Worked out from the mix above', false);
    }

    /**
     * The Overview projects a derived account exactly as it would one carrying
     * the same rate typed in. This is the whole integration point — every
     * engine read goes through resolvedReturn().
     */
    public function test_a_derived_account_projects_like_a_typed_one(): void
    {
        $this->post('/retirement', $this->situation());

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Derived', 'balance' => 100000, 'monthly_contribution' => 500,
            'employer_match_monthly' => 0,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 50, 'bonds' => 50, 'cash' => 0],
        ]);

        $derived = app(RetirementProjector::class)
            ->blendedReturn(RetirementAccount::forUser()->get());

        $this->assertEqualsWithDelta(6.5, $derived, 0.01);
    }

    /**
     * The Overview and other pickers list accounts by name alone, so two
     * accounts sharing a name would be indistinguishable there. The server
     * refuses the duplicate rather than letting the modal close over it — a
     * user who typed real data into that second "Roth IRA" would have no way
     * to tell which entry was theirs.
     */
    public function test_an_account_name_must_be_unique_per_user(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Roth IRA']);

        $this->from('/retirement/accounts')
            ->post('/retirement-accounts', [
                'name' => 'Roth IRA', 'balance' => 5000, 'monthly_contribution' => 100,
                'employer_match_monthly' => 0, 'expected_return_pct' => 7,
            ])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, RetirementAccount::count());

        // A different user's account of the same name is no collision at all.
        RetirementAccount::factory()->create(['name' => 'Roth IRA']);

        // And editing an account to keep its own name is not a collision with itself.
        $account = RetirementAccount::where('user_id', $this->user->id)->firstOrFail();
        $this->put("/retirement-accounts/{$account->id}", [
            'name' => 'Roth IRA', 'balance' => 6000, 'monthly_contribution' => 100,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
        ])->assertRedirect('/retirement/accounts');
    }

    /**
     * The link is optional, and its picker offers only categories the budget
     * subtracts — an income line would count the same dollars on both sides of
     * the ceiling. The server refuses one posted anyway, since the picker is a
     * suggestion and the rule is the guarantee.
     */
    public function test_an_account_links_to_a_money_out_category_only(): void
    {
        $transfer = Category::factory()->for($this->user)->create([
            'cash_flow' => CashFlow::Transfer, 'name' => 'To Retirement',
        ]);
        $income = Category::factory()->for($this->user)->create([
            'cash_flow' => CashFlow::Income, 'name' => 'Salary',
        ]);

        $this->post('/retirement-accounts', [
            'name' => 'Roth IRA', 'balance' => 20000, 'monthly_contribution' => 300,
            'employer_match_monthly' => 0, 'expected_return_pct' => 7,
            'category_id' => $transfer->id,
        ])->assertRedirect('/retirement/accounts');

        $account = RetirementAccount::firstOrFail();
        $this->assertSame($transfer->id, $account->category_id);

        $this->from('/retirement/accounts')
            ->put("/retirement-accounts/{$account->id}", [
                'name' => 'Roth IRA', 'balance' => 20000, 'monthly_contribution' => 300,
                'employer_match_monthly' => 0, 'expected_return_pct' => 7,
                'category_id' => $income->id,
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertSame($transfer->id, $account->refresh()->category_id);

        // And the picker offers exactly what the rule accepts.
        $this->get('/retirement/accounts')
            ->assertOk()
            ->assertSee('id="accountCategory"', false)
            ->assertSee('To Retirement')
            ->assertDontSee('Salary');
    }

    /**
     * A foreign category is refused the same way a foreign account is — the
     * exists() rule is scoped to the signed-in user.
     */
    public function test_an_account_cannot_link_to_another_users_category(): void
    {
        $theirs = Category::factory()->create(['cash_flow' => CashFlow::Transfer]);

        $this->from('/retirement/accounts')
            ->post('/retirement-accounts', [
                'name' => 'Roth IRA', 'balance' => 20000, 'monthly_contribution' => 300,
                'employer_match_monthly' => 0, 'expected_return_pct' => 7,
                'category_id' => $theirs->id,
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertSame(0, RetirementAccount::count());
    }

    public function test_foreign_account_not_accessible(): void
    {
        $foreign = RetirementAccount::factory()->create();

        $this->delete("/retirement-accounts/{$foreign->id}")->assertNotFound();
    }

    /**
     * The strip is the page's identity: a tab with nothing to say is disabled,
     * never removed. Strategies gates on accounts rather than on the situation.
     */
    public function test_the_strategies_tab_is_disabled_without_accounts(): void
    {
        RetirementPlan::factory()->for($this->user)->create();

        $this->get('/retirement')->assertOk()->assertSee('nav-link disabled', false);

        RetirementAccount::factory()->for($this->user)->create();

        $this->get('/retirement')->assertOk()->assertDontSee('nav-link disabled', false);
    }

    public function test_every_retirement_tab_shares_one_width(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create();
        RetirementStrategy::factory()->for($this->user)->create();

        foreach (['/retirement', '/retirement/accounts', '/retirement/strategies'] as $url) {
            $this->get($url)->assertOk()->assertSee('container-fluid container-cards', false);
        }
    }

    /**
     * The course table's Retires column and the Outlook name the same year. The
     * table used to add the rounded year offset to this year, so someone 61 in
     * December retiring at 64 in May 2029 read 2028 there and 2029 above it.
     */
    public function test_the_course_table_retires_in_the_outlooks_year(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 13));
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1965-05-01',
            'target_retirement_age' => 64,
            'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('data-label="Retires">2029</td>', false)
            ->assertDontSee('data-label="Retires">2028</td>', false);
    }

    // ---- The contribution slider's funding bands ---------------------------

    /**
     * A budget for this year, which is the whole of what makes the capacity
     * anything other than blind on this axis: forContributions() leaves the
     * debt-budget tier null with a reason, so `unallocated` is the only tier
     * that can be known and a surplus is what knows it.
     */
    private function budgetWithSurplus(): void
    {
        foreach ([[CashFlow::Income, 120000], [CashFlow::Expense, 60000]] as [$flow, $amount]) {
            $category = Category::factory()->for($this->user)->create(['cash_flow' => $flow]);

            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id,
                'year' => now()->year,
                'amount' => $amount,
            ]);
        }
    }

    /**
     * A budget line that funds the accounts — the shape the budgeted band
     * needs, and the one the default category set ships as "To Retirement".
     */
    private function linkRetirementBudget(float $annual = 6000): void
    {
        $category = Category::factory()->for($this->user)->create([
            'cash_flow' => CashFlow::Transfer, 'name' => 'To Retirement',
        ]);

        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => $annual,
        ]);

        RetirementAccount::forUser()->update(['category_id' => $category->id]);
    }

    private function seedSituation(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);
    }

    /**
     * The bands are painted onto the contribution slider's own track, because
     * this chart's x axis is time rather than the contribution — see the
     * funding-bands rule in docs/retirement-rules.md. Server-rendered, so the
     * track is banded before any script runs, and pinned here because the
     * gradient is the one half of the feature no JS test can see.
     *
     * The stops are asserted as calc() rather than as bare percentages: a range
     * handle's center travels from half a thumb in to half a thumb short of the
     * far edge, so a boundary at a naive p% sits beside the handle it describes
     * rather than under it, and the chip and its band then disagree at every
     * boundary.
     */
    public function test_the_contribution_track_carries_the_funding_bands(): void
    {
        $this->seedSituation();
        $this->budgetWithSurplus();
        $this->linkRetirementBudget();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('--contribution-track: linear-gradient(to right,', false)
            ->assertSee('var(--band-track-debt_budget)', false)
            ->assertSee('calc(var(--range-thumb) / 2 + (100% - var(--range-thumb))', false)
            ->assertSee('data-contribution-tier', false)
            // The dark band is what the budget carries, not what is already
            // going in — that figure is the `current` marker, and a band
            // repeating a marker is one reading printed twice.
            ->assertSee('Budgeted for retirement')
            ->assertDontSee('What you already contribute');
    }

    /**
     * The budgeted band exists only where a budget line funds the accounts. With
     * nothing linked it must be absent from the track *and* from the tier the
     * chip reads — the contribution floor is zero, so tierAt($0) would otherwise
     * answer "budgeted" for a budget line the reader does not have.
     */
    public function test_an_unlinked_plan_gets_no_budgeted_band_and_is_told_why(): void
    {
        $this->seedSituation();
        $this->budgetWithSurplus();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('--contribution-track: linear-gradient(to right,', false)
            ->assertDontSee('var(--band-track-debt_budget)', false)
            ->assertSee('None of your accounts name the budget line that funds them')
            ->assertSee('Link an account to its budget line');
    }

    /**
     * The dark band said in words, on the branch where the budget line does not
     * cover what is already going into it — the half a state line that appeared
     * only when there was room left would never show.
     */
    public function test_the_axis_states_the_budget_against_the_contributions(): void
    {
        $this->seedSituation();
        $this->budgetWithSurplus();
        // $250/mo budgeted against a $500/mo contribution.
        $this->linkRetirementBudget(3000);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('funding these accounts')
            ->assertSee('more than the budget carries');
    }

    /**
     * The computed markers, which the payload has always carried and nothing
     * rendered: the spend slider had its scale and this one had none.
     */
    public function test_the_contribution_slider_renders_its_markers(): void
    {
        $this->seedSituation();
        $this->budgetWithSurplus();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('retirement-contribution-mark', false)
            ->assertSee('What you contribute now')
            ->assertSee('What your budget covers');
    }

    /**
     * "Makes the money last" is a threshold, so each axis draws the region on
     * its losing side of it — and both the line and the region have to be in
     * the markup whether or not the server has a figure for them yet.
     *
     * retirement-chart.js recomputes both thresholds from the *opposing* handle
     * on every drag, so an element the server withheld could never be brought
     * back onto the axis: a required contribution of $0 at page load, which is
     * this test's situation, would be unreachable for the rest of the visit.
     */
    public function test_the_tracking_thresholds_and_their_zones_are_always_rendered(): void
    {
        // No budget, so there is nothing to spend in retirement and therefore
        // nothing a contribution is required to fund. Both markers drop out of
        // the payload; neither may drop out of the page.
        $this->seedSituation();

        $html = $this->get('/retirement')->assertOk()->getContent();

        foreach ([
            'data-mark="required"', 'data-zone="required"',
            'data-mark="sustainable"', 'data-zone="sustainable"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        // Rendered, but not yet claiming anything — the browser owns visibility
        // from the first apply() onwards.
        $this->assertMatchesRegularExpression('/data-mark="required"\s+hidden/', $html);
        $this->assertStringContainsString('data-zone="required" hidden', $html);
    }

    /**
     * A blind capacity draws no bands at all rather than guessing, and that has
     * to reach the *track* too — a gradient built from an empty zone list would
     * paint one band across the whole slider and claim the budget covers every
     * level of it. The chip goes with them: with no band under the handle there
     * is nothing for it to name, and the alert above the chart already says why.
     */
    public function test_no_budget_means_no_bands_no_chip_and_a_plain_track(): void
    {
        $this->seedSituation();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="contributionSlider"', false)
            ->assertDontSee('--contribution-track', false)
            // The chip's element is always in the markup; what a blind capacity
            // withholds is the tier it would name. It is the only data-tier the
            // server renders anywhere, so its absence is the whole assertion.
            ->assertSee('data-contribution-tier', false)
            ->assertDontSee('data-tier="', false)
            ->assertSee('only the funding bands are');
    }

    // ---- The Monte Carlo fan -----------------------------------------------

    /**
     * The old best/worst-case switch is gone, replaced by a picker and a button.
     *
     * Both halves are worth asserting. The switch's absence is the visible end
     * of removing `retirement.show_band` from the view-preference registry, and
     * a stray one left rendering would post to an endpoint that now 422s on an
     * unknown key.
     */
    public function test_the_chart_carries_a_course_picker_and_a_run_button(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady']);

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('id="simulationCourse"', false)
            ->assertSee('id="runSimulation"', false)
            ->assertSee('id="simulationReadout"', false)
            // Every course is offered, not only the strategies — the current
            // course gets a fan even though it never got a band.
            ->assertSee('value="current"', false)
            ->assertDontSee('Best and worst case')
            ->assertDontSee('retirement.show_band');
    }

    public function test_a_simulation_returns_a_fan_and_a_success_rate(): void
    {
        config()->set('finuoso.retirement.monte_carlo.trials', 50);

        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 250000]);

        $response = $this->getJson('/retirement/simulation?'.http_build_query([
            'course' => 'current',
            'monthly_contribution' => 1200,
            'retirement_spend_monthly' => 4000,
        ]))->assertOk();

        $response->assertJsonStructure([
            'course', 'label', 'slot', 'contribution', 'spend', 'volatility_pct',
            'final_age', 'p10', 'p50', 'p90', 'success_rate', 'trials',
            'median_depletion_year', 'early_depletion_year',
        ]);

        $payload = $response->json();

        $this->assertSame('current', $payload['course']);
        $this->assertSame(50, $payload['trials']);
        $this->assertSame(90, $payload['final_age']);
        $this->assertGreaterThanOrEqual(0.0, $payload['success_rate']);
        $this->assertLessThanOrEqual(1.0, $payload['success_rate']);
        $this->assertSameSize($payload['p10'], $payload['p90']);
    }

    /**
     * A strategy key belonging to somebody else. It 404s not by a second
     * ownership check but because RetirementAxis builds its courses from
     * `forUser()`, so a foreign strategy never appears in the list to be found.
     */
    public function test_another_users_course_is_not_simulated(): void
    {
        config()->set('finuoso.retirement.monte_carlo.trials', 50);

        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create();

        $theirs = RetirementStrategy::factory()
            ->for(User::factory()->create())
            ->create(['name' => 'Not yours']);

        $this->getJson('/retirement/simulation?'.http_build_query([
            'course' => 'strategy-'.$theirs->id,
            'retirement_spend_monthly' => 4000,
        ]))->assertNotFound();
    }

    public function test_an_unknown_course_is_a_404_and_a_missing_spend_is_a_422(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        RetirementAccount::factory()->for($this->user)->create();

        $this->getJson('/retirement/simulation?course=nonsense&retirement_spend_monthly=4000')
            ->assertNotFound();

        $this->getJson('/retirement/simulation?course=current')
            ->assertStatus(422);
    }

    /** No situation means no course to run, and nothing to guess at. */
    public function test_a_simulation_without_a_situation_is_a_404(): void
    {
        $this->getJson('/retirement/simulation?course=current&retirement_spend_monthly=4000')
            ->assertNotFound();
    }
}
