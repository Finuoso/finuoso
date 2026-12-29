<?php

namespace Tests\Feature;

use App\BankSync\BankSyncer;
use App\BankSync\HeldReview;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The opening-balance rule (docs/bank-sync-rules.md): a feed's history dated
 * inside a ledger's opening balance lowers the opening rather than moving the
 * balance, so a ledger opened at the bank's balance today, by hand or from the
 * bank account, ends where the bank does once that history lands.
 */
class BankOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        // The bank holds 1000 today, after these three rows (-342 in all).
        $this->fake->account('ACT-1', 'Everyday Checking', 1000.0);
        $this->fake->posted('T1', 'ACT-1', '2026-01-10', -100.00, 'Old Grocer');
        $this->fake->posted('T2', 'ACT-1', '2026-02-10', -200.00, 'Landlord');
        $this->fake->posted('T3', 'ACT-1', '2026-03-19', -42.00, 'Corner Grocer');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();
    }

    /** A connection as connecting leaves it: its account listed, its history not yet fetched. */
    private function freshConnection(): RemoteAccount
    {
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 'tok'];
        $connection->forceFill(['user_id' => $this->user->id])->save();

        return RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
            'balance' => 1000.0, 'balance_as_of' => now(),
        ]);
    }

    private function syncedConnection(): RemoteAccount
    {
        $remote = $this->freshConnection();
        app(BankSyncer::class)->sync($remote->connection);
        $this->travel(1)->hours();

        return $remote->fresh();
    }

    /** What the first-run setup or the Accounts page makes: today's balance, opened today. */
    private function ledgerOpenedToday(): Account
    {
        return Account::factory()->for($this->user)->create([
            'name' => 'Checking', 'active' => true, 'starting_balance' => 1000.00, 'started_on' => '2026-03-20',
        ]);
    }

    public function test_a_new_ledger_on_a_connection_that_has_not_fetched_yet_ends_at_the_banks_balance(): void
    {
        $remote = $this->freshConnection();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => 'new'])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, "Fetched the bank's history: 3 transactions written."));

        $ledger = Account::query()->sole();
        $this->assertSame(3, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('1342.00', $ledger->starting_balance);
        // The end of the day before the feed's first day.
        $this->assertSame(CarbonImmutable::instance($remote->fresh()->sync_from)->subDay()->toDateString(), $ledger->started_on->toDateString());
        // The day the bank read the balance, which stays put.
        $this->assertSame('2026-03-20', $ledger->balance_as_of->toDateString());
    }

    public function test_history_a_provider_sends_in_two_batches_is_all_inside_the_opening(): void
    {
        Queue::fake();
        $ledger = $this->ledgerOpenedToday();
        $remote = $this->freshConnection();
        $remote->forceFill(['account_id' => $ledger->id, 'sync_from' => '2026-01-01'])->save();
        $this->fake->historyAnswers = [false];
        $older = $this->fake->transactions;
        $this->fake->transactions = array_filter($older, fn ($t) => $t->externalId === 'T3');
        app(BankSyncer::class)->sync($remote->connection->fresh());
        $this->assertSame(1, $ledger->transactions()->count());

        // The rest of the first sync, dated after the day the start moved to.
        $this->fake->transactions = $older;
        app(BankSyncer::class)->sync($remote->connection->fresh());

        $ledger->refresh();
        $this->assertSame(3, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('1342.00', $ledger->starting_balance);
    }

    public function test_a_first_sync_after_an_older_file_was_imported_is_inside_the_opening_too(): void
    {
        // What importing a file of 2024 leaves behind.
        $ledger = $this->ledgerOpenedToday();
        $ledger->update(['starting_balance' => 1500.00, 'started_on' => '2024-01-14']);
        Transaction::factory()->for($this->user)->for($ledger)->create(['date' => '2024-01-15', 'amount' => -500.00]);
        $remote = $this->freshConnection();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-01-01'])->assertRedirect('/accounts');

        $ledger->refresh();
        $this->assertSame(4, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('2024-01-14', $ledger->started_on->toDateString());

        // And the first sync over, a late poster counts as it always has.
        $this->travel(2)->days();
        $this->fake->posted('T4', 'ACT-1', '2026-03-18', -15.00, 'Late Poster');
        app(BankSyncer::class)->sync($remote->connection->fresh());
        $this->assertSame(985.0, $ledger->fresh()->currentBalance());
    }

    public function test_linking_every_account_at_once_makes_the_same_ledger(): void
    {
        $remote = $this->freshConnection();

        $this->put("/bank-connections/{$remote->bank_connection_id}/links", ['links' => [$remote->id => 'new']])
            ->assertRedirect('/accounts');

        $this->assertSame(1000.0, Account::query()->sole()->currentBalance());
    }

    public function test_a_ledger_opened_at_todays_balance_takes_the_history_inside_its_opening(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $remote = $this->freshConnection();

        // Nothing of its own, so the page's default is everything received.
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id])->assertRedirect('/accounts');

        $ledger->refresh();
        $this->assertSame(3, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('1342.00', $ledger->starting_balance);
        $this->assertTrue($ledger->started_on->lessThan(CarbonImmutable::parse('2026-01-10')));
    }

    public function test_it_holds_when_the_history_was_already_staged(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $remote = $this->syncedConnection();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id])->assertRedirect('/accounts');

        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
    }

    public function test_a_row_the_bank_posts_after_the_link_moves_the_balance(): void
    {
        $remote = $this->freshConnection();
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => 'new']);
        $ledger = Account::query()->sole();

        // Pending at the link, posted two days later and dated before it: it
        // was never in the balance the ledger opened at, so it counts.
        $this->travel(2)->days();
        $this->fake->posted('T4', 'ACT-1', '2026-03-18', -15.00, 'Late Poster');
        app(BankSyncer::class)->sync($remote->connection->fresh());

        $ledger->refresh();
        $this->assertSame(4, $ledger->transactions()->count());
        $this->assertSame(985.0, $ledger->currentBalance());
        $this->assertSame('1342.00', $ledger->starting_balance);

        // Both dated before the link, and only one was in the balance it opened at.
        $this->delete('/transactions/'.$ledger->transactions()->where('payee', 'Landlord')->sole()->id);
        $this->assertSame(985.0, $ledger->fresh()->currentBalance());
        $this->delete('/transactions/'.$ledger->transactions()->where('payee', 'Late Poster')->sole()->id);
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
    }

    public function test_rows_moved_with_the_feed_leave_the_old_balance_as_the_confirm_says(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $remote = $this->freshConnection();
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id]);
        $other = Account::factory()->for($this->user)->create(['starting_balance' => 100.00, 'started_on' => '2026-03-20']);

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $other->id, 'confirmed' => 1, 'move' => 1])->assertSessionHasNoErrors();

        // It "rises by $342.00", and the new ledger takes them on top.
        $this->assertSame(1342.0, $ledger->fresh()->currentBalance());
        $this->assertSame(-242.0, $other->fresh()->currentBalance());
        $this->delete('/transactions/'.$other->transactions()->where('payee', 'Landlord')->sole()->id);
        $this->assertSame(-42.0, $other->fresh()->currentBalance());
        $this->assertSame('100.00', $other->fresh()->starting_balance);
    }

    public function test_a_ledger_whose_opening_predates_the_feed_is_left_alone(): void
    {
        $ledger = Account::factory()->for($this->user)->create([
            'name' => 'Checking', 'active' => true, 'starting_balance' => 500.00, 'started_on' => '2025-06-01',
        ]);
        $remote = $this->freshConnection();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id])->assertRedirect('/accounts');

        $ledger->refresh();
        $this->assertSame('500.00', $ledger->starting_balance);
        $this->assertSame('2025-06-01', $ledger->started_on->toDateString());
        $this->assertSame(158.0, $ledger->currentBalance());
    }

    public function test_a_held_row_added_later_is_taken_inside_the_opening_too(): void
    {
        $ledger = $this->ledgerOpenedToday();
        // A row typed by hand that the bank's grocery row resembles.
        Transaction::query()->forceCreate([
            'user_id' => $this->user->id, 'account_id' => $ledger->id, 'date' => '2026-03-18',
            'payee' => 'Grocer', 'amount' => -42.00, 'source' => TransactionSource::Manual,
        ]);
        $remote = $this->freshConnection();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-03-15'])->assertRedirect('/accounts');
        $held = RemoteTransaction::query()->where('state', RemoteTransactionState::Held)->sole();
        $this->assertSame(958.0, $ledger->fresh()->currentBalance());

        // Its owner says it is not the typed row after all. It was in the
        // balance the ledger opened at, so writing it moves nothing.
        $this->travel(1)->hours();
        app(HeldReview::class)->add($held);

        $this->assertSame(RemoteTransactionState::Written, $held->fresh()->state);
        $this->assertSame(958.0, $ledger->fresh()->currentBalance());
        $this->assertSame('2026-03-14', $ledger->fresh()->started_on->toDateString());
    }
}
