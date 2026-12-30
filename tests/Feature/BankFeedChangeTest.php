<?php

namespace Tests\Feature;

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
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * Changing what a bank account feeds once it is linked: the confirm that names
 * the impact, the option to move the rows already written, taking a ledger from
 * another live feed, and reaching further back when the start date moves
 * earlier. The feed-change rule in docs/bank-sync-rules.md.
 */
class BankFeedChangeTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private BankConnection $connection;

    private Account $a;

    private Account $b;

    private RemoteAccount $remote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1', 'Everyday Checking');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();

        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        $this->remote = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
        ]);
        $this->a = Account::factory()->for($this->user)->create(['name' => 'Ledger A', 'active' => true]);
        $this->b = Account::factory()->for($this->user)->create(['name' => 'Ledger B', 'active' => true]);
    }

    /** Sync two posted rows into Ledger A, so the feed has written something. */
    private function feedA(): void
    {
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -40.00, 'Corner Grocer');
        $this->fake->posted('T2', 'ACT-1', '2026-03-12', 250.00, 'Payroll');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->a->id, 'sync_from' => '2026-03-01']);
        $this->assertSame(2, Transaction::query()->where('account_id', $this->a->id)->count());
    }

    private function relink(array $data)
    {
        return $this->put("/remote-accounts/{$this->remote->id}/link", $data);
    }

    public function test_a_first_link_and_an_unchanged_save_need_no_confirmation(): void
    {
        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->a->id}")
            ->assertOk()->assertJson(['needs_confirm' => false]);

        $this->feedA();

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->a->id}")
            ->assertJson(['needs_confirm' => false]);
    }

    public function test_changing_a_linked_feed_must_arrive_confirmed(): void
    {
        $this->feedA();

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['needs_confirm' => true, 'from_ledger' => 'Ledger A', 'to_ledger' => 'Ledger B', 'written' => 2, 'movable' => 2]);

        $this->relink(['account_id' => $this->b->id])->assertSessionHasErrors('bank');
        $this->assertSame($this->a->id, $this->remote->fresh()->account_id);
        $this->assertSame(2, Transaction::query()->where('account_id', $this->a->id)->count());
    }

    public function test_unlinking_and_moving_the_start_date_are_changes_too(): void
    {
        $this->feedA();

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview")->assertJson(['needs_confirm' => true, 'unlinking' => true]);
        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->a->id}&sync_from=2026-03-05")
            ->assertJson(['needs_confirm' => true, 'date_changed' => true]);
    }

    public function test_confirming_without_moving_leaves_the_written_rows_in_the_old_ledger(): void
    {
        $this->feedA();

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 0])->assertSessionHasNoErrors();

        $this->assertSame($this->b->id, $this->remote->fresh()->account_id);
        $this->assertSame(2, Transaction::query()->where('account_id', $this->a->id)->count());
        $this->assertSame(0, Transaction::query()->where('account_id', $this->b->id)->count());
    }

    public function test_confirming_with_move_carries_the_rows_and_the_feed_continues(): void
    {
        $this->feedA();

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 1])
            ->assertSessionHas('status', fn ($m) => str_contains($m, '2 transactions moved from Ledger A'));

        $this->assertSame(0, Transaction::query()->where('account_id', $this->a->id)->count());
        $this->assertSame(2, Transaction::query()->where('account_id', $this->b->id)->where('source', TransactionSource::Sync)->count());
        $this->assertSame('2026-03-01', $this->remote->fresh()->sync_from->toDateString());

        // The next sync does not write them a second time.
        $this->connection->forceFill(['last_synced_at' => now()->subDay()])->save();
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame(2, Transaction::query()->where('account_id', $this->b->id)->count());
    }

    public function test_a_new_ledger_with_the_rows_moved_opens_at_the_banks_balance(): void
    {
        $this->feedA();
        $this->remote->forceFill(['balance' => 1000.00])->save();

        $this->relink(['account_id' => 'new', 'confirmed' => 1, 'move' => 1])->assertSessionHasNoErrors();

        $new = Account::query()->where('name', 'Everyday Checking')->sole();
        $this->assertSame(2, Transaction::query()->where('account_id', $new->id)->count());
        // 1000 at the bank = opening + (-40 + 250) already moved in.
        $this->assertSame('790.00', $new->starting_balance);
    }

    public function test_rows_the_target_already_holds_stay_behind(): void
    {
        $this->feedA();
        $payroll = Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Payroll')->sole();
        $grocer = Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->sole();
        // Ledger B already holds the grocery row (say, from a CSV import).
        Transaction::query()->forceCreate([
            'user_id' => $this->user->id, 'account_id' => $this->b->id, 'date' => $grocer->date, 'amount' => $grocer->amount,
            'payee' => $grocer->payee, 'fingerprint' => $grocer->fingerprint, 'source' => TransactionSource::Import,
        ]);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['written' => 2, 'movable' => 1, 'duplicates_left' => 1, 'transfers_left' => 0]);

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 1]);

        $this->assertSame($this->b->id, $payroll->fresh()->account_id);
        $this->assertSame($this->a->id, $grocer->fresh()->account_id);
    }

    public function test_two_identical_bank_transactions_both_move(): void
    {
        $this->feedA();
        // Two real, identical bank transactions the feed has written — a sync holds
        // the second for review, so they are made directly, as accepting it would.
        foreach (['C1', 'C2'] as $id) {
            $t = Transaction::query()->forceCreate([
                'user_id' => $this->user->id, 'account_id' => $this->a->id, 'date' => '2026-03-11', 'amount' => -5.00,
                'payee' => 'Coffee', 'fingerprint' => Transaction::fingerprintFor('2026-03-11', -5.00, 'Coffee'),
                'source' => TransactionSource::Sync, 'external_id' => $id,
            ]);
            RemoteTransaction::query()->forceCreate([
                'user_id' => $this->user->id, 'remote_account_id' => $this->remote->id, 'external_id' => $id,
                'posted_on' => '2026-03-11', 'transacted_on' => '2026-03-11', 'amount' => -5.00, 'payee' => 'Coffee',
                'state' => RemoteTransactionState::Written, 'transaction_id' => $t->id, 'last_seen_at' => now(),
            ]);
        }

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['written' => 4, 'movable' => 4, 'duplicates_left' => 0]);

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 1]);

        $this->assertSame(2, Transaction::query()->where('account_id', $this->b->id)->where('payee', 'Coffee')->count());
    }

    public function test_unlinking_first_still_offers_the_move_from_the_ledger_it_last_fed(): void
    {
        $this->feedA();
        $this->relink(['confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertNull($this->remote->fresh()->account_id);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['needs_confirm' => true, 'currently_linked' => false, 'from_ledger' => 'Ledger A', 'movable' => 2]);

        // A move is something to be told about, so it is confirmed like any other change.
        $this->relink(['account_id' => $this->b->id])->assertSessionHasErrors('bank');

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 1])
            ->assertSessionHas('status', fn ($m) => str_contains($m, '2 transactions moved from Ledger A'));
        $this->assertSame(2, Transaction::query()->where('account_id', $this->b->id)->count());
    }

    public function test_relinking_the_ledger_it_last_fed_asks_nothing(): void
    {
        $this->feedA();
        $this->relink(['confirmed' => 1]);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->a->id}")
            ->assertJson(['needs_confirm' => false, 'movable' => 0]);
    }

    /** Each side is its own bank's record, so it goes where its bank account goes, link and all. */
    public function test_a_linked_row_moves_with_its_feed_unless_its_other_side_is_already_there(): void
    {
        $this->feedA();
        $payroll = Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Payroll')->sole();
        $grocer = Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->sole();
        $peer = function (Account $account, Transaction $of) {
            $row = Transaction::query()->forceCreate([
                'user_id' => $this->user->id, 'account_id' => $account->id, 'date' => '2025-12-01',
                'amount' => -$of->amount, 'payee' => 'Other side', 'transfer_id' => $of->id,
            ]);
            $of->forceFill(['transfer_id' => $row->id])->save();

            return $row;
        };
        $elsewhere = $peer(Account::factory()->for($this->user)->create(), $payroll);
        $peer($this->b, $grocer);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['written' => 2, 'movable' => 1, 'transfers_left' => 1]);
        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id=new")
            ->assertJson(['movable' => 2, 'transfers_left' => 0]);

        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 1]);

        $this->assertSame($this->b->id, $payroll->fresh()->account_id);
        $this->assertSame($elsewhere->id, $payroll->fresh()->transfer_id);
        $this->assertSame($this->a->id, $grocer->fresh()->account_id);
    }

    public function test_taking_a_ledger_from_another_live_feed_needs_confirming_and_releases_it(): void
    {
        $this->feedA();
        $other = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-2', 'name' => 'Second Account',
        ]);

        // A first link, to a free ledger, asks nothing; to a kept one it does.
        $this->put("/remote-accounts/{$other->id}/link", ['account_id' => $this->a->id])->assertSessionHasErrors('bank');
        $this->getJson("/remote-accounts/{$other->id}/link/preview?account_id={$this->a->id}")
            ->assertJson(['needs_confirm' => true])->assertJsonPath('take_over_from', 'Everyday Checking (Fake Bank)');
        $this->assertSame($this->a->id, $this->remote->fresh()->account_id);

        $this->put("/remote-accounts/{$other->id}/link", ['account_id' => $this->a->id, 'confirmed' => 1])->assertSessionHasNoErrors();

        $this->assertSame($this->a->id, $other->fresh()->account_id);
        $this->assertNull($this->remote->fresh()->account_id);
    }

    public function test_the_picker_offers_a_ledger_another_feed_keeps_and_says_so(): void
    {
        $this->feedA();
        $other = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-2', 'name' => 'Second Account',
        ]);

        // By name alone, grouped, with its feed in the note: a native select is
        // as wide as its longest option, and the feed's name made that one the
        // table's width.
        $this->get('/accounts')
            ->assertSee('<optgroup label="Already fed">', false)
            ->assertSee('data-fed-note="Everyday Checking feeds this ledger now. Saving takes it over."', false)
            ->assertDontSee('currently fed by');
    }

    public function test_a_picker_with_no_held_ledger_is_a_plain_list(): void
    {
        $this->feedA();

        $this->get('/accounts')
            ->assertDontSee('<optgroup', false)
            ->assertDontSee('data-fed-note=', false);
    }

    public function test_a_sync_records_how_far_back_the_bank_has_answered(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 90);
        $this->feedA();
        $this->assertSame('2025-12-21', $this->connection->fresh()->fetched_from->toDateString());

        // A later, shorter window never moves it forward.
        $this->travel(7)->hours();
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame('2025-12-21', $this->connection->fresh()->fetched_from->toDateString());
    }

    public function test_an_earlier_start_writes_what_was_received_without_asking_the_bank(): void
    {
        // Received on the first sync, but before the start chosen then.
        $this->fake->posted('OLD', 'ACT-1', '2026-02-10', -12.00, 'Old Coffee');
        $this->feedA();
        $fetchesBefore = count($this->fake->fetches);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->a->id}&sync_from=2026-02-01")
            ->assertJson(['needs_confirm' => true, 'date_changed' => true, 'staged_to_write' => 1])
            ->assertJsonMissingPath('reach_back_to');
        $this->relink(['account_id' => $this->a->id, 'sync_from' => '2026-02-01', 'confirmed' => 1]);

        $this->assertCount($fetchesBefore, $this->fake->fetches);
        $this->assertSame(1, Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Old Coffee')->count());
    }

    public function test_a_start_before_anything_the_bank_has_sent_is_refused(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 30);
        $this->feedA();

        $this->relink(['account_id' => $this->a->id, 'sync_from' => '2026-02-01', 'confirmed' => 1])
            ->assertSessionHasErrors(['sync_from' => 'The bank has sent nothing older than Feb 18, 2026.']);
        $this->assertSame('2026-03-01', $this->remote->fresh()->sync_from->toDateString());
    }

    public function test_not_linked_reset_brings_back_rows_deleted_from_the_ledger_once_confirmed(): void
    {
        $this->feedA();
        Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->sole()->delete();

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id=")
            ->assertJson(['needs_confirm' => true, 'unlinking' => true, 'resettable' => 1]);
        // Unconfirmed, nothing happens.
        $this->relink(['account_id' => '', 'reset' => 1])->assertSessionHasErrors('bank');
        $this->assertSame($this->a->id, $this->remote->fresh()->account_id);

        $this->relink(['account_id' => '', 'confirmed' => 1, 'reset' => 1])
            ->assertSessionHas('status', 'Everyday Checking is no longer linked. Reset Everyday Checking: 1 transaction will be written again when it is linked.');

        // Only the deleted row went back; the one still in the ledger stays decided.
        $states = RemoteTransaction::query()->where('remote_account_id', $this->remote->id)->pluck('state', 'external_id');
        $this->assertSame(RemoteTransactionState::Staged, $states['T1']);
        $this->assertSame(RemoteTransactionState::Written, $states['T2']);

        $this->relink(['account_id' => $this->a->id, 'sync_from' => '2026-03-01']);
        $this->assertSame(1, Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->count());
        $this->assertSame(1, Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Payroll')->count());
    }

    public function test_unlinking_without_the_reset_leaves_deleted_rows_deleted(): void
    {
        $this->feedA();
        Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->sole()->delete();

        $this->relink(['account_id' => '', 'confirmed' => 1, 'reset' => 0])
            ->assertSessionHas('status', 'Everyday Checking is no longer linked.');
        $this->relink(['account_id' => $this->a->id, 'sync_from' => '2026-03-01']);

        $this->assertSame(0, Transaction::query()->where('payee', 'Corner Grocer')->count());
    }

    public function test_an_unlinked_feed_can_be_reset_on_its_own(): void
    {
        $this->feedA();
        Transaction::query()->where('account_id', $this->a->id)->delete();
        $this->relink(['account_id' => '', 'confirmed' => 1]);

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id=")
            ->assertJson(['needs_confirm' => true, 'unlinking' => false, 'currently_linked' => false, 'resettable' => 2]);
        $this->relink(['account_id' => '', 'confirmed' => 1, 'reset' => 1])
            ->assertSessionHas('status', 'Reset Everyday Checking: 2 transactions will be written again when it is linked.');

        // A link elsewhere asks nothing about resetting.
        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview?account_id={$this->b->id}")
            ->assertJson(['resettable' => 0]);
    }

    public function test_deleting_a_ledger_returns_its_synced_rows_to_staging_for_the_next_link(): void
    {
        $this->feedA();
        // One row deleted on its own beforehand stays deleted, as before.
        Transaction::query()->where('account_id', $this->a->id)->where('payee', 'Corner Grocer')->sole()->delete();

        $this->delete("/accounts/{$this->a->id}")->assertRedirect('/accounts');

        $this->assertNull($this->remote->fresh()->account_id);
        $this->assertSame(1, RemoteTransaction::query()->where('state', RemoteTransactionState::Staged)->count());

        // Linking somewhere new asks nothing (nothing is left to move) and writes it again.
        $this->relink(['account_id' => $this->b->id])->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($m) => str_contains($m, '1 transaction written'));
        $this->assertSame(['Payroll'], Transaction::query()->where('account_id', $this->b->id)->pluck('payee')->all());
    }

    public function test_deleting_a_ledger_leaves_other_ledgers_rows_alone(): void
    {
        $this->feedA();
        $this->relink(['account_id' => $this->b->id, 'confirmed' => 1, 'move' => 0]);

        $this->delete("/accounts/{$this->b->id}");

        $this->assertSame(2, RemoteTransaction::query()->where('state', RemoteTransactionState::Written)->count());
        $this->assertSame(2, Transaction::query()->where('account_id', $this->a->id)->count());
    }

    public function test_another_users_feed_cannot_be_previewed(): void
    {
        $this->feedA();
        $this->signIn();

        $this->getJson("/remote-accounts/{$this->remote->id}/link/preview")->assertNotFound();
    }
}
