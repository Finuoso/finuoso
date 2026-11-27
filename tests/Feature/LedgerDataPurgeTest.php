<?php

namespace Tests\Feature;

use App\Enums\AliasSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DashboardWidget;
use App\Models\ImportLayout;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deleting what the Accounts switch only hid — App\Services\LedgerDataPurger.
 */
class LedgerDataPurgeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function turnAccountsOff(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
    }

    public function test_nothing_is_offered_while_accounts_are_on(): void
    {
        Account::factory()->for($this->user)->create();

        $this->get('/settings/general')->assertOk()
            ->assertDontSee('Delete stored data')
            ->assertDontSee('deleteLedgerDataModal');
    }

    public function test_nothing_is_offered_when_accounts_are_off_with_nothing_stored(): void
    {
        $this->turnAccountsOff();

        $this->get('/settings/general')->assertOk()
            ->assertDontSee('Delete stored data')
            ->assertDontSee('deleteLedgerDataModal');
    }

    public function test_the_note_and_modal_name_what_is_stored(): void
    {
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->count(3)->for($this->user)->for($account)->create();
        CategoryRule::factory()->for($this->user)
            ->for(Category::factory()->for($this->user))->create();
        $this->turnAccountsOff();

        $this->get('/settings/general')->assertOk()
            ->assertSee('Delete stored data')
            ->assertSee('deleteLedgerDataModal')
            ->assertSee('Still stored: 1 account, 3 transactions and 1 payee rule.');
    }

    public function test_delete_is_refused_while_accounts_are_on(): void
    {
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->create();

        $this->deleteJson('/settings/general/ledger-data')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accounts_enabled');

        $this->assertSame(1, Account::query()->count());
        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_delete_removes_the_ledger_and_keeps_everything_else(): void
    {
        Storage::fake();

        $checking = Account::factory()->for($this->user)->create(['name' => 'Checking']);
        $savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $category = Category::factory()->for($this->user)->create();

        $txn = Transaction::factory()->for($this->user)->for($checking)->create(['amount' => -50]);
        TransactionSplit::factory()->create(['transaction_id' => $txn->id, 'category_id' => $category->id, 'amount' => -50]);
        app(TransferService::class)->create($checking, $savings, ['date' => now()->toDateString(), 'amount' => 100]);
        ImportLayout::remember($checking, ['Date', 'Amount', 'Payee'], ['date' => 0, 'amount' => 1, 'payee' => 2]);
        CategoryRule::factory()->for($this->user)->for($category)->create();

        CategoryAlias::remember('Groceries Inc', $category->id, $this->user->id);
        CategoryAlias::remember('food', $category->id, $this->user->id, AliasSource::Merchant);
        TrackingEntry::factory()->for($this->user)->for($category)->create();

        DashboardWidget::factory()->for($this->user)->create(['type' => 'account-spotlight']);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'monthly-cash-flow']);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'budget-tracking']);

        $dir = 'imports/'.$this->user->id;
        Storage::put("$dir/parked.csv", 'Date,Amount');
        Storage::put("$dir/tracking/parked.csv", 'Category,Jan');

        $other = User::factory()->create();
        $theirs = Account::factory()->for($other)->create();
        Transaction::factory()->for($other)->for($theirs)->create();
        CategoryRule::factory()->for($other)->for(Category::factory()->for($other))->create();

        $this->turnAccountsOff();

        $this->deleteJson('/settings/general/ledger-data')->assertOk()->assertJson(['deleted' => true]);

        $this->assertSame(0, Account::query()->where('user_id', $this->user->id)->count());
        $this->assertSame(0, Transaction::query()->where('user_id', $this->user->id)->count());
        $this->assertSame(0, TransactionSplit::query()->count());
        $this->assertSame(0, ImportLayout::query()->count());
        $this->assertSame(0, CategoryRule::query()->where('user_id', $this->user->id)->count());
        $this->assertSame(['budget-tracking'], DashboardWidget::query()
            ->where('user_id', $this->user->id)->pluck('type')->all());
        Storage::assertMissing("$dir/parked.csv");
        Storage::assertExists("$dir/tracking/parked.csv");

        $this->assertSame(2, CategoryAlias::query()->where('user_id', $this->user->id)->count());
        $this->assertSame(1, TrackingEntry::query()->count());
        $this->assertSame(1, Account::query()->where('user_id', $other->id)->count());
        $this->assertSame(1, Transaction::query()->where('user_id', $other->id)->count());
        $this->assertSame(1, CategoryRule::query()->where('user_id', $other->id)->count());

        $this->get('/settings/general')->assertOk()->assertDontSee('Delete stored data');
    }
}
