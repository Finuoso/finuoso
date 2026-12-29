<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_index_lists_accounts_with_balance(): void
    {
        $account = Account::factory()->for($this->user)->create([
            'name' => 'Everyday Checking',
            'starting_balance' => 100,
        ]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -25.50]);

        $this->get('/accounts')
            ->assertOk()
            ->assertSee('Everyday Checking')
            ->assertSee('74.50');
    }

    public function test_store_creates_account_for_current_user(): void
    {
        $this->post('/accounts', [
            'name' => 'Emergency Savings',
            'type' => AccountType::Savings->value,
            'institution' => 'Credit Union',
            'starting_balance' => 1500,
            'started_on' => '2026-01-01',
            'active' => 1,
        ])->assertRedirect('/accounts');

        $account = Account::query()->firstOrFail();
        $this->assertSame($this->user->id, $account->user_id);
        $this->assertSame(AccountType::Savings, $account->type);
        $this->assertSame('1500.00', $account->starting_balance);
        $this->assertSame('2026-01-01', $account->balance_as_of->toDateString());
        $this->assertTrue($account->active);
    }

    public function test_store_requires_name_and_valid_type(): void
    {
        $this->post('/accounts', [
            'type' => 99,
            'starting_balance' => 0,
            'started_on' => '2026-01-01',
        ])->assertSessionHasErrors(['name', 'type']);
    }

    public function test_name_must_be_unique_per_user(): void
    {
        Account::factory()->for($this->user)->create(['name' => 'Checking']);

        $this->post('/accounts', [
            'name' => 'Checking',
            'type' => AccountType::Checking->value,
            'starting_balance' => 0,
            'started_on' => '2026-01-01',
        ])->assertSessionHasErrors('name');
    }

    public function test_update_edits_account_and_unchecked_active_closes_it(): void
    {
        $account = Account::factory()->for($this->user)->create(['name' => 'Old Name']);

        $this->put("/accounts/{$account->id}", [
            'name' => 'New Name',
            'type' => AccountType::CreditCard->value,
            'starting_balance' => -250,
            'started_on' => '2025-06-15',
            // no "active" key — unchecked checkbox
        ])->assertRedirect('/accounts');

        $account->refresh();
        $this->assertSame('New Name', $account->name);
        $this->assertSame(AccountType::CreditCard, $account->type);
        $this->assertSame('-250.00', $account->starting_balance);
        $this->assertFalse($account->active);
    }

    public function test_unchecked_show_in_menu_hides_the_account_from_the_navbar(): void
    {
        $listed = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking']);
        $hidden = Account::factory()->for($this->user)->create(['name' => 'Rainy Day Savings']);
        $closed = Account::factory()->for($this->user)->create(['name' => 'Retired Card', 'active' => false]);

        $this->assertTrue($listed->refresh()->show_in_menu, 'accounts default to showing in the menu');

        $this->put("/accounts/{$hidden->id}", [
            'name' => $hidden->name,
            'type' => $hidden->type->value,
            'starting_balance' => $hidden->starting_balance,
            'started_on' => $hidden->started_on->toDateString(),
            'active' => 1,
            // no "show_in_menu" key — unchecked checkbox
        ])->assertRedirect('/accounts');

        $this->assertFalse($hidden->refresh()->show_in_menu);

        $ledger = $this->get('/dashboard')->assertOk();
        $ledger->assertSee(route('ledger.index', $listed), escape: false);
        $ledger->assertDontSee(route('ledger.index', $hidden), escape: false);
        $ledger->assertDontSee(route('ledger.index', $closed), escape: false);
    }

    public function test_navbar_accounts_are_scoped_to_the_current_user(): void
    {
        $mine = Account::factory()->for($this->user)->create(['name' => 'My Checking']);
        $theirs = Account::factory()->for(User::factory()->create())->create(['name' => 'Their Checking']);

        $this->get('/dashboard')
            ->assertSee(route('ledger.index', $mine), escape: false)
            ->assertDontSee(route('ledger.index', $theirs), escape: false);
    }

    public function test_close_marks_account_inactive_and_keeps_transactions(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $transaction = Transaction::factory()->for($this->user)->for($account)->create();

        $this->put("/accounts/{$account->id}/close")->assertRedirect('/accounts');

        $this->assertFalse($account->refresh()->active);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
    }

    public function test_destroy_deletes_account_and_its_transactions(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $transaction = Transaction::factory()->for($this->user)->for($account)->create();

        $this->delete("/accounts/{$account->id}")->assertRedirect('/accounts');

        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_foreign_account_is_not_found(): void
    {
        $foreign = Account::factory()->create(); // its own user, not the current one

        $this->put("/accounts/{$foreign->id}", [
            'name' => 'Hijacked',
            'type' => AccountType::Checking->value,
            'starting_balance' => 0,
            'started_on' => '2026-01-01',
        ])->assertNotFound();
        $this->put("/accounts/{$foreign->id}/close")->assertNotFound();
        $this->delete("/accounts/{$foreign->id}")->assertNotFound();
    }
}
