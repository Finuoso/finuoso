<?php

namespace Tests\Feature;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Enums\CashFlowTerms;
use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\CurrentUser;
use App\Support\ViewPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_every_tab_renders_with_the_sidebar(): void
    {
        $urls = [
            '/settings/general', '/settings/appearance', '/settings/import-mappings',
            '/settings/security', '/settings/about',
        ];

        foreach ($urls as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('General')
                ->assertSee('Appearance')
                ->assertSee('Import Memory')
                ->assertSee('Security')
                ->assertSee('About');
        }
    }

    public function test_settings_index_opens_the_general_tab(): void
    {
        $this->get('/settings')->assertRedirect('/settings/general');
    }

    /**
     * About announces whatever releases `config('finuoso.about')` carries, so this
     * reads the config rather than naming a version — a new release needs no edit
     * here. It replaced the "no releases yet" empty state at 0.1.0.
     *
     * An entry is version + notes and carries no date: the list says what changed
     * in a version, deliberately not when.
     */
    public function test_about_lists_the_configured_changelog(): void
    {
        $release = config('finuoso.about.changelog')[0];

        $this->assertArrayNotHasKey('date', $release);

        $this->get('/settings/about')
            ->assertOk()
            ->assertSee(config('finuoso.about.version'))
            ->assertSee($release['version'])
            ->assertSee($release['notes'][0])
            ->assertDontSee('No releases yet', false);
    }

    /**
     * The license notice the footer gave up lives here: the license, the
     * warranty disclaimer, this version's source and the full license text.
     */
    public function test_about_carries_the_license_notice(): void
    {
        config()->set('finuoso.about.source_ref', 'v0.4.0');

        $this->get('/settings/about')
            ->assertOk()
            ->assertSee('id="aboutLicense"', false)
            ->assertSee('GNU Affero General Public License, version 3')
            ->assertSee('AGPL-3.0-only')
            ->assertSee('no warranty')
            ->assertSee('href="https://github.com/Finuoso/finuoso/tree/v0.4.0"', false)
            ->assertSee('href="https://www.gnu.org/licenses/agpl-3.0.html"', false);
    }

    /**
     * A shipped 0.x version is released, so the badge says Beta, never
     * "Pre-release", and it goes when about.beta does (1.0.0).
     */
    public function test_about_marks_a_beta_install_as_beta(): void
    {
        config()->set('finuoso.about.beta', true);
        $this->get('/settings/about')->assertOk()
            ->assertSee('<span class="badge text-bg-warning">Beta</span>', false)
            ->assertDontSee('Pre-release');

        config()->set('finuoso.about.beta', false);
        $this->get('/settings/about')->assertOk()
            ->assertDontSee('<span class="badge text-bg-warning">Beta</span>', false);
    }

    /**
     * A user who has never opened Settings has no row at all — the defaults come
     * from the model, so nothing may assume one exists.
     */
    public function test_defaults_apply_without_a_stored_row(): void
    {
        $this->assertSame(0, UserSetting::count());
        $this->assertTrue($this->user->settings->accounts_enabled);
        $this->get('/')->assertRedirect(route('dashboard'));
        $this->get('/accounts')->assertOk();
    }

    // ------------------------------------------------------------ cash-flow terms

    public function test_cash_flow_terms_default_to_the_cash_in_out_wording(): void
    {
        Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense,
        ]);

        $this->assertSame(CashFlowTerms::CashInOut, $this->user->settings->cash_flow_terms);
        $this->get('/tracking')->assertOk()->assertSee('Cash Out')->assertDontSee('Expenses');
    }

    /**
     * The point of the preference is that one save changes the wording everywhere,
     * so this walks the pages that name the sections rather than trusting the enum.
     */
    public function test_chosen_wording_applies_across_the_app(): void
    {
        Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense,
        ]);

        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '1', 'cash_flow_terms' => 'income_expense',
        ])->assertRedirect('/settings/general');

        $this->assertSame(CashFlowTerms::IncomeExpense, $this->user->fresh()->settings->cash_flow_terms);

        // Heading form: names a whole section.
        foreach (['/tracking', '/budget', '/reports/budget'] as $url) {
            $this->get($url)->assertOk()->assertSee('Expenses')->assertDontSee('Cash Out');
        }

        // Same wording in an optgroup label, built by <x-category-options>.
        $this->get('/accounts')->assertOk();
        $this->get('/categories')->assertOk()->assertSee('Expense')->assertDontSee('Cash Out');

        // And in the CSV export's section-heading rows.
        $body = $this->get('/tracking/'.now()->year.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Expenses', $body);
        $this->assertStringNotContainsString('Cash Out', $body);
    }

    public function test_cash_flow_terms_must_be_one_of_the_offered_vocabularies(): void
    {
        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '1', 'cash_flow_terms' => 'pirate',
        ])->assertSessionHasErrors('cash_flow_terms');
    }

    // ---------------------------------------------------------------- release emails

    public function test_release_emails_default_on_and_can_be_turned_off(): void
    {
        $this->assertTrue($this->user->settings->release_emails);

        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'dashboard', 'accounts_enabled' => '1',
            'cash_flow_terms' => 'cash_in_out', 'release_emails' => '0',
        ])->assertRedirect('/settings/general');

        $this->assertFalse($this->user->fresh()->settings->release_emails);
    }

    /**
     * The `sometimes` rule: this key arrived after the endpoint did, so a caller
     * that omits it must leave the stored value alone rather than reset it.
     */
    public function test_omitting_release_emails_preserves_what_is_stored(): void
    {
        UserSetting::query()->forceCreate(['user_id' => $this->user->id, 'release_emails' => false]);

        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'budget', 'accounts_enabled' => '1', 'cash_flow_terms' => 'cash_in_out',
        ])->assertRedirect('/settings/general');

        $this->assertFalse($this->user->fresh()->settings->release_emails);
    }

    // ---------------------------------------------------------------- landing page

    public function test_landing_page_preference_drives_the_root_route(): void
    {
        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'budget',
            'accounts_enabled' => '1', 'cash_flow_terms' => 'cash_in_out',
        ])->assertRedirect('/settings/general');

        $this->assertSame('budget', UserSetting::first()->landing_page);
        $this->get('/')->assertRedirect(route('budget.index'));
    }

    public function test_login_lands_on_the_chosen_page(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);
        UserSetting::forceCreate(['user_id' => $user->id, 'landing_page' => 'tracking']);

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/');

        $this->get('/')->assertRedirect(route('tracking.index'));
    }

    public function test_unknown_landing_page_falls_back_to_the_dashboard(): void
    {
        UserSetting::forceCreate(['user_id' => $this->user->id, 'landing_page' => 'a-page-that-was-removed']);

        $this->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_landing_page_must_be_one_of_the_offered_pages(): void
    {
        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'not-a-page',
            'accounts_enabled' => '1', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasErrors('landing_page');
    }

    // ------------------------------------------------------------- accounts toggle

    public function test_disabling_accounts_hides_the_ledger(): void
    {
        $account = Account::factory()->for($this->user)->create();

        $this->disableAccounts();

        $this->get('/accounts')->assertNotFound();
        $this->get("/accounts/{$account->id}/ledger")->assertNotFound();
        $this->get("/accounts/{$account->id}/import")->assertNotFound();
        $this->get('/dashboard')->assertOk()->assertDontSee('Manage Accounts');
    }

    public function test_disabling_accounts_deletes_nothing(): void
    {
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->create();

        $this->disableAccounts();

        $this->assertDatabaseCount('accounts', 1);
        $this->assertDatabaseCount('transactions', 1);

        // ...and the ledger comes straight back.
        $this->put('/settings/general', ['landing_page' => 'dashboard', 'accounts_enabled' => '1', 'cash_flow_terms' => 'cash_in_out']);
        $this->get('/accounts')->assertOk();
    }

    public function test_account_widgets_are_hidden_but_their_rows_survive(): void
    {
        $account = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking']);
        DashboardWidget::create(['type' => 'account-spotlight', 'settings' => ['account_id' => $account->id], 'sort_order' => 0]);
        DashboardWidget::create(['type' => 'monthly-cash-flow', 'sort_order' => 1]);
        DashboardWidget::create(['type' => 'net-worth', 'sort_order' => 2]);

        $this->disableAccounts();

        $this->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Everyday Checking')
            ->assertDontSee('Monthly Cash Flow')
            ->assertSee('Net Worth');

        $this->assertDatabaseCount('dashboard_widgets', 3);
    }

    public function test_an_account_widget_cannot_be_added_while_accounts_are_off(): void
    {
        $this->disableAccounts();

        $this->postJson('/dashboard/widgets', ['type' => 'monthly-cash-flow'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    public function test_ledger_ghosts_disappear_from_the_tracking_worksheet(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->create([
            'category_id' => $category->id,
            'date' => now()->startOfYear()->toDateString(),
            'amount' => -125.50,
        ]);

        $year = now()->year;
        $this->get("/tracking/{$year}")->assertOk()->assertSee('125.50', false);

        $this->disableAccounts();

        $this->get("/tracking/{$year}")->assertOk()->assertDontSee('125.50', false);
    }

    public function test_savings_goals_cannot_be_relinked_to_a_hidden_account(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $this->disableAccounts();

        $this->from('/savings-goals')->post('/savings-goals', [
            'name' => 'Vacation',
            'target_amount' => '5000',
            'target_date' => now()->addYear()->toDateString(),
            'current_amount' => '100',
            'account_ids' => [$account->id],
        ])->assertSessionHasErrors('account_ids');
    }

    public function test_debts_cannot_be_linked_to_a_hidden_account(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $this->disableAccounts();

        $this->from('/debt-advisor/debts')->post('/debts', [
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            'account_id' => $account->id,
        ])->assertSessionHasErrors('account_id');
    }

    public function test_insurance_items_cannot_be_linked_to_a_hidden_account(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)->create();
        $this->disableAccounts();

        $this->postJson("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Credit card',
            'kind' => InsuranceLineItemKind::Liability->value,
            'base_amount' => '0',
            'growth_pct' => '0',
            'linked_type' => InsuranceLineItemLink::Account->value,
            'linked_id' => $account->id,
        ])->assertStatus(422)->assertJsonValidationErrors('linked_type');
    }

    // ------------------------------------------------------------- releasing links

    public function test_disabling_is_refused_while_an_account_link_exists(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $goal = SavingsGoal::factory()->for($this->user)->create(['current_amount' => 0]);
        $goal->accounts()->attach($account);

        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasErrors('accounts_enabled');

        $this->assertTrue($this->user->fresh()->settings->accounts_enabled);
        $this->assertSame(1, $goal->accounts()->count());
    }

    public function test_confirmed_release_freezes_a_goal_at_its_linked_balance(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 400]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => 350]);

        $goal = SavingsGoal::factory()->for($this->user)->create(['current_amount' => 0]);
        $goal->accounts()->attach($account);

        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
            'release_links' => '1',
        ])->assertRedirect('/settings/general');

        $this->assertFalse($this->user->fresh()->settings->accounts_enabled);
        $this->assertSame(0, $goal->accounts()->count());
        $this->assertEquals(750.00, $goal->refresh()->current_amount);
    }

    public function test_disabling_is_refused_while_a_debt_account_link_exists(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $debt = DebtAccount::factory()->for($this->user)->create(['account_id' => $account->id]);

        $this->from('/settings/general')->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasErrors('accounts_enabled');

        $this->assertTrue($this->user->fresh()->settings->accounts_enabled);
        $this->assertNotNull($debt->refresh()->account_id);
    }

    public function test_confirmed_release_freezes_a_debt_at_its_linked_balance(): void
    {
        // Owed on a card is the negative side of the ledger balance.
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -1234.56]);

        $debt = DebtAccount::factory()->for($this->user)->create([
            'account_id' => $account->id, 'balance' => 0,
        ]);

        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
            'release_links' => '1',
        ])->assertRedirect('/settings/general');

        $this->assertFalse($this->user->fresh()->settings->accounts_enabled);
        $debt->refresh();
        $this->assertNull($debt->account_id);
        $this->assertSame('1234.56', $debt->balance);
    }

    /**
     * The one release that drops rather than freezes. A frozen balance is still
     * a true statement about a moment; a frozen charge forecast is a claim
     * about the future drawn from a ledger the user can no longer see, correct
     * or check — and it would go on lengthening every payoff date in the app
     * with nothing on screen to explain why.
     */
    public function test_confirmed_release_drops_a_debts_charge_forecast(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -800]);

        $debt = DebtAccount::factory()->for($this->user)->create([
            'account_id' => $account->id,
            'balance' => 0,
            'monthly_charge' => 275,
            'charge_derivation' => ['basis' => 550, 'pct' => 50, 'stat' => 'median'],
        ]);

        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
            'release_links' => '1',
        ])->assertRedirect('/settings/general');

        $debt->refresh();
        $this->assertNull($debt->account_id);
        $this->assertSame('800.00', $debt->balance);
        $this->assertNull($debt->monthly_charge);
        $this->assertNull($debt->charge_derivation);
    }

    public function test_confirmed_release_converts_an_insurance_link_to_a_plain_amount(): void
    {
        // Owed on a card is the negative side of the ledger balance.
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -1200]);

        $scenario = InsuranceScenario::factory()->for($this->user)->create();
        $item = InsuranceLineItem::factory()->for($this->user)->create([
            'scenario_id' => $scenario->id,
            'kind' => InsuranceLineItemKind::Liability,
            'base_amount' => 0,
            'linked_type' => InsuranceLineItemLink::Account,
            'linked_id' => $account->id,
        ]);

        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
            'release_links' => '1',
        ])->assertRedirect('/settings/general');

        $item->refresh();
        $this->assertNull($item->linked_type);
        $this->assertNull($item->linked_id);
        $this->assertEquals(1200.00, $item->base_amount);
    }

    public function test_release_freezes_each_link_at_the_side_of_the_balance_it_reads(): void
    {
        // Two rows on two accounts, one of each direction. The releaser reads
        // the same InsuranceLineItem::accountValue() the projector does, so
        // whatever was on screen a moment earlier is what gets frozen.
        $card = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($this->user)->for($card)->create(['amount' => -1200]);

        $savings = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($this->user)->for($savings)->create(['amount' => 8400]);

        $scenario = InsuranceScenario::factory()->for($this->user)->create();
        $owed = InsuranceLineItem::factory()->for($this->user)->create([
            'scenario_id' => $scenario->id,
            'kind' => InsuranceLineItemKind::Liability,
            'base_amount' => 0,
            'linked_type' => InsuranceLineItemLink::Account,
            'linked_id' => $card->id,
        ]);
        $held = InsuranceLineItem::factory()->for($this->user)->create([
            'scenario_id' => $scenario->id,
            'kind' => InsuranceLineItemKind::Asset,
            'base_amount' => 0,
            'linked_type' => InsuranceLineItemLink::Account,
            'linked_id' => $savings->id,
        ]);

        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
            'release_links' => '1',
        ])->assertRedirect('/settings/general');

        $this->assertEquals(1200.00, $owed->refresh()->base_amount);
        $this->assertEquals(8400.00, $held->refresh()->base_amount);
        $this->assertNull($owed->linked_type);
        $this->assertNull($held->linked_type);
    }

    // ------------------------------------------------------------------ appearance

    public function test_colour_mode_and_density_persist_and_render(): void
    {
        $this->from('/settings/appearance')->put('/settings/appearance', [
            'theme' => 'dark',
            'density' => 'compact',
        ])->assertRedirect('/settings/appearance');

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('data-density="compact"', false)
            ->assertSee('"dark"', false);
    }

    /** The navbar toggle posts here and expects the saved value back, not a redirect. */
    public function test_the_navbar_toggle_saves_over_ajax(): void
    {
        $this->putJson('/settings/appearance', ['theme' => 'light'])
            ->assertOk()
            ->assertJson(['theme' => 'light']);

        $this->assertSame('light', UserSetting::first()->theme->value);
    }

    public function test_category_sort_saves_and_defaults_to_grouped(): void
    {
        $this->get('/settings/appearance')
            ->assertOk()
            ->assertSee('id="category_sort_grouped"', false);

        $this->putJson('/settings/appearance', ['theme' => 'system', 'category_sort' => 'alphabetical'])
            ->assertOk()
            ->assertJson(['category_sort' => 'alphabetical']);
        $this->assertSame('alphabetical', UserSetting::first()->category_sort->value);

        // The navbar toggle posts theme alone and must not reset the sort.
        $this->putJson('/settings/appearance', ['theme' => 'dark'])->assertOk();
        $this->assertSame('alphabetical', UserSetting::first()->category_sort->value);

        $this->putJson('/settings/appearance', ['theme' => 'dark', 'category_sort' => 'random'])
            ->assertJsonValidationErrors('category_sort');
    }

    public function test_colour_mode_must_be_a_known_value(): void
    {
        $this->from('/settings/appearance')->put('/settings/appearance', ['theme' => 'neon'])
            ->assertSessionHasErrors('theme');
    }

    // ---------------------------------------------------------- view preferences

    /** Every per-view toggle posts to one endpoint and expects the saved value back, not a redirect. */
    public function test_view_preference_saves_over_ajax(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.show_prev_year', 'value' => true])
            ->assertOk()
            ->assertJson(['key' => 'budget.show_prev_year', 'value' => true]);

        $this->assertSame(['budget.show_prev_year' => true], UserSetting::first()->view_preferences);
    }

    /**
     * The Budget Planner's amount dropdown had its own column and endpoint until
     * 2026-08-08; it is a view preference like any other now.
     */
    public function test_view_preference_saves_an_enum_valued_key(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.amount_display', 'value' => 'monthly'])
            ->assertOk()
            ->assertJson(['key' => 'budget.amount_display', 'value' => 'monthly']);

        $this->assertSame(BudgetAmountDisplay::Monthly, CurrentUser::budgetAmountDisplay());
    }

    /**
     * A second key must not overwrite the first — the blob is merged, not replaced.
     *
     * Sorted before comparing, because MySQL's native JSON type stores an object as
     * a sorted key map and hands the keys back shortest-first rather than in insert
     * order, while SQLite keeps the text verbatim. Nothing reads this blob
     * positionally — ViewPreference::get() is a keyed lookup and all() orders by
     * KEYS — so the order is genuinely not part of the contract. Values still go
     * through assertSame, which is the half that matters: a JSON round trip turning
     * false into "false" is exactly the drift this test exists to catch.
     */
    public function test_view_preference_keeps_the_keys_already_stored(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.show_prev_year', 'value' => true])->assertOk();
        $this->putJson('/settings/view-preference', ['key' => 'budget.show_groups', 'value' => false])->assertOk();

        $stored = UserSetting::first()->view_preferences;
        ksort($stored);

        $this->assertSame(
            ['budget.show_groups' => false, 'budget.show_prev_year' => true],
            $stored,
        );
    }

    public function test_view_preference_rejects_an_unknown_key(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.show_unicorns', 'value' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('key');
    }

    /** The key decides the value's rule: an enum key takes its cases, not a boolean. */
    public function test_view_preference_rejects_a_value_the_key_does_not_allow(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.amount_display', 'value' => 'weekly'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        $this->putJson('/settings/view-preference', ['key' => 'budget.show_groups', 'value' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');
    }

    /** Switching a toggle off is a value, not a missing field — `required` passes false. */
    public function test_view_preference_stores_false(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'budget.show_groups', 'value' => false])
            ->assertOk()
            ->assertJson(['key' => 'budget.show_groups', 'value' => false]);

        $this->assertFalse(ViewPreference::get('budget.show_groups'));
    }

    private function disableAccounts(): void
    {
        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasNoErrors();
    }
}
