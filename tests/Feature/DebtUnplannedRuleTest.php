<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\DebtBalancesStaleRule;
use App\Guidance\Rules\DebtUnplannedRule;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Support\InterestCharges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtUnplannedRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 7, 15));
        $this->user = $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rule(): DebtUnplannedRule
    {
        return app(DebtUnplannedRule::class);
    }

    /** A card with ordinary spending and, unless told otherwise, two interest lines. */
    private function card(string $name = 'Visa', array $interest = [-42.10, -41.90], ?User $owner = null): Account
    {
        $owner ??= $this->user;
        $account = Account::factory()->for($owner)->create([
            'name' => $name, 'type' => AccountType::CreditCard, 'starting_balance' => -3000,
        ]);

        Transaction::factory()->for($owner)->for($account)->create([
            'date' => '2026-07-01', 'payee' => 'Grocery Outlet', 'amount' => -120,
        ]);
        foreach ($interest as $i => $amount) {
            Transaction::factory()->for($owner)->for($account)->create([
                'date' => '2026-0'.(5 + $i).'-20', 'payee' => 'INTEREST CHARGE ON PURCHASES', 'amount' => $amount,
            ]);
        }

        return $account;
    }

    private function loanLine(string $name = 'Student Loans', float $budgeted = 3600): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => $budgeted,
        ]);

        return $category;
    }

    public function test_it_is_registered_and_needs_no_ledger(): void
    {
        $this->assertContains('debt-unplanned', app(GuidanceRegistry::class)->keys());
        $this->assertFalse($this->rule()->requiresAccounts());
        $this->assertNull($this->rule()->module());
    }

    public function test_it_is_dormant_with_neither_a_budget_nor_a_ledger(): void
    {
        $this->assertNotNull($this->rule()->dormantReason($this->user));

        Category::factory()->for($this->user)->create();
        $this->assertNull($this->rule()->dormantReason($this->user));
    }

    public function test_interest_on_an_unlinked_card_names_the_card_and_the_total(): void
    {
        $account = $this->card();

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame('You paid $84.00 in interest on Visa in the last three months', $nudge->title);
        $this->assertSame(route('debt-advisor.debts'), $nudge->ctaUrl);
        $this->assertSame(['account:'.$account->id], $nudge->context['records']);
        $this->assertStringNotContainsString('link it', $nudge->body);
    }

    public function test_it_goes_quiet_once_a_debt_is_linked_to_the_card(): void
    {
        $account = $this->card();

        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'account_id' => $account->id, 'balance' => 3000, 'apr_pct' => 24,
        ]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_an_unlinked_debt_turns_the_copy_into_link_it(): void
    {
        $this->card();
        DebtAccount::factory()->for($this->user)->create(['name' => 'Some card', 'balance' => 3000]);

        $this->assertStringContainsString('link it to this account', $this->rule()->evaluate($this->user)->body);
    }

    public function test_a_card_paid_in_full_draws_nothing(): void
    {
        $this->card(interest: []);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_interest_earned_and_old_interest_are_not_evidence(): void
    {
        $savings = Account::factory()->for($this->user)->create(['type' => AccountType::Savings]);
        Transaction::factory()->for($this->user)->for($savings)->create([
            'date' => '2026-07-01', 'payee' => 'INTEREST PAYMENT', 'amount' => 12.50,
        ]);
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        Transaction::factory()->for($this->user)->for($card)->create([
            'date' => '2026-03-20', 'payee' => 'INTEREST CHARGE ON PURCHASES', 'amount' => -60,
        ]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_interest_below_the_floor_is_not_evidence(): void
    {
        $this->card(interest: [-1.50, -2.00]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_row_filed_under_an_interest_category_counts_whatever_its_payee(): void
    {
        $account = $this->card(interest: []);
        $interest = Category::factory()->for($this->user)->create(['name' => 'Credit Card Interest']);
        Transaction::factory()->for($this->user)->for($account)->create([
            'date' => '2026-06-20', 'payee' => 'CHASE', 'amount' => -30, 'category_id' => $interest->id,
        ]);

        $this->assertSame([$account->id => 30.0], app(InterestCharges::class)->byAccount([$account->id], today()->subMonths(3)));
        $this->assertNotNull($this->rule()->evaluate($this->user));
    }

    public function test_several_cards_are_totalled_and_named_largest_first(): void
    {
        $this->card('Store Card', [-10.00]);
        $this->card('Visa', [-50.00, -50.00]);

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertSame('You paid $110.00 in interest across 2 accounts in the last three months', $nudge->title);
        $this->assertStringContainsString('Interest on Visa and Store Card', $nudge->body);
    }

    public function test_another_users_interest_never_leaks_in(): void
    {
        Category::factory()->for($this->user)->create();
        $this->card(owner: User::factory()->create());

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_the_ledger_tier_stands_down_with_accounts_off(): void
    {
        $this->card();
        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->user->refresh();
        $this->signIn($this->user);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    // ---- The loan-line tier ----------------------------------------------

    public function test_a_budgeted_loan_line_with_no_debt_fires_without_a_ledger(): void
    {
        $category = $this->loanLine();
        $this->user->settings->fill(['accounts_enabled' => false])->save();

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertSame('Your budget pays “Student Loans”, but the debt advisor does not know about the loan', $nudge->title);
        $this->assertSame(['category:'.$category->id], $nudge->context['records']);
    }

    public function test_a_tracked_loan_line_counts_too(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Car Payment']);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'month' => 6, 'amount' => 412,
        ]);

        $this->assertNotNull($this->rule()->evaluate($this->user));
    }

    public function test_a_loan_line_linked_to_a_debt_is_quiet(): void
    {
        $category = $this->loanLine();
        DebtAccount::factory()->for($this->user)->create(['category_id' => $category->id, 'balance' => 20000]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_credit_card_payment_line_is_not_evidence(): void
    {
        $this->loanLine('Credit Card Payment');
        $this->loanLine('Credit Cards');

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_loan_line_with_nothing_on_it_this_year_is_quiet(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Student Loans']);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2025, 'amount' => 3600]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_interest_outranks_a_loan_line_so_only_one_is_said(): void
    {
        $this->loanLine();
        $account = $this->card();

        $this->assertSame(['account:'.$account->id], $this->rule()->evaluate($this->user)->context['records']);
    }

    // ---- Re-arming -------------------------------------------------------

    public function test_it_rearms_on_a_new_record_and_never_on_a_moved_total(): void
    {
        $visa = $this->card();
        $answered = $this->rule()->evaluate($this->user)->context;

        Transaction::factory()->for($this->user)->for($visa)->create([
            'date' => '2026-07-10', 'payee' => 'INTEREST CHARGE ON PURCHASES', 'amount' => -45,
        ]);
        $this->assertFalse($this->rule()->rearms($this->rule()->evaluate($this->user), $answered));

        $this->card('Mastercard');
        $this->assertTrue($this->rule()->rearms($this->rule()->evaluate($this->user), $answered));

        $this->assertFalse($this->rule()->rearms($this->rule()->evaluate($this->user), []));
    }

    public function test_it_can_sit_beside_balances_stale_only_for_an_unlinked_debt(): void
    {
        $account = $this->card();
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'account_id' => $account->id, 'balance' => 3000,
        ]);

        // A linked card: balances-stale stands aside for it, and so does this.
        $this->assertNull($this->rule()->evaluate($this->user));
        $this->assertNotNull(app(DebtBalancesStaleRule::class)->dormantReason($this->user));
    }

    /** Adding or linking the debt is the answer, so the cached "does not know about" goes with the save. */
    public function test_adding_or_linking_the_debt_clears_the_cached_nudge(): void
    {
        $category = $this->loanLine('Car Loan');
        $payload = ['name' => 'Car', 'balance' => 9000, 'apr_pct' => 6, 'minimum_payment' => 250];
        $says = function (): bool {
            // A new request each time, or the evaluator's memo answers and not the cache.
            $this->app->forgetInstance(GuidanceEvaluator::class);

            return app(GuidanceEvaluator::class)->for($this->user)->contains(fn ($nudge) => $nudge->key === 'debt-unplanned');
        };

        $this->assertTrue($says());
        $this->post('/debts', $payload + ['category_id' => $category->id])->assertSessionHasNoErrors();
        $this->assertFalse($says(), 'adding a linked debt');

        $debt = DebtAccount::sole();
        $this->put("/debts/{$debt->id}", $payload + ['category_id' => ''])->assertSessionHasNoErrors();
        $this->assertTrue($says(), 'unlinking it');
        $this->put("/debts/{$debt->id}", $payload + ['category_id' => $category->id])->assertSessionHasNoErrors();
        $this->assertFalse($says(), 'linking it by edit');
    }

    /** "Link it to that line" has to be something the debt's own picker offers. */
    public function test_a_transfer_line_named_for_a_loan_is_not_named(): void
    {
        $this->loanLine('Car Loan')->update(['cash_flow' => CashFlow::Transfer]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }
}
