<?php

namespace Tests\Feature;

use App\BankSync\BankBalance;
use App\BankSync\BankSyncer;
use App\BankSync\ProviderRegistry;
use App\Enums\AccountType;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The set-from-bank rule (docs/bank-sync-rules.md): the ledger's "Doesn't match
 * your bank?" makes the cleared balance what the bank says by moving the
 * starting balance, and nothing dated inside that figure moves it afterwards.
 */
class SetBalanceFromBankTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 12:00:00'));
        $this->user = $this->signIn();
        // 1000 stated a year ago, and rows since: 150 out cleared, 30 out not.
        $this->ledger = Account::factory()->for($this->user)->create([
            'name' => 'Checking', 'starting_balance' => 1000.00, 'started_on' => '2026-01-01',
        ]);
        $this->row('2026-05-01', -100.00, 'Groceries');
        $this->row('2026-12-28', -50.00, 'Gas');
        $this->row('2026-12-28', -30.00, 'Check 101', TransactionStatus::Uncleared);
    }

    private function row(string $date, float $amount, string $payee, TransactionStatus $status = TransactionStatus::Cleared): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->ledger)
            ->create(['date' => $date, 'amount' => $amount, 'payee' => $payee, 'status' => $status]);
    }

    /** The dialog's save, with the cleared balance it opened with. */
    private function save(string $figure, ?float $cleared = null): TestResponse
    {
        return $this->put("/accounts/{$this->ledger->id}/bank-balance", [
            'bank_balance' => $figure,
            'cleared' => Money::plain($cleared ?? $this->ledger->fresh()->clearedBalance()),
        ]);
    }

    public function test_the_cleared_balance_becomes_what_the_bank_shows(): void
    {
        $this->assertSame(850.0, $this->ledger->clearedBalance());

        $this->save('$900.00')->assertSessionHasNoErrors()->assertRedirect("/accounts/{$this->ledger->id}/ledger");

        $this->ledger->refresh();
        $this->assertSame(900.0, $this->ledger->clearedBalance());
        $this->assertSame(870.0, $this->ledger->currentBalance(), 'the uncleared check is still to come');
        $this->assertSame('1050.00', $this->ledger->starting_balance);
        $this->assertSame('2026-01-01', $this->ledger->started_on->toDateString());
        $this->assertSame('2026-12-29', $this->ledger->balance_as_of->toDateString());
        $this->assertSame(3, $this->ledger->transactions()->count());
    }

    public function test_a_blank_figure_is_refused(): void
    {
        $this->save('')->assertSessionHasErrors('bank_balance');

        $this->assertSame('1000.00', $this->ledger->fresh()->starting_balance);
    }

    public function test_another_users_ledger_is_not_found(): void
    {
        $this->signIn();

        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertNotFound();
        $this->save('900.00')->assertNotFound();
        $this->assertSame('1000.00', $this->ledger->fresh()->starting_balance);
    }

    public function test_what_is_owed_on_a_card_is_entered_positive(): void
    {
        $this->ledger->update(['type' => AccountType::CreditCard, 'starting_balance' => -200.00]);

        $this->save('400.00')->assertSessionHasNoErrors();

        $this->assertSame(-400.0, $this->ledger->fresh()->clearedBalance());
        $this->assertSame('-250.00', $this->ledger->fresh()->starting_balance);
    }

    public function test_the_figure_holds_while_the_rows_behind_it_are_put_right(): void
    {
        Storage::fake('local');
        $double = $this->row('2026-05-01', -100.00, 'Groceries');
        $this->save('900.00')->assertSessionHasNoErrors();

        $this->delete("/transactions/{$double->id}");
        $this->assertSame(900.0, $this->ledger->fresh()->clearedBalance(), 'the doubled row goes');

        $this->post("/accounts/{$this->ledger->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', "Date,Description,Amount\n2026-06-01,Missing,-75.00\n"),
        ])->assertOk();
        $this->post("/accounts/{$this->ledger->id}/import", [
            'token' => basename(Storage::files('imports/'.$this->user->id)[0], '.csv'),
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2], 'rows' => [['import' => 1]],
        ])->assertRedirect();
        $this->assertSame(900.0, $this->ledger->fresh()->clearedBalance(), 'the missing one arrives');

        // News moves it: a later row, and the check when it clears.
        $this->row('2026-12-30', -10.00, 'Coffee');
        $check = $this->ledger->transactions()->where('payee', 'Check 101')->sole();
        $this->putJson("/transactions/{$check->id}/status", ['cleared' => true])->assertOk();
        $this->assertSame(860.0, $this->ledger->fresh()->clearedBalance());
    }

    public function test_a_row_dated_after_today_is_not_in_the_figure(): void
    {
        $this->row('2027-01-02', -500.00, 'Rent');

        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['cleared' => '850.00', 'later' => '-500.00']);
        $this->save('900.00', cleared: 850.00)->assertSessionHasNoErrors();

        $this->assertSame('1050.00', $this->ledger->fresh()->starting_balance);
        $this->assertSame(400.0, $this->ledger->fresh()->clearedBalance());
    }

    public function test_a_ledger_that_changed_since_the_dialog_opened_is_refused(): void
    {
        $this->row('2026-12-29', -20.00, 'Arrived meanwhile');

        $this->save('900.00', cleared: 850.00)->assertSessionHasErrors('bank_balance');

        $this->assertSame('1000.00', $this->ledger->fresh()->starting_balance);
    }

    public function test_the_ledger_offers_it_and_the_dialog_reads_the_figures_as_they_are_now(): void
    {
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertOk()->assertSee('Doesn’t match your bank?');
        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertOk()->assertExactJson([
            'day' => 'Dec 29', 'cleared' => '850.00', 'later' => '0.00', 'uncleared' => 1,
            'reported' => null, 'held' => 0, 'needs_sync' => false,
        ]);

        $check = $this->ledger->transactions()->where('payee', 'Check 101')->sole();
        $this->putJson("/transactions/{$check->id}/status", ['cleared' => true])->assertOk();
        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['cleared' => '820.00', 'uncleared' => 0]);
    }

    public function test_a_cash_ledger_is_not_asked_about_a_bank(): void
    {
        $this->ledger->update(['type' => AccountType::Cash]);

        $this->get("/accounts/{$this->ledger->id}/ledger")->assertOk()
            ->assertSee('Doesn’t match your cash?')->assertDontSee('Doesn’t match your bank?');
    }

    /** A feed that last read 800 on the 28th, after the two cleared rows. */
    private function feed(array $attributes = []): RemoteAccount
    {
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $fake = new FakeBankProvider;
        $fake->account('ACT-1', 'Checking', 780.0);
        $fake->posted('T9', 'ACT-1', '2026-12-29', -20.00, 'Lunch');
        $this->app->instance(FakeBankProvider::class, $fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));

        $connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 'tok'];
        $connection->forceFill(['user_id' => $this->user->id, 'last_synced_at' => '2026-12-28 18:00:00', 'fetched_from' => '2026-10-01'])->save();
        $remote = RemoteAccount::query()->forceCreate($attributes + [
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id, 'account_id' => $this->ledger->id,
            'external_id' => 'ACT-1', 'name' => 'Checking', 'balance' => 800.0, 'balance_as_of' => '2026-12-28 18:00:00', 'sync_from' => '2026-10-01',
        ]);
        // What the feed wrote before, so its next sync is not its first.
        $gas = $this->ledger->transactions()->where('payee', 'Gas')->sole();
        $gas->forceFill(['source' => TransactionSource::Sync, 'external_id' => 'T1'])->save();
        RemoteTransaction::query()->forceCreate([
            'user_id' => $this->user->id, 'remote_account_id' => $remote->id, 'external_id' => 'T1', 'posted_on' => '2026-12-28',
            'transacted_on' => '2026-12-28', 'amount' => -50.00, 'payee' => 'Gas', 'state' => RemoteTransactionState::Written,
            'transaction_id' => $gas->id, 'last_seen_at' => now(),
        ]);

        return $remote;
    }

    public function test_a_fed_ledger_is_set_as_of_the_last_sync_so_the_next_one_counts(): void
    {
        $remote = $this->feed();
        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['day' => 'Dec 28', 'reported' => '800.00']);

        $this->save('800.00')->assertSessionHasNoErrors();
        $this->assertSame(800.0, $this->ledger->fresh()->clearedBalance());
        $this->assertSame('2026-12-28', $this->ledger->fresh()->balance_as_of->toDateString());

        // Lunch was not in the 800. The bank says 780 once it is.
        app(BankSyncer::class)->sync($remote->connection->fresh());
        $this->assertSame(780.0, $this->ledger->fresh()->clearedBalance());
    }

    public function test_a_feed_that_has_gone_quiet_is_synced_first(): void
    {
        $this->feed(['balance_as_of' => '2026-12-20 18:00:00']);

        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['needs_sync' => true, 'reported' => null]);
        $this->save('800.00')->assertSessionHasErrors(['bank_balance' => 'Your bank has not reported a balance lately. Sync it first.']);
        $this->assertSame('1000.00', $this->ledger->fresh()->starting_balance);
    }

    /** Cleared is 850 on the 28th, and the feed read 800 then. */
    private const NOTE = 'Your bank said $800.00 on Dec 28, $50.00 less than Cleared that day.';

    private function assertDrift(?string $note, string $why = ''): void
    {
        $this->assertSame($note, BankBalance::driftNote($this->ledger->fresh()), $why);
    }

    private function remoteRow(RemoteAccount $remote, RemoteTransactionState $state, float $amount, string $date = '2026-12-28'): RemoteTransaction
    {
        return RemoteTransaction::query()->forceCreate([
            'user_id' => $this->user->id, 'remote_account_id' => $remote->id, 'external_id' => 'R'.RemoteTransaction::query()->count(),
            'posted_on' => $state === RemoteTransactionState::Pending ? null : $date, 'transacted_on' => $date,
            'amount' => $amount, 'payee' => 'Shop', 'state' => $state, 'last_seen_at' => now(),
        ]);
    }

    public function test_reviewing_a_held_debit_before_setting_the_balance_counts_it_once(): void
    {
        $held = $this->remoteRow($this->feed(), RemoteTransactionState::Held, -50.00);
        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['held' => 1]);
        $this->post("/bank-review/{$held->id}", ['action' => 'add'])->assertSessionHasNoErrors();
        $this->assertSame(800.0, $this->ledger->fresh()->clearedBalance());
        $this->getJson("/accounts/{$this->ledger->id}/bank-balance")->assertJson(['held' => 0]);
        $this->save('800.00')->assertSessionHasNoErrors();
        $this->assertSame(800.0, $this->ledger->fresh()->clearedBalance());
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertSee('Setting the balance doesn’t add or remove transactions.');
    }

    public function test_the_header_says_when_the_bank_disagrees_and_stops_once_it_is_set(): void
    {
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertOk()->assertDontSee('Your bank said');
        $remote = $this->feed();

        $page = $this->get("/accounts/{$this->ledger->id}/ledger")->assertOk()->assertSee(self::NOTE);
        $page->assertDontSee('held transaction');
        $this->remoteRow($remote, RemoteTransactionState::Held, -50.00);
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertSee(self::NOTE)->assertSee('Review 1 held transaction first');

        $this->save('800.00')->assertSessionHasNoErrors();
        $this->assertDrift(null);
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertOk()->assertDontSee('Your bank said');
    }

    public function test_the_notice_follows_a_tick(): void
    {
        $this->feed(['balance' => 820.0]);
        $check = $this->ledger->transactions()->where('payee', 'Check 101')->sole();

        $this->putJson("/transactions/{$check->id}/status", ['cleared' => true])->assertOk()->assertJson(['bank_drift' => null]);
        $this->putJson("/transactions/{$check->id}/status", ['cleared' => false])->assertOk()
            ->assertJson(['bank_drift' => 'Your bank said $820.00 on Dec 28, $30.00 less than Cleared that day.']);
    }

    public function test_what_is_owed_reads_as_more_or_less(): void
    {
        $this->feed(['balance' => -250.0]);
        $this->ledger->update(['type' => AccountType::CreditCard, 'starting_balance' => -50.00]);
        $this->assertDrift('Your bank said you owe $250.00 on Dec 28, $50.00 more than Cleared that day.', 'more is owed');

        $this->ledger->update(['starting_balance' => -150.00]);
        $this->assertDrift('Your bank said you owe $250.00 on Dec 28, $50.00 less than Cleared that day.');

        RemoteAccount::query()->sole()->update(['balance' => 20.0]);
        $this->assertDrift('Your bank said $20.00 on Dec 28, $320.00 more than Cleared that day.', 'a card in credit');
    }

    public function test_pending_charges_and_later_rows_are_not_drift(): void
    {
        $remote = $this->feed();
        $pending = $this->remoteRow($remote, RemoteTransactionState::Pending, -50.00);
        $this->assertDrift(null, 'the bank counts its pending charge');

        $this->row('2026-12-29', -20.00, 'Lunch');
        $remote->update(['balance' => 780.0]);
        $this->assertDrift(null, 'and a row dated after the day it gave');

        $pending->delete();
        $this->assertDrift('Your bank said $780.00 on Dec 28, $70.00 less than Cleared that day.');
        $remote->update(['balance' => 830.0]);
        $this->assertDrift(null, 'the later row alone');
    }

    public function test_nothing_is_said_while_the_rows_may_be_incomplete(): void
    {
        $remote = $this->feed();
        $this->assertDrift(self::NOTE);

        $before = $this->remoteRow($remote, RemoteTransactionState::Staged, -5.00, '2026-09-01');
        $this->assertDrift(self::NOTE, 'a row from before the import start never arrives');
        $before->update(['posted_on' => '2026-12-28']);
        $this->assertDrift(null, 'a row is on its way');
        $before->delete();

        $connection = $remote->connection;
        foreach ([
            ['last_synced_at' => null], ['last_error' => 'The bank did not answer.'], ['status' => BankConnectionStatus::NeedsAttention],
        ] as $state) {
            $was = array_intersect_key($connection->getAttributes(), $state) + array_fill_keys(array_keys($state), null);
            $connection->forceFill($state)->save();
            $this->assertDrift(null, (string) array_key_first($state));
            $connection->forceFill($was)->save();
        }

        $this->assertDrift(self::NOTE);
        $remote->update(['balance_as_of' => '2026-12-20 18:00:00']);
        $this->assertDrift(null, 'stale');
        $remote->update(['balance_as_of' => '2026-12-28 18:00:00']);
        config()->set('finuoso.bank_sync.enabled', false);
        $this->assertDrift(null, 'bank sync is off');
    }
}
