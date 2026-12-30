<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtAdvisorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_empty_state_prompts_for_debts(): void
    {
        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('Debt Advisor')
            ->assertSee('No debts entered')
            // Snowball is gone and no screen asks for a strategy, so the
            // promise is the Plans tab's comparison, not a strategy picker.
            ->assertSee('compare plans')
            ->assertDontSee('compare strategies');
    }

    /**
     * A targeted debt holds a balance when the run ends, so its last month is
     * when the targets were met, not when anything was cleared. The Overview
     * used to call it "Debt-free"; it now says what it is and what is still owed.
     */
    public function test_a_held_balance_is_reported_as_targets_met_not_debt_free(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 5000, 'apr_pct' => 6, 'minimum_payment' => 250,
            'balance_target' => 2000,
        ]);

        $page = $this->get('/debt-advisor')->assertOk()
            ->assertSee('Targets met')
            ->assertDontSee('<div class="text-muted small">Debt-free</div>', false);
        $this->assertMatchesRegularExpression('/\$2,000\.00\s+still owed/', $page->getContent());

        $this->get('/debt-advisor/plans')->assertOk()->assertSee('targets met');
    }

    public function test_an_untargeted_course_is_still_called_debt_free(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);

        $this->get('/debt-advisor')->assertOk()
            ->assertSee('Debt-free')
            ->assertDontSee('Targets met')
            ->assertDontSee('still owed');
    }

    public function test_the_debt_list_headings_sort_on_click(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 19.5, 'minimum_payment' => 90,
        ]);

        // Sorting is client-side (resources/js/sortable-table.js): the page's job is
        // to mark the table and give each figure a numeric key to sort on.
        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('<table class="table table-hover mb-0" id="debtsTable" data-sortable>', false)
            ->assertSee('data-sort-type="number"', false)
            ->assertSee('data-sort-value="3000.00"', false)
            ->assertSee('data-sort-value="19.5"', false)
            ->assertSee('data-sort-value="90.00"', false);
    }

    public function test_page_compares_strategies_with_extra_payment(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        DebtPlanSetting::create(['extra_payment' => 100]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('Visa')
            ->assertSee('Car Loan')
            // The foot of the page instructs rather than offering a choice: the
            // order is named, and the two strategies survive only as the reason
            // for it. See the strategy rule in docs/debt-rules.md.
            ->assertSee('How to pay these off')
            ->assertSee('Your payoff order')
            ->assertSee('highest rate first')
            ->assertSee('smallest balance first')
            ->assertSee('Why this order:')
            ->assertSee('Debt-free:');
    }

    public function test_never_pays_off_warning_renders(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 10000, 'apr_pct' => 30, 'minimum_payment' => 10,
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('outpace the interest')
            // The balance is still stated when the course never converges, but
            // there is no payoff order to point at: "Fix this" is the next step.
            ->assertSee('data-total-owed', false)
            ->assertSee('$10,000.00')
            ->assertDontSee('data-next-step', false);
    }

    public function test_the_overview_states_what_is_owed_and_names_the_top_of_the_payoff_order(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtPlanSetting::create(['extra_payment' => 100]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('Total owed')
            ->assertSee('$11,000.00')
            ->assertSee('across 2 debts')
            // Highest rate first, whatever order the debts were entered in, and
            // a pointer to the Debts tab's advice rather than a copy of it.
            ->assertSeeInOrder(['data-next-step', 'Visa', 'Car Loan', '#payoff-plan'], false)
            ->assertDontSee('smallest balance first');
    }

    /** The car finishes first on minimums alone; the extra still goes to the card. */
    public function test_the_next_step_names_where_the_extra_goes_not_what_finishes_first(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 7400, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 2600, 'apr_pct' => 22, 'minimum_payment' => 90,
        ]);
        DebtPlanSetting::create(['extra_payment' => 0]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSeeInOrder(['data-next-step', 'Visa', 'Car Loan', '#payoff-plan'], false);
    }

    /**
     * The Debts tab's card says "put everything left over against whichever is
     * top of this list", so the list is in the order the extra goes, not the
     * order the debts clear: the car loan finishes first on its own $250
     * minimum, and still sits second, under the card the extra is going to.
     * Snowball (smallest balance first) puts the card first here as well.
     */
    public function test_the_debts_tab_lists_debts_in_the_order_the_extra_goes(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 7400, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 2600, 'apr_pct' => 22, 'minimum_payment' => 90,
        ]);
        DebtPlanSetting::create(['extra_payment' => 0]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('whichever is top of this list')
            ->assertSeeInOrder([
                'data-payoff-order', 'Visa — pay', 'Car Loan — pay',
                'data-payoff-order', 'Visa — pay', 'Car Loan — pay',
            ], false)
            ->assertSee('into the highest one on the list that is still open')
            ->assertDontSee('into the next one on the list');
    }

    public function test_a_single_debt_gets_no_payoff_order_line(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('across 1 debt')
            ->assertDontSee('data-next-step', false);
    }

    public function test_debt_crud(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 2000, 'apr_pct' => 19.99, 'minimum_payment' => 60,
        ])->assertRedirect('/debt-advisor/debts');

        $debt = DebtAccount::firstOrFail();
        $this->assertSame($this->user->id, $debt->user_id);

        $this->put("/debts/{$debt->id}", [
            'name' => 'Visa', 'balance' => 1500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
        ])->assertRedirect('/debt-advisor/debts');
        $this->assertSame('1500.00', $debt->refresh()->balance);

        $this->delete("/debts/{$debt->id}")->assertRedirect('/debt-advisor/debts');
        $this->assertSame(0, DebtAccount::count());
    }

    /**
     * The Debts tab and the payoff order both list debts by name alone, so a
     * duplicate would be indistinguishable there. Refused on save rather than
     * left for the user to lose track of which one is which.
     */
    public function test_a_debt_name_must_be_unique_per_user(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Visa']);

        $this->from('/debt-advisor/debts')
            ->post('/debts', [
                'name' => 'Visa', 'balance' => 500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            ])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, DebtAccount::count());

        // A different user's debt of the same name is no collision at all.
        DebtAccount::factory()->create(['name' => 'Visa']);

        // And editing a debt to keep its own name is not a collision with itself.
        $debt = DebtAccount::where('user_id', $this->user->id)->firstOrFail();
        $this->put("/debts/{$debt->id}", [
            'name' => 'Visa', 'balance' => 400, 'apr_pct' => 19.99, 'minimum_payment' => 60,
        ])->assertRedirect('/debt-advisor/debts');
    }

    public function test_linking_an_account_derives_the_balance_from_it(): void
    {
        // Owed on a card is the negative side of the ledger balance.
        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => 0,
        ]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -1234.56]);

        // Whatever balance is posted alongside a link is ignored — the server
        // is the trust boundary, not the modal's locked field.
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 1, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            'account_id' => $account->id,
        ])->assertRedirect('/debt-advisor/debts');

        $debt = DebtAccount::firstOrFail();
        $this->assertSame($account->id, $debt->account_id);
        $this->assertSame('1234.56', $debt->balance);
    }

    public function test_an_account_already_linked_to_another_debt_is_refused(): void
    {
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        DebtAccount::factory()->for($this->user)->create(['account_id' => $account->id]);

        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            'account_id' => $account->id,
        ])->assertSessionHasErrors('account_id');
    }

    /**
     * Pressing Save is a confirmation even when nothing moved, and
     * DebtBalancesStaleRule reads `updated_at` as "when did anybody last vouch
     * for these figures". Eloquent skips the write for a clean model, so the
     * controller asks explicitly — the same deliberate touch
     * SavingsGoalController has had since the revisit nudge shipped.
     */
    public function test_a_no_op_save_still_counts_as_a_review(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'balance' => 4000, 'apr_pct' => 11, 'minimum_payment' => 120,
        ]);

        $debt->newQuery()->whereKey($debt->id)
            ->update(['updated_at' => Carbon::now()->subMonths(9)]);
        $was = $debt->fresh()->updated_at;

        $this->put("/debts/{$debt->id}", [
            'name' => $debt->name, 'balance' => '4000', 'apr_pct' => '11',
            'minimum_payment' => '120',
        ])->assertRedirect('/debt-advisor/debts');

        $this->assertTrue($debt->fresh()->updated_at->greaterThan($was));
    }

    public function test_an_account_stays_linked_to_the_same_debt_on_update(): void
    {
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'account_id' => $account->id, 'balance' => 500,
        ]);

        $this->put("/debts/{$debt->id}", [
            'name' => $debt->name, 'balance' => 1, 'apr_pct' => $debt->apr_pct,
            'minimum_payment' => $debt->minimum_payment, 'account_id' => $account->id,
        ])->assertRedirect('/debt-advisor/debts');

        $this->assertSame($account->id, $debt->refresh()->account_id);
    }

    public function test_account_id_is_prohibited_with_accounts_disabled(): void
    {
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasNoErrors();

        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            'account_id' => $account->id,
        ])->assertSessionHasErrors('account_id');
    }

    public function test_promo_and_plan_fields_persist_and_clear(): void
    {
        $this->post('/debts', [
            'name' => 'Transfer Card', 'balance' => 6000, 'apr_pct' => 26.99, 'minimum_payment' => 60,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(9)->toDateString(),
            'balance_target' => 500, 'pay_by_date' => now()->addMonths(9)->toDateString(),
        ])->assertRedirect('/debt-advisor/debts');

        $debt = DebtAccount::firstOrFail();
        $this->assertSame('0.0000', $debt->promo_apr_pct);
        $this->assertSame('500.00', $debt->balance_target);
        $this->assertNotNull($debt->promo_ends_on);
        $this->assertNotNull($debt->pay_by_date);

        // Clearing sends the fields back empty, as the form does
        $this->put("/debts/{$debt->id}", [
            'name' => 'Transfer Card', 'balance' => 6000, 'apr_pct' => 26.99, 'minimum_payment' => 60,
            'promo_apr_pct' => '', 'promo_ends_on' => '', 'balance_target' => '', 'pay_by_date' => '',
        ])->assertRedirect('/debt-advisor/debts');

        $debt->refresh();
        $this->assertNull($debt->promo_apr_pct);
        $this->assertNull($debt->promo_ends_on);
        $this->assertNull($debt->balance_target);
        $this->assertNull($debt->pay_by_date);
    }

    public function test_promo_requires_both_rate_and_end_date(): void
    {
        $base = ['name' => 'Visa', 'balance' => 2000, 'apr_pct' => 20, 'minimum_payment' => 60];

        $this->post('/debts', $base + ['promo_apr_pct' => 5])
            ->assertSessionHasErrors('promo_ends_on');
        $this->post('/debts', $base + ['promo_ends_on' => now()->addMonth()->toDateString()])
            ->assertSessionHasErrors('promo_apr_pct');
    }

    public function test_balance_target_must_be_below_balance(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 2000, 'apr_pct' => 20, 'minimum_payment' => 60,
            'balance_target' => 2000,
        ])->assertSessionHasErrors('balance_target');
    }

    public function test_minimum_payment_cannot_exceed_the_balance(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 100, 'apr_pct' => 20, 'minimum_payment' => 150,
        ])->assertSessionHasErrors('minimum_payment');
        $this->assertSame(0, DebtAccount::count());
    }

    /**
     * A cleared debt is frozen at $0 with its old minimum left in place on
     * purpose (the debt plans rule's cleared-debt clamp) — the new bound above must not block a
     * no-op re-save of one, or every edit of a paid-off debt's name would
     * start failing.
     */
    public function test_a_cleared_debts_stale_minimum_still_saves(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'balance' => 0, 'minimum_payment' => 60,
        ]);

        $this->put("/debts/{$debt->id}", [
            'name' => 'Renamed', 'balance' => 0, 'apr_pct' => $debt->apr_pct,
            'minimum_payment' => $debt->minimum_payment,
        ])->assertRedirect('/debt-advisor/debts');

        $this->assertSame('Renamed', $debt->refresh()->name);
    }

    public function test_pay_by_date_must_be_in_the_future(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 2000, 'apr_pct' => 20, 'minimum_payment' => 60,
            'pay_by_date' => now()->subDay()->toDateString(),
        ])->assertSessionHasErrors('pay_by_date');
    }

    public function test_page_shows_payments_and_monthly_commitment(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
            'pay_by_date' => now()->addYear()->toDateString(),
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('required for pay-by dates');
    }

    public function test_expired_promo_is_flagged_in_debt_list(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Old Promo Card', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
            'promo_apr_pct' => 1.99, 'promo_ends_on' => now()->subMonth()->toDateString(),
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('1.99% promo')
            ->assertSee('expired');
    }

    public function test_the_budget_reconciliation_names_the_surplus(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            // $7,200/yr is $600/mo; one $150 minimum leaves $450
            ->assertSee('Budgeted for debt')
            ->assertSee('$450.00')
            ->assertSee('available as extra');
    }

    public function test_a_budget_equal_to_the_minimums_is_not_a_shortfall(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 1800,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('That covers them exactly.')
            ->assertDontSee('/mo short')
            ->assertDontSee('actually been paying');
    }

    public function test_the_reconciliation_is_absent_without_a_linked_category(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 150,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertDontSee('Budgeted for debt');
    }

    public function test_the_reconciliation_breaks_one_line_down_by_debt(): void
    {
        // One "Credit Cards" line paying three cards is where the totals stop
        // explaining themselves — the surplus moves as debts are tagged and no
        // row says which line moved. These are the rows that say it.
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);

        foreach ([['Visa', 150], ['Amex', 60], ['Store', 90]] as [$name, $minimum]) {
            DebtAccount::factory()->for($this->user)->create([
                'name' => $name, 'balance' => 3000, 'apr_pct' => 20,
                'minimum_payment' => $minimum, 'category_id' => $category->id,
            ]);
        }

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('Visa, Amex, Store')
            ->assertSee('$300.00')   // the line's minimums, counted once
            ->assertSee('$600.00');  // and its budget, likewise
    }

    public function test_a_line_budgeted_under_its_minimums_says_so_rather_than_going_quiet(): void
    {
        // The other side of the surplus's max(0, ...). "No room left" and "does
        // not cover the minimums" used to render identically, and stacking
        // debts on one line is how a user reaches the second.
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 3600, // $300/mo
        ]);

        foreach ([['Visa', 250], ['Amex', 200]] as [$name, $minimum]) {
            DebtAccount::factory()->for($this->user)->create([
                'name' => $name, 'balance' => 3000, 'apr_pct' => 20,
                'minimum_payment' => $minimum, 'category_id' => $category->id,
            ]);
        }

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('$150.00')
            ->assertSee('/mo short')
            ->assertDontSee('available as extra');

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('budgeted below their minimums');
    }

    public function test_a_linked_category_with_no_budget_reads_as_absent_not_as_zero(): void
    {
        // The reconciler answers as soon as a debt names a category, budget row
        // or not — so this card used to say "your budget does not cover more
        // than the minimums" about a budget that does not exist.
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('no '.now()->year.' budget')
            ->assertDontSee('available as extra');
    }

    /**
     * The Debts tab button posts monthly_pool now, not extra_payment (retired
     * 2026-08-20) — the whole budgeted amount, floored at committed_total.
     */
    public function test_the_reconciliation_button_commits_the_whole_budget_as_the_monthly_amount(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertDontSee('extra payment')
            ->assertSee('name="monthly_pool" value="600"', false);

        $this->put('/debt-advisor/settings', ['monthly_pool' => 600, 'rollover' => 1])
            ->assertRedirect('/debt-advisor');
        $this->assertDatabaseHas('debt_plan_settings', [
            'user_id' => $this->user->id, 'monthly_pool' => 600,
        ]);

        // And having taken the advice, the card stops giving it. Asking for an
        // action already taken is what got this button commented out for a
        // release; the state line stays, because that is the half that answers
        // "so what is it set to now".
        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertDontSee('Raise it to your')
            ->assertSee('Your current course puts')
            ->assertSee('That is what you budget for them.');
    }

    /**
     * The state line renders whether or not there is a button, and this is the
     * case that makes it load-bearing: DebtBudgetSurplusRule's CTA lands here,
     * and it approximates the payment floor with the linked minimums because a
     * guidance rule cannot afford to run the projector. The two can therefore
     * disagree at the margin, and a reader who follows the nudge must not land
     * on a card with nothing on it.
     */
    public function test_the_card_always_names_what_the_current_course_spends(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);
        DebtPlanSetting::create(['monthly_pool' => 610, 'rollover' => true]);

        // $10 inside MIN_MEANINGFUL_SURPLUS of the $600 budget: no gap worth
        // acting on, and no button, but the figure is still on screen.
        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('Your current course puts')
            ->assertSee('$610.00')
            ->assertDontSee('Raise it to your');
    }

    public function test_a_course_above_its_budget_says_where_the_difference_comes_from(): void
    {
        // Never a button in this direction: lowering a figure the user typed on
        // purpose to one this page derived is the destructive case.
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);
        DebtPlanSetting::create(['monthly_pool' => 850, 'rollover' => true]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('$850.00')
            ->assertSee('more than you budget')
            ->assertSee('income you have not budgeted anywhere')
            ->assertDontSee('Raise it to your');
    }

    /**
     * The card used to stop at the debt-budget tier while the Overview's chart
     * banded the same budget all the way to fundedCeiling() — "$450.00/mo is
     * available as extra" one tab away from "Uses unallocated income" reaching
     * several thousand. Both read $capacity now, so they cannot disagree.
     */
    public function test_the_surplus_names_the_unallocated_reach_the_chart_bands_to(): void
    {
        $income = Category::factory()->for($this->user)->create([
            'name' => 'Salary', 'cash_flow' => CashFlow::Income,
        ]);
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 60000, // $5,000/mo
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('available as extra')
            ->assertSee('is not budgeted anywhere')
            // $5,000 income less the $600 debt line is $4,400 unallocated, and
            // the ceiling is that plus the whole $600 debt budget.
            ->assertSee('$4,400.00')
            ->assertSee('$5,000.00');
    }

    /**
     * "The difference is already coming out of income you have not budgeted
     * anywhere" was asserted unconditionally. On an over-budgeted year there is
     * no such income, and PaymentCapacityService has already netted the
     * shortfall out of `unallocated`, so the remaining figure is exactly the
     * answer this sentence never asked for.
     */
    public function test_a_shortfall_does_not_claim_unbudgeted_income_that_is_not_there(): void
    {
        $income = Category::factory()->for($this->user)->create([
            'name' => 'Salary', 'cash_flow' => CashFlow::Income,
        ]);
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);

        // $2,000/mo in, $2,400/mo out before the debts: the year is already
        // over-budgeted, so nothing is spare to absorb the shortfall.
        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 24000,
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $rent->id, 'year' => now()->year, 'amount' => 25200,
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 3600, // $300/mo
        ]);

        foreach ([['Visa', 250], ['Amex', 200]] as [$name, $minimum]) {
            DebtAccount::factory()->for($this->user)->create([
                'name' => $name, 'balance' => 3000, 'apr_pct' => 20,
                'minimum_payment' => $minimum, 'category_id' => $category->id,
            ]);
        }

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('/mo short')
            ->assertSee('no unbudgeted income left to cover it')
            ->assertSee('beyond what your budget can fund')
            ->assertDontSee('which leaves');
    }

    /**
     * Linked-but-unbudgeted is not the same state as linked-with-no-budget, and
     * App\Enums\FundingGap splits them because they need opposite instructions.
     * The card wrote its own copy for both and gave them the same one.
     */
    public function test_a_linked_category_carrying_no_amount_reads_differently_from_no_budget_at_all(): void
    {
        $income = Category::factory()->for($this->user)->create([
            'name' => 'Salary', 'cash_flow' => CashFlow::Income,
        ]);
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);

        // The year *is* budgeted — just not this category.
        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 60000,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('carries no '.now()->year.' amount')
            ->assertSee('Budget for that category')
            ->assertDontSee('available as extra');
    }

    public function test_the_overview_alerts_when_the_debt_budget_does_not_cover_interest(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 1200, // $100/mo
        ]);
        // $10,000 at 24% APR accrues ~$200/mo — double the linked budget
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 10000, 'apr_pct' => 24,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee("doesn't cover what they take on", false);
    }

    public function test_the_overview_is_quiet_when_the_debt_budget_covers_interest(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => 7200, // $600/mo
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertDontSee('cover what they take on');
    }

    public function test_foreign_debt_not_accessible(): void
    {
        $foreign = DebtAccount::factory()->create();

        $this->delete("/debts/{$foreign->id}")->assertNotFound();
    }

    public function test_promo_relief_alert_renders_when_promo_lowers_pay_by_payment(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Transfer Card', 'balance' => 6000, 'apr_pct' => 26.99, 'minimum_payment' => 60,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(9)->toDateString(),
            'pay_by_date' => now()->addMonths(9)->toDateString(),
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('lowers its required pay-by payment')
            ->assertSee('monthly amount');
    }

    public function test_promo_relief_alert_absent_without_promo(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
            'pay_by_date' => now()->addYear()->toDateString(),
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertDontSee('lowers its required pay-by payment');
    }

    public function test_rollover_toggle_defaults_on_and_persists_when_disabled(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);

        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('Roll finished payments into the next debt')
            ->assertSee('name="rollover"', false)
            ->assertSee('checked', false);
        $this->get('/debt-advisor/debts')->assertOk()->assertSee('its payment rolls');

        $this->put('/debt-advisor/settings', ['rollover' => 0])
            ->assertRedirect('/debt-advisor');

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('its payment leaves');
    }

    public function test_min_apr_threshold_is_respected(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        $settings = DebtPlanSetting::create(['extra_payment' => 100]);

        $unfiltered = $this->get('/debt-advisor/debts')->assertOk();

        $settings->update(['min_cascade_apr' => 10]);
        $filtered = $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('Cascade only to debts at or above')
            ->assertSee('value="10"', false);
        $filtered = $this->get('/debt-advisor/debts')->assertOk();

        // With the 6% loan excluded from cascade, the plan runs longer
        $this->assertNotSame(
            $unfiltered->viewData('strategies')['avalanche']['months'],
            $filtered->viewData('strategies')['avalanche']['months'],
        );
    }

    /**
     * The current course is read *and* steered in one place. It used to be two:
     * the Overview showed the figures, the Plans tab carried the form that
     * moves them, and updateSettings redirected to the Overview anyway. Plans
     * keeps a one-line summary and a link, not a second copy of the card.
     */
    public function test_the_course_settings_live_on_the_overview_and_not_on_plans(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('id="planSettingsForm"', false)
            ->assertSee('Monthly amount for debt')
            ->assertSee('Roll finished payments into the next debt');

        // Asserted on the course form's own ids, not on its labels: a *plan*
        // carries a monthly amount and a rollover switch of its own, and that
        // modal rightly stays on this tab.
        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertDontSee('id="planSettingsForm"', false)
            ->assertDontSee('id="coursePool"', false)
            // The yardstick survives as a sentence pointing at the Overview.
            ->assertSee('Current course:')
            ->assertSee('change it on the Overview');
    }

    public function test_settings_persist_and_apr_gate_is_inert_without_rollover(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);

        $this->put('/debt-advisor/settings', [
            'monthly_pool' => '$500.00', 'rollover' => 1, 'min_cascade_apr' => 10,
        ])->assertRedirect('/debt-advisor');
        $this->assertDatabaseHas('debt_plan_settings', [
            'user_id' => $this->user->id, 'monthly_pool' => 500, 'rollover' => true, 'min_cascade_apr' => 10,
        ]);

        // The form disables (omits) min_cascade_apr while rollover is off:
        // the stored gate survives for when rollover comes back on
        $this->put('/debt-advisor/settings', ['monthly_pool' => 500, 'rollover' => 0])
            ->assertRedirect('/debt-advisor');
        $this->assertDatabaseHas('debt_plan_settings', [
            'user_id' => $this->user->id, 'rollover' => false, 'min_cascade_apr' => 10,
        ]);

        // While rollover is off the gate is inert (passed as 0) and the input
        // renders disabled, so the plan matches a plain min_cascade_apr = 0 run
        $this->get('/debt-advisor/plans')
            ->assertOk()
            ->assertSee('name="min_cascade_apr"', false)
            ->assertSee('disabled', false);
        $response = $this->get('/debt-advisor/debts')->assertOk();
        $this->assertSame(1, DebtPlanSetting::count());

        $expected = app(DebtPayoffCalculator::class)
            ->compare(DebtAccount::forUser()->orderByDesc('apr_pct')->get(), 150, rollover: false);
        $this->assertSame(
            $expected['avalanche']['months'],
            $response->viewData('strategies')['avalanche']['months'],
        );
    }

    public function test_payment_detail_renders_collapsed_with_monthly_schedule(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 8000, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);

        $response = $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('Show payment detail')
            ->assertSee('class="collapse mb-4" id="paymentDetail"', false)
            ->assertSee('Your payoff order monthly payments')
            ->assertSee('The alternative monthly payments');

        $schedule = $response->viewData('strategies')['avalanche']['schedule'];
        $this->assertSame($response->viewData('strategies')['avalanche']['months'], count($schedule));
    }

    /** A budget that funds a debt line plus some income assigned to nothing. */
    private function budget(DebtAccount $debt, float $debtLine, float $income, float $spending): void
    {
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $cards->id, 'year' => now()->year, 'amount' => $debtLine,
        ]);
        $debt->update(['category_id' => $cards->id]);

        foreach ([['income', $income], ['expense', $spending]] as [$kind, $amount]) {
            $category = Category::factory()->for($this->user)
                ->when($kind === 'income', fn ($f) => $f->income())
                ->create();
            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => now()->year, 'amount' => $amount,
            ]);
        }
    }

    public function test_a_commitment_beyond_the_budget_is_flagged(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);
        // Funds $150 of minimums + $50 of debt-line headroom + $50 unallocated
        $this->budget($debt, debtLine: 2400, income: 30000, spending: 29400);
        DebtPlanSetting::create(['monthly_pool' => 900]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('more than your budget')
            ->assertSee('Over budget');
    }

    /**
     * The persona: a Student Loans line that already pays three unlinked loans.
     * The ceiling stays the conservative $582 (the unlinked-line rule), but the
     * warning has to say that it counted the loans' minimums as paid out of
     * income budgeted to nothing, and that linking them can raise it.
     */
    public function test_the_warning_names_the_minimums_an_unlinked_debt_was_charged(): void
    {
        $loans = Category::factory()->for($this->user)->create(['name' => 'Student Loans']);
        $salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salary']);
        $rest = Category::factory()->for($this->user)->create(['name' => 'Everything else']);
        foreach ([[$loans, 5376], [$salary, 60000], [$rest, 47640]] as [$category, $amount]) {
            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => now()->year, 'amount' => $amount,
            ]);
        }
        foreach ([150, 150, 148] as $i => $minimum) {
            DebtAccount::factory()->for($this->user)->create([
                'name' => 'Loan '.($i + 1), 'balance' => 9000, 'apr_pct' => 6, 'minimum_payment' => $minimum,
            ]);
        }
        DebtPlanSetting::create(['monthly_pool' => 700]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('$118.00')
            ->assertSee('more than your budget')
            ->assertSee('That counts $448.00/mo of minimums on debts not', false)
            ->assertSee('link those debts to it');

        DebtAccount::forUser()->update(['category_id' => $loans->id]);

        // Linked, the line counts and $700 is inside the $1,030 the budget funds.
        $this->get('/debt-advisor')
            ->assertOk()
            ->assertDontSee('more than your budget')
            ->assertDontSee('link those debts to it');
    }

    public function test_no_budget_means_no_affordability_claim(): void
    {
        // The payment-capacity rule's blind() case: with no budget at all, a
        // ceiling built from the minimums alone would announce that every
        // payment above them is unfunded, which is a confident wrong answer
        // from the one feature that exists to stop giving those.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);
        DebtPlanSetting::create(['monthly_pool' => 900]);

        $response = $this->get('/debt-advisor')->assertOk();

        $this->assertTrue($response->viewData('capacity')->blind());
        $response->assertDontSee('more than your budget')
            ->assertDontSee('Over budget')
            // And what it says instead names the *budget* as the first step,
            // not the link. A budget alone already bands this chart out of
            // unallocated income; a link alone bands nothing, and linking is
            // optional besides.
            ->assertSee("There's no ".now()->year.' budget yet')
            ->assertSee('Set up your '.now()->year.' budget')
            ->assertSee('class="alert alert-info small"', escape: false);
    }

    public function test_tagging_a_debt_to_an_unbudgeted_category_makes_no_claim_either(): void
    {
        // The same guarantee, defeated by one click. DebtBudgetReconciler
        // answers as soon as a debt names a category, and its surplus came back
        // a confident $0.00 — enough to make blind() false, so a user with no
        // budget at all who tagged a debt was told every payment above the
        // minimums was unfunded. This feature's failure mode, inverted.
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);
        DebtPlanSetting::create(['monthly_pool' => 900]);

        $response = $this->get('/debt-advisor')->assertOk();

        $this->assertTrue($response->viewData('capacity')->blind());
        $response->assertDontSee('more than your budget')
            ->assertDontSee('Over budget')
            // Both budget alerts read the reconciler directly, which answers as
            // soon as a debt names a category — so an unbudgeted one reports
            // $0.00 budgeted and they used to fire off it. "Even the whole
            // budgeted amount wouldn't stop the balance growing" about $0.00 is
            // the same confident wrong answer blind() exists to stop.
            ->assertDontSee("doesn't cover what they take on")
            ->assertDontSee('budgeted below their minimums')
            // What speaks instead, and it must not tell a reader who has
            // already linked a debt to go and link one. It warns rather than
            // sitting muted: they followed the optional instruction and the
            // required thing is still missing.
            ->assertSee('there is no '.now()->year.' budget for it to draw on')
            ->assertSee('Budget for that category')
            ->assertSee('class="alert alert-warning small"', escape: false);
    }

    public function test_a_budgeted_year_with_no_link_says_so_gently(): void
    {
        // Previously silent. The bands are drawn here — out of unallocated
        // income — so the notice may not claim they are missing, and linking is
        // optional, so it may not read as a fault.
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);
        $this->budget($debt, debtLine: 2400, income: 30000, spending: 29400);
        $debt->update(['category_id' => null]);
        DebtPlanSetting::create(['monthly_pool' => 900]);

        $response = $this->get('/debt-advisor')->assertOk();

        $this->assertFalse($response->viewData('capacity')->blind());
        $response->assertSee('None of your debts name the budget category that pays them')
            ->assertSee('Link a debt to its budget category')
            ->assertSee('class="alert alert-secondary small"', escape: false)
            ->assertDontSee('funding bands are missing');
    }

    public function test_a_linked_but_unbudgeted_category_warns_even_with_a_budget(): void
    {
        // Also previously silent, and the worse half of it: the reader named a
        // line to pay these debts and funded it with nothing, so the bands are
        // paying them out of income budgeted to nothing instead.
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);
        $this->budget($debt, debtLine: 0, income: 30000, spending: 24000);
        DebtPlanSetting::create(['monthly_pool' => 900]);

        $response = $this->get('/debt-advisor')->assertOk();

        $this->assertFalse($response->viewData('capacity')->blind(), 'the bands are drawn here');
        $response->assertSee('carries no '.now()->year.' amount')
            ->assertSee('Budget for that category')
            ->assertSee('class="alert alert-warning small"', escape: false)
            // The bands are on screen; saying they are missing while the reader
            // looks at them is the failure this layer exists to stop.
            ->assertDontSee('funding bands are missing');
    }

    public function test_the_plans_link_sits_on_the_comparison_card(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);

        $html = $this->get('/debt-advisor')->assertOk()->getContent();

        // The button belongs to the card about plans, not to the current
        // course — so it must fall *after* the comparison card's heading.
        $this->assertGreaterThan(
            strpos($html, 'How your plans compare'),
            strpos($html, 'Plans &rarr;'),
        );
    }

    public function test_one_debt_shows_its_payoff_once_with_no_order_to_compare(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);

        $html = $this->get('/debt-advisor/debts')->assertOk()
            ->assertSee('id="payoff-plan"', false)
            ->assertSee('How to pay this off')
            ->assertSee('Debt-free:')
            ->assertSee('Your payoff plan monthly payments')
            ->assertDontSee('The alternative')
            ->assertDontSee('highest rate first')
            ->assertDontSee('Why this order:')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'data-payoff-order'));
        $this->assertSame(1, substr_count($html, 'debt-schedule'));
    }

    public function test_the_debt_picker_offers_expense_lines_and_accepts_no_other(): void
    {
        [$income, $expense, $transfer] = array_map(
            fn (CashFlow $flow) => Category::factory()->for($this->user)->create(['cash_flow' => $flow]),
            [CashFlow::Income, CashFlow::Expense, CashFlow::Transfer],
        );
        $payload = ['balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90];

        $offered = $this->get('/debt-advisor/debts')->assertOk()->viewData('categories')->pluck('id')->all();
        $this->assertSame([$expense->id], $offered);

        foreach ([$income, $transfer] as $i => $line) {
            $this->post('/debts', $payload + ['name' => "Debt {$i}", 'category_id' => $line->id])
                ->assertSessionHasErrors('category_id');
        }
        $this->post('/debts', $payload + ['name' => 'Visa', 'category_id' => $expense->id])->assertSessionHasNoErrors();
    }

    /** A link made before the picker narrowed survives an edit of the debt. */
    public function test_a_transfer_line_a_debt_already_names_stays_offered(): void
    {
        $line = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90, 'category_id' => $line->id,
        ]);

        $this->assertTrue($this->get('/debt-advisor/debts')->viewData('categories')->contains($line));
        $this->put("/debts/{$debt->id}", [
            'name' => 'Visa', 'balance' => 2900, 'apr_pct' => 20, 'minimum_payment' => 90, 'category_id' => $line->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($line->id, $debt->refresh()->category_id);
    }
}
