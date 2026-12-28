<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardWidgetTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_first_visit_seeds_default_widgets_once(): void
    {
        $this->get('/dashboard')->assertOk();

        // Read from the registry rather than restated: the seeded set is expected
        // to grow, and a literal here turns adding a widget type into a test edit.
        $this->assertSame(
            WidgetRegistry::DEFAULTS,
            DashboardWidget::orderBy('sort_order')->pluck('type')->all(),
        );

        $this->get('/dashboard')->assertOk();
        $this->assertSame(count(WidgetRegistry::DEFAULTS), DashboardWidget::count());
    }

    public function test_an_emptied_dashboard_stays_empty_and_offers_both_ways_back(): void
    {
        $this->get('/dashboard');
        DashboardWidget::query()->delete();

        $this->get('/dashboard')->assertOk()
            ->assertSee('No dashboard widgets configured')
            ->assertSee('Restore defaults')
            ->assertDontSee('data-widget-id', false);
        $this->assertSame(0, DashboardWidget::count());
    }

    public function test_a_user_who_already_has_widgets_is_marked_rather_than_seeded(): void
    {
        // Laid out before the seeded marker existed: the first visit since must
        // not add the defaults beside what the user already arranged.
        DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth', 'sort_order' => 0]);

        $this->get('/dashboard')->assertOk();

        $this->assertSame(['net-worth'], DashboardWidget::pluck('type')->all());
        $this->assertNotNull($this->user->fresh()->settings->dashboard_seeded_at);
    }

    /** The card is an account and a debt, but it is one thing owed (docs/debt-rules.md). */
    public function test_net_worth_counts_a_linked_card_once(): void
    {
        $checking = Account::factory()->for($this->user)->create(['starting_balance' => 5000]);
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard, 'starting_balance' => -1200]);
        $debt = DebtAccount::factory()->for($this->user)->create(['account_id' => $card->id, 'balance' => 1200]);
        DebtAccount::factory()->for($this->user)->create(['balance' => 300]);
        $worth = fn () => app(WidgetRegistry::class)->get('net-worth')->data(new DashboardWidget);

        $this->assertEquals([5000, 1500, 3500], [$worth()['account_total'], $worth()['debt_total'], $worth()['net_worth']]);

        // Paying the card moves money, not net worth, though the debt still
        // stores what it owed when it was last saved.
        app(TransferService::class)->create($checking, $card, ['date' => today()->toDateString(), 'amount' => 200]);
        $this->assertEquals([4800, 1300, 3500], [$worth()['account_total'], $worth()['debt_total'], $worth()['net_worth']]);

        // Paid past zero, the credit is money in an account.
        app(TransferService::class)->create($checking, $card, ['date' => today()->toDateString(), 'amount' => 1050]);
        $this->assertEquals([3800, 300, 3500], [$worth()['account_total'], $worth()['debt_total'], $worth()['net_worth']]);

        // Closed out, the debt counts nothing and the account speaks for itself.
        $debt->forceFill(['closed_at' => now()])->save();
        $this->assertEquals(3500, $worth()['net_worth']);
    }

    public function test_restoring_defaults_replaces_the_layout(): void
    {
        $this->get('/dashboard');
        DashboardWidget::query()->delete();
        DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth', 'sort_order' => 0]);

        $this->post('/dashboard/widgets/defaults')->assertRedirect('/dashboard');

        $this->assertSame(
            WidgetRegistry::DEFAULTS,
            DashboardWidget::orderBy('sort_order')->pluck('type')->all(),
        );
    }

    public function test_restoring_defaults_is_a_clean_slate_including_a_widget_hidden_with_accounts_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->get('/dashboard');
        $hidden = DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => 1], 'sort_order' => 9,
        ]);

        $this->post('/dashboard/widgets/defaults')->assertRedirect('/dashboard');

        $this->assertDatabaseMissing('dashboard_widgets', ['id' => $hidden->id]);
        $this->assertSame(WidgetRegistry::DEFAULTS, DashboardWidget::orderBy('sort_order')->pluck('type')->all());
    }

    public function test_the_tip_tile_shows_on_a_fresh_dashboard(): void
    {
        Category::factory()->for($this->user)->create();

        $this->get('/dashboard')->assertOk()->assertSee('id="dashboardHint"', false);
    }

    /** Held back, not dismissed, before set-up: it is there once a category is. */
    public function test_the_tip_tile_waits_for_categories_and_records_nothing(): void
    {
        $this->get('/dashboard')->assertOk()->assertDontSee('id="dashboardHint"', false);
        $this->assertNull($this->user->fresh()->settings->dashboard_hint_dismissed_at);

        Category::factory()->for($this->user)->create();
        $this->get('/dashboard')->assertOk()->assertSee('id="dashboardHint"', false);
    }

    /** Every way of changing the dashboard retires the tip, and nothing brings it back. */
    public function test_any_change_retires_the_tip_for_good(): void
    {
        Category::factory()->for($this->user)->create();
        $changes = [
            'add' => fn () => $this->postJson('/dashboard/widgets', ['type' => 'net-worth'])->assertCreated(),
            'remove' => fn () => $this->deleteJson('/dashboard/widgets/'.DashboardWidget::first()->id)->assertOk(),
            'reorder' => fn () => $this->putJson('/dashboard/widgets/order', [
                'ids' => DashboardWidget::orderByDesc('sort_order')->pluck('id')->all(),
            ])->assertOk(),
            'restore' => fn () => $this->post('/dashboard/widgets/defaults')->assertRedirect(),
            'close' => fn () => $this->deleteJson('/dashboard/hint')->assertOk(),
            'change' => function () {
                $category = Category::factory()->for($this->user)->create();
                $widget = DashboardWidget::factory()->for($this->user)->create([
                    'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id],
                ]);
                $this->putJson("/dashboard/widgets/{$widget->id}", ['settings' => ['category_id' => $category->id]])
                    ->assertOk();
            },
        ];

        foreach ($changes as $name => $change) {
            $this->user->settings()->delete();
            $this->user->unsetRelation('settings');
            DashboardWidget::query()->delete();

            $this->get('/dashboard')->assertSee('id="dashboardHint"', false);
            $change();
            $this->user->unsetRelation('settings');

            $this->assertNotNull($this->user->fresh()->settings->dashboard_hint_dismissed_at, $name);
            $this->get('/dashboard')->assertDontSee('id="dashboardHint"', false);
        }

        // The default layout rebuilt by hand is a layout, not a reset of the tip.
        DashboardWidget::query()->delete();
        DashboardWidget::seedDefaults();
        $this->get('/dashboard')->assertDontSee('id="dashboardHint"', false);
    }

    public function test_an_existing_customized_layout_gets_no_tip_and_an_untouched_one_does(): void
    {
        DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth', 'sort_order' => 0]);
        $this->get('/dashboard')->assertDontSee('id="dashboardHint"', false);

        $other = $this->signIn();
        Category::factory()->for($other)->create();
        foreach (WidgetRegistry::DEFAULTS as $i => $type) {
            DashboardWidget::factory()->for($other)->create(['type' => $type, 'sort_order' => $i]);
        }
        $this->get('/dashboard')->assertSee('id="dashboardHint"', false);
    }

    public function test_restoring_defaults_touches_only_the_signed_in_users_widgets(): void
    {
        $foreign = DashboardWidget::factory()->create(['type' => 'net-worth']);

        $this->post('/dashboard/widgets/defaults');

        $this->assertDatabaseHas('dashboard_widgets', ['id' => $foreign->id]);
    }

    public function test_a_widget_added_before_set_up_is_quiet_too(): void
    {
        $html = $this->postJson('/dashboard/widgets', ['type' => 'debt-payoff'])->assertCreated()->json('html');

        $this->assertStringContainsString('Starts once your budget is set up', $html);
        $this->assertStringNotContainsString('Open the debt advisor', $html);
    }

    public function test_adding_a_widget_returns_rendered_html(): void
    {
        $this->get('/dashboard'); // seeds the defaults at sort_order 0..n-1
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 1200, 'apr_pct' => 12, 'minimum_payment' => 200,
        ]);

        $response = $this->postJson('/dashboard/widgets', ['type' => 'debt-payoff'])
            ->assertCreated()
            ->assertJsonStructure(['id', 'html']);

        $this->assertStringContainsString('Debt Payoff', $response->json('html'));
        $this->assertStringContainsString('Debt-free date', $response->json('html'));
        $this->assertDatabaseHas('dashboard_widgets', [
            'id' => $response->json('id'),
            'type' => 'debt-payoff',
            'sort_order' => count(WidgetRegistry::DEFAULTS),
        ]);
    }

    public function test_unknown_widget_type_is_rejected(): void
    {
        $this->postJson('/dashboard/widgets', ['type' => 'nonsense'])->assertUnprocessable();
    }

    public function test_account_spotlight_requires_an_owned_account(): void
    {
        $mine = Account::factory()->for($this->user)->create();
        $other = Account::factory()->create(); // belongs to a different user

        $this->postJson('/dashboard/widgets', ['type' => 'account-spotlight'])
            ->assertUnprocessable();
        $this->postJson('/dashboard/widgets', [
            'type' => 'account-spotlight', 'settings' => ['account_id' => $other->id],
        ])->assertUnprocessable();
        $this->postJson('/dashboard/widgets', [
            'type' => 'account-spotlight', 'settings' => ['account_id' => $mine->id],
        ])->assertCreated();
    }

    public function test_two_account_spotlights_render_their_own_accounts(): void
    {
        $checking = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking']);
        $savings = Account::factory()->for($this->user)->create(['name' => 'High-Yield Savings']);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $checking->id], 'sort_order' => 0,
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $savings->id], 'sort_order' => 1,
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Account: Everyday Checking')
            ->assertSee('Account: High-Yield Savings');
    }

    public function test_deleting_widgets_enforces_ownership(): void
    {
        $this->get('/dashboard');
        $widget = DashboardWidget::first();
        $foreign = DashboardWidget::factory()->create(); // other user's widget

        $this->deleteJson("/dashboard/widgets/{$foreign->id}")->assertNotFound();

        $this->deleteJson("/dashboard/widgets/{$widget->id}")->assertOk();
        $this->assertDatabaseMissing('dashboard_widgets', ['id' => $widget->id]);
    }

    public function test_reordering_persists_and_validates_the_id_set(): void
    {
        $this->get('/dashboard');
        $ids = DashboardWidget::orderBy('sort_order')->pluck('id')->all();

        $this->putJson('/dashboard/widgets/order', ['ids' => array_reverse($ids)])->assertOk();
        $this->assertSame(array_reverse($ids), DashboardWidget::orderBy('sort_order')->pluck('id')->all());
        $this->get('/dashboard')->assertSeeInOrder([
            'Life Insurance', 'Retirement Health', 'Savings Planner', 'Tracking to Budget',
        ]);

        // Missing one widget
        $this->putJson('/dashboard/widgets/order', ['ids' => array_slice($ids, 1)])
            ->assertUnprocessable();

        // Another user's widget swapped in
        $foreign = DashboardWidget::factory()->create();
        $swapped = $ids;
        $swapped[0] = $foreign->id;
        $this->putJson('/dashboard/widgets/order', ['ids' => $swapped])->assertUnprocessable();
    }

    public function test_changing_a_spotlights_subject_keeps_its_place(): void
    {
        $checking = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking']);
        $savings = Account::factory()->for($this->user)->create(['name' => 'High-Yield Savings']);
        $this->get('/dashboard');
        $widget = DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $checking->id], 'sort_order' => 2,
        ]);

        $response = $this->putJson("/dashboard/widgets/{$widget->id}", [
            'settings' => ['account_id' => $savings->id],
        ])->assertOk()->assertJsonPath('id', $widget->id);

        $this->assertStringContainsString('Account: High-Yield Savings', $response->json('html'));
        $widget->refresh();
        $this->assertSame($savings->id, (int) $widget->setting('account_id'));
        $this->assertSame(2, $widget->sort_order);
    }

    public function test_changing_a_subject_is_validated_like_adding_one(): void
    {
        $mine = SavingsGoal::factory()->for($this->user)->create();
        $closed = SavingsGoal::factory()->for($this->user)->create(['closed_at' => now()]);
        $foreign = SavingsGoal::factory()->create();
        $widget = DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $mine->id],
        ]);

        foreach ([$closed->id, $foreign->id, null] as $id) {
            $this->putJson("/dashboard/widgets/{$widget->id}", ['settings' => ['savings_goal_id' => $id]])
                ->assertUnprocessable();
        }
        $this->assertSame($mine->id, (int) $widget->fresh()->setting('savings_goal_id'));
    }

    public function test_changing_a_subject_refuses_another_users_widget_and_a_widget_with_no_subject(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $foreign = DashboardWidget::factory()->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => 1],
        ]);
        $plain = DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth']);

        $this->putJson("/dashboard/widgets/{$foreign->id}", ['settings' => ['category_id' => $category->id]])
            ->assertNotFound();
        $this->putJson("/dashboard/widgets/{$plain->id}", ['settings' => ['category_id' => $category->id]])
            ->assertUnprocessable();
        $this->assertNull($plain->fresh()->settings);
    }

    public function test_an_account_spotlight_hidden_with_accounts_off_cannot_be_changed(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $account = Account::factory()->for($this->user)->create();
        $widget = DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $account->id],
        ]);

        $this->putJson("/dashboard/widgets/{$widget->id}", ['settings' => ['account_id' => $account->id]])
            ->assertNotFound();
    }

    public function test_a_broken_spotlight_offers_to_choose_another_subject(): void
    {
        $finished = SavingsGoal::factory()->for($this->user)->create(['name' => 'Boat', 'closed_at' => now()]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $finished->id], 'sort_order' => 0,
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => 999], 'sort_order' => 1,
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Boat is finished.')
            ->assertSee('Choose another goal')
            ->assertSee('This category no longer exists.')
            ->assertSee('Choose another category')
            ->assertSee('id="configureWidgetModal"', false);
    }

    public function test_account_spotlight_shows_balance_and_recent_transactions(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 100]);
        Transaction::factory()->for($this->user)->for($account)->create([
            'payee' => 'Corner Coffee', 'amount' => -4.50, 'date' => now()->toDateString(),
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $account->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Recent transactions')
            ->assertSee('Corner Coffee')
            // Whole dollars on the dashboard (the widget fit rule): 95.50 rounds up.
            ->assertSee('$96');
    }

    public function test_account_spotlight_survives_a_deleted_account(): void
    {
        $account = Account::factory()->for($this->user)->create();
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'account-spotlight', 'settings' => ['account_id' => $account->id],
        ]);
        $account->delete();

        $this->get('/dashboard')->assertOk()->assertSee('no longer exists');
    }

    public function test_debt_payoff_widget_shows_cta_without_debts(): void
    {
        Category::factory()->for($this->user)->create();
        DashboardWidget::factory()->for($this->user)->create(['type' => 'debt-payoff']);

        $this->get('/dashboard')->assertOk()->assertSee('Open the debt advisor');
    }

    /**
     * The widget asks the current course exactly as the advisor's Overview does.
     * It used to simulate bare minimums with no extra payment and no pool, so a
     * user paying more than the minimums saw a later date on the dashboard than
     * on the Overview.
     */
    public function test_debt_payoff_widget_follows_the_current_course(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 18, 'minimum_payment' => 100,
        ]);
        DebtPlanSetting::create(['monthly_pool' => 500, 'rollover' => true]);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'debt-payoff']);

        $overview = $this->get('/debt-advisor')->assertOk()->viewData('comparison')['baseline'];
        $minimumsOnly = app(DebtPayoffCalculator::class)
            ->simulate(DebtAccount::forUser()->open()->get(), 'avalanche');

        $this->assertNotSame($minimumsOnly['debt_free_date'], $overview['debt_free_date']);
        $this->get('/dashboard')->assertOk()
            ->assertSee($overview['debt_free_date'])
            ->assertSee('Debt-free date on your current course');
    }

    public function test_net_worth_widget_sums_assets_minus_debts(): void
    {
        Account::factory()->for($this->user)->create(['starting_balance' => 1000]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 500]);
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 250, 'apr_pct' => 10, 'minimum_payment' => 25,
        ]);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth']);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Net worth today')
            ->assertSee('$1,250');
    }

    public function test_savings_goal_spotlight_shows_progress_and_monthly_needed(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Boat', 'target_amount' => 1200, 'current_amount' => 200,
            'started_on' => now()->subMonths(2)->toDateString(),
            'target_date' => now()->addMonths(10)->toDateString(),
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Goal: Boat')
            ->assertSee('to go by')
            ->assertSee('$1,000');
    }

    public function test_savings_goal_spotlight_says_a_passed_date_has_passed(): void
    {
        // It used to divide the remainder by one month: "save all of it now".
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Boat', 'target_amount' => 1200, 'current_amount' => 200,
            'started_on' => now()->subYear()->toDateString(),
            'target_date' => now()->subMonth()->toDateString(),
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('The target date has passed.')
            ->assertDontSee('/mo', false);
    }

    public function test_savings_goal_spotlight_says_nothing_about_months_for_an_ongoing_goal(): void
    {
        // Without the null-target_date guard in the widget, data() fatals in
        // diffInMonths() long before the partial gets to decide what to print.
        $goal = SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Goal: Emergency Fund')
            ->assertSee('Not fully funded')
            ->assertDontSee('Behind')
            ->assertSee('$5,200')            // still names what is left
            ->assertSee('No target date')
            ->assertDontSee('to go by')
            ->assertDontSee('/mo');
    }

    public function test_savings_goals_widget_says_what_an_ongoing_goal_still_needs(): void
    {
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ]);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'savings-goals', 'settings' => []]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('1 not fully funded')
            ->assertSee('Not fully funded &middot; $5,200 to go', false)
            ->assertDontSee('Behind');
    }

    public function test_savings_goal_spotlight_reports_a_funded_goal_as_funded(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Boat', 'target_amount' => 1200, 'current_amount' => 1200,
            'started_on' => now()->subMonths(2)->toDateString(),
            'target_date' => now()->addMonths(10)->toDateString(),
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Fully funded')
            ->assertSee('Target reached')
            ->assertDontSee('to go by');
    }

    public function test_category_spotlight_shows_ytd_vs_budget(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => (int) now()->year, 'amount' => 1200,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => (int) now()->year,
            'month' => (int) now()->month, 'amount' => 50,
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Category: Dining')
            ->assertSee('Annual budget');
    }

    public function test_monthly_cash_flow_widget_totals_this_month(): void
    {
        // Pin to the last day of a month: a bare-date upper bound would drop a
        // transaction dated today because the stored `date` carries a 00:00:00
        // time component that string-sorts past it. Freezing the clock makes this
        // boundary case run every day, not only at real month-end.
        $this->travelTo('2026-01-31 12:00:00');

        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->create([
            'amount' => 2000, 'date' => now()->startOfMonth()->toDateString(),
        ]);
        Transaction::factory()->for($this->user)->for($account)->create([
            'amount' => -500, 'date' => now()->toDateString(),
        ]);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'monthly-cash-flow']);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Net cash flow')
            ->assertSee('$2,000')
            ->assertSee('$500');
    }
}
