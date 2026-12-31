<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\BalanceReadingKind;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Who writes a balance reading, the Debts tab's progress line, and the
 * actual-vs-course clause. See the progress rule in docs/debt-rules.md.
 */
class DebtProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_adding_and_editing_a_debt_writes_a_reported_reading(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ])->assertRedirect('/debt-advisor/debts');

        $debt = DebtAccount::firstOrFail();
        $this->assertSame(BalanceReadingKind::Reported, $debt->balanceReadings()->first()->kind);

        $this->put("/debts/{$debt->id}", [
            'name' => 'Visa', 'balance' => 2800, 'apr_pct' => 20, 'minimum_payment' => 90,
        ])->assertRedirect('/debt-advisor/debts');

        // Same day: replaced, not added.
        $this->assertSame(1, $debt->balanceReadings()->count());
        $this->assertSame('2800.00', $debt->balanceReadings()->first()->balance);
    }

    public function test_confirming_balances_writes_a_reported_reading(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'balance' => 9000, 'apr_pct' => 18, 'minimum_payment' => 250,
        ]);

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '8800', 'minimum_payment' => '250']],
        ])->assertRedirect('/balances');

        $this->assertDatabaseHas('debt_balance_readings', [
            'debt_account_id' => $debt->id, 'balance' => 8800, 'kind' => 'reported',
        ]);
    }

    public function test_the_debts_tab_states_progress_between_readings(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 0, 'minimum_payment' => 100,
        ]);
        $debt->balance = 1000;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported, now()->subMonthsNoOverflow(3));
        $debt->balance = 500;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('down $500.00, $200.00 more than the minimums alone would have.');
    }

    private function trackedCardPayments(): Category
    {
        Carbon::setTestNow('2026-04-15');
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 7200,
        ]);
        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => 40,
            ]);
        }
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20,
            'minimum_payment' => 150, 'category_id' => $category->id,
        ]);

        return $category;
    }

    public function test_actual_payments_are_set_against_the_course(): void
    {
        $this->trackedCardPayments();

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('You have actually been paying about')
            ->assertSee('your course plans.');
    }

    /** The actual covers the linked debts alone; the course pays them all. */
    public function test_an_unlinked_debt_keeps_the_course_out_of_it(): void
    {
        $this->trackedCardPayments();
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car Loan', 'balance' => 9000, 'apr_pct' => 6, 'minimum_payment' => 300,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('You have actually been paying about')
            ->assertDontSee('your course plans');
    }

    /**
     * A linked card swaps the minimum walk's clause for what its ledger saw —
     * never both — and the balance movement still comes from the readings.
     */
    public function test_a_linked_card_states_what_its_ledger_saw_paid_in(): void
    {
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 2600, 'apr_pct' => 20,
            'minimum_payment' => 100, 'account_id' => $card->id,
        ]);
        $debt->balance = 3000;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported, now()->subMonthsNoOverflow(3));
        $debt->balance = 2600;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);

        $payment = Transaction::factory()->for($this->user)->for($card)->create([
            'date' => now()->subMonthNoOverflow()->toDateString(), 'amount' => 900,
        ]);
        $payment->update(['transfer_id' => $payment->id]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            // $900 paid against 3 × $100 minimums; $400 came off the balance.
            ->assertSee('down $400.00. You paid $900.00 into it, $600.00 more than its minimums', false)
            ->assertSee('absorbed $500.00 of it.', false)
            ->assertDontSee('the minimums alone would have');
    }

    public function test_a_linked_card_with_no_payments_seen_keeps_the_reading_sentence(): void
    {
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 0,
            'minimum_payment' => 100, 'account_id' => $card->id,
        ]);
        $debt->balance = 1000;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported, now()->subMonthsNoOverflow(3));
        $debt->balance = 500;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('more than the minimums alone would have.')
            ->assertDontSee('into it');
    }

    // --- the Overview's history card ----------------------------------------

    private function linkedVisa(): void
    {
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 2600, 'apr_pct' => 20,
            'minimum_payment' => 100, 'account_id' => $card->id,
        ]);
        $debt->balance = 3000;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported, now()->subMonthsNoOverflow(3));
        $debt->balance = 2600;
        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);

        $payment = Transaction::factory()->for($this->user)->for($card)->create([
            'date' => now()->subMonthNoOverflow()->toDateString(), 'amount' => 900,
        ]);
        $payment->update(['transfer_id' => $payment->id]);
        Transaction::factory()->for($this->user)->for($card)->create([
            'date' => now()->subMonthNoOverflow()->toDateString(), 'amount' => -350, 'transfer_id' => null,
        ]);
    }

    public function test_the_overview_states_the_history_and_what_the_linked_cards_saw(): void
    {
        $this->linkedVisa();

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee("How you've been doing", false)
            ->assertSee('what you owe has gone from $3,000.00 to $2,600.00', false)
            ->assertSee('the balances you reported came down $400.00', false)
            ->assertSee('On your linked cards you paid $900.00 into them and put $350.00 of new charges on them.', false)
            ->assertSee('class="sparkline', false);
    }

    public function test_with_accounts_off_the_history_says_nothing_about_the_ledger(): void
    {
        $this->linkedVisa();
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        // Recording a reading asked for the reader's day, which loaded the settings.
        $this->user->unsetRelation('settings');

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('came down $400.00', false)
            ->assertDontSee('On your linked cards');
    }

    public function test_with_no_history_yet_the_card_points_at_the_balance_review(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 900]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('data-debt-history', false)
            ->assertSee('Your history builds as you update your balances')
            ->assertSee(route('balances.index'), false);
    }
}
