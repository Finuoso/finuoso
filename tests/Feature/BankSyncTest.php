<?php

namespace Tests\Feature;

use App\BankSync\BankSyncer;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderRegistry;
use App\BankSync\ProviderTransaction;
use App\Contracts\AccountAccess;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeBankProvider;
use Tests\Support\ReadOnlyAccess;
use Tests\TestCase;

/**
 * The sync engine against a scripted provider: the staging, pending,
 * promotion and skip rules in docs/bank-sync-rules.md.
 */
class BankSyncTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private Account $account;

    private BankConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);

        $this->fake = new FakeBankProvider;
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));

        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create(['active' => true]);
        $this->connection = new BankConnection(['provider' => 'fake']);
        $this->connection->credentials = ['token' => 't'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        $this->fake->account('ACT-1');
    }

    private function link(?string $syncFrom = null): RemoteAccount
    {
        return RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-1', 'name' => 'Checking', 'account_id' => $this->account->id, 'sync_from' => $syncFrom,
        ]);
    }

    private function sync()
    {
        return app(BankSyncer::class)->sync($this->connection->fresh());
    }

    private function state(string $externalId): RemoteTransactionState
    {
        return RemoteTransaction::query()->where('external_id', $externalId)->sole()->state;
    }

    public function test_a_posted_row_is_written_to_the_linked_ledger_and_a_pending_one_is_not(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');
        $this->fake->pending('T2', 'ACT-1', '2026-03-19', -9.99, 'Streaming');

        $report = $this->sync();

        $this->assertSame(1, $report->written);
        $row = Transaction::query()->sole();
        $this->assertSame(['Corner Grocer', 'T1', TransactionSource::Sync, TransactionStatus::Cleared, $this->user->id],
            [$row->payee, $row->external_id, $row->source, $row->status, $row->user_id]);
        $this->assertSame(RemoteTransactionState::Written, $this->state('T1'));
        $this->assertSame($row->id, RemoteTransaction::query()->where('external_id', 'T1')->value('transaction_id'));
        $this->assertSame(RemoteTransactionState::Pending, $this->state('T2'));
        $this->assertNotNull($this->connection->fresh()->last_synced_at);
    }

    /**
     * Found against SimpleFIN's demo bridge, whose ids are timestamps shared
     * across accounts: ids are only unique within an account.
     */
    public function test_the_same_transaction_id_on_two_accounts_is_two_transactions(): void
    {
        $this->link();
        $this->fake->account('ACT-2', 'Savings');
        $this->fake->posted('1790125003', 'ACT-1', '2026-03-10', -110.00, 'Bait shop');
        $this->fake->posted('1790125003', 'ACT-2', '2026-03-10', 25.00, 'Interest');

        $report = $this->sync();

        $this->assertSame(2, $report->fetched);
        $this->assertSame(2, RemoteTransaction::query()->where('external_id', '1790125003')->count());
        $this->assertSame(1, $report->written);
    }

    public function test_syncing_again_writes_nothing_twice(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');

        $this->sync();
        $again = $this->sync();

        $this->assertSame(0, $again->written);
        $this->assertSame(0, $again->held);
        $this->assertSame(1, Transaction::query()->count());
        $this->assertSame(1, RemoteTransaction::query()->count());
    }

    public function test_a_pending_row_that_posts_is_written_once_it_does(): void
    {
        $this->link();
        $this->fake->pending('T1', 'ACT-1', '2026-03-18', -9.99, 'Streaming');
        $this->sync();
        $this->assertSame(0, Transaction::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-03-21 12:00:00'));
        $this->fake->replace('T1', null);
        $this->fake->posted('T1', 'ACT-1', '2026-03-19', -9.99, 'Streaming');
        $this->sync();

        $this->assertSame('2026-03-19', Transaction::query()->sole()->date->toDateString());
        $this->assertSame(RemoteTransactionState::Written, $this->state('T1'));
    }

    public function test_a_pending_row_the_provider_stops_reporting_vanishes(): void
    {
        $this->link();
        $this->fake->pending('T1', 'ACT-1', '2026-03-18', -9.99, 'Hold at the pump');
        $this->sync();

        $this->fake->replace('T1', null);
        $report = $this->sync();

        $this->assertSame(1, $report->vanished);
        $this->assertSame(RemoteTransactionState::Vanished, $this->state('T1'));
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_a_row_already_imported_from_a_csv_is_held_not_written(): void
    {
        $this->link();
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-10', 'payee' => 'Corner Grocer', 'amount' => -42.10, 'source' => TransactionSource::Import,
        ]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');

        $report = $this->sync();

        $this->assertSame([0, 1], [$report->written, $report->held]);
        $this->assertSame(RemoteTransactionState::Held, $this->state('T1'));
        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_a_hand_typed_near_match_is_held_too(): void
    {
        $this->link();
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Rent (typed by hand)', 'amount' => -1500,
        ]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-03', -1500.00, 'ACH LANDLORD LLC');

        $this->sync();

        $this->assertSame(RemoteTransactionState::Held, $this->state('T1'));
    }

    public function test_a_deleted_synced_row_stays_deleted(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');
        $this->sync();

        Transaction::query()->sole()->delete();
        $this->sync();

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(RemoteTransactionState::Written, $this->state('T1'));
        $this->assertNull(RemoteTransaction::query()->value('transaction_id'));
    }

    public function test_rows_before_sync_from_and_rows_on_an_unlinked_account_stay_staged(): void
    {
        $this->link('2026-03-05');
        $this->fake->account('ACT-2', 'Savings');
        $this->fake->posted('T1', 'ACT-1', '2026-03-01', -10.00, 'Before the cutoff');
        $this->fake->posted('T2', 'ACT-2', '2026-03-10', -20.00, 'Unlinked feed');

        $this->sync();

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(RemoteTransactionState::Staged, $this->state('T1'));
        $this->assertSame(RemoteTransactionState::Staged, $this->state('T2'));
        $this->assertSame(2, RemoteAccount::query()->count());
    }

    public function test_an_account_that_never_fed_a_ledger_keeps_only_the_retention_window(): void
    {
        // The unlinked-retention rule: a Bridge reports every bank behind it,
        // including the ones its owner chose never to link.
        config()->set('finuoso.bank_sync.unlinked_retention_days', 30);
        $this->link('2026-01-01');
        $this->fake->account('ACT-2', 'Spouse checking');
        $this->fake->posted('OLD-LINKED', 'ACT-1', '2026-01-15', -5.00, 'Linked, old');
        $this->fake->posted('OLD', 'ACT-2', '2026-02-01', -10.00, 'Unlinked, old');
        $this->fake->pending('OLD-PENDING', 'ACT-2', '2026-02-02', -11.00, 'Unlinked, old, pending');
        $this->fake->posted('NEW', 'ACT-2', '2026-03-10', -20.00, 'Unlinked, recent');

        $this->sync();

        $this->assertFalse(RemoteTransaction::query()->where('external_id', 'OLD')->exists());
        $this->assertFalse(RemoteTransaction::query()->where('external_id', 'OLD-PENDING')->exists());
        $this->assertSame(RemoteTransactionState::Staged, $this->state('NEW'));
        $this->assertTrue(RemoteTransaction::query()->where('external_id', 'OLD-LINKED')->exists(), 'a linked feed is never pruned');

        $unlinked = RemoteAccount::query()->where('external_id', 'ACT-2')->sole();
        $this->assertSame('2026-02-18', $unlinked->availableFrom()->toDateString(), 'Import from never offers what was pruned');
    }

    public function test_an_unlinked_account_that_once_fed_a_ledger_keeps_its_rows(): void
    {
        // Its staged history is what a relink writes from the handover start,
        // so the window holds it to nothing.
        config()->set('finuoso.bank_sync.unlinked_retention_days', 30);
        $remote = $this->link('2026-03-01');
        $this->fake->posted('WRITTEN', 'ACT-1', '2026-03-10', -5.00, 'Written');
        $this->fake->posted('BEFORE', 'ACT-1', '2026-02-15', -6.00, 'Before its start date');
        $this->sync();
        $this->assertSame(RemoteTransactionState::Written, $this->state('WRITTEN'));
        $this->assertSame(RemoteTransactionState::Staged, $this->state('BEFORE'));

        $remote->forceFill(['account_id' => null])->save();
        $this->travelTo(CarbonImmutable::parse('2026-05-01 12:00:00'));
        $this->sync();

        $this->assertSame(RemoteTransactionState::Staged, $this->state('BEFORE'));
        $this->assertFalse($remote->fresh()->neverFed());
    }

    public function test_synced_rows_take_the_users_rules_and_a_provider_category_name(): void
    {
        $this->link();
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create(['pattern' => 'AMAZON', 'match_field' => RuleMatchField::Payee]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -19.99, 'AMAZON.COM*A1B2');
        $this->fake->posted('T2', 'ACT-1', '2026-03-11', -42.10, 'Corner Grocer', hint: 'Groceries');

        $this->sync();

        $this->assertSame($shopping->id, Transaction::query()->where('external_id', 'T1')->value('category_id'));
        $this->assertSame($groceries->id, Transaction::query()->where('external_id', 'T2')->value('category_id'));
    }

    public function test_provider_text_is_cleaned_once_for_every_provider(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -5.00, "=HYPERLINK(\"x\")\n".str_repeat('A', 200));

        $this->sync();

        $payee = Transaction::query()->value('payee');
        $this->assertSame(120, mb_strlen($payee));
        $this->assertStringStartsNotWith('=', $payee);
        $this->assertStringNotContainsString("\n", $payee);
    }

    public function test_the_first_sync_reaches_back_the_initial_history_and_later_ones_overlap(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 30);
        config()->set('finuoso.bank_sync.overlap_days', 10);

        $this->sync();
        $this->travelTo(CarbonImmutable::parse('2026-03-22 12:00:00'));
        $this->sync();

        $this->assertSame('2026-02-18', $this->fake->fetches[0]['from']);
        $this->assertSame('2026-03-10', $this->fake->fetches[1]['from']);
    }

    public function test_history_never_asked_for_is_filled_in_once(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 30);
        config()->set('finuoso.bank_sync.overlap_days', 10);
        $this->sync();
        $this->assertSame('2026-02-18', $this->connection->fresh()->fetched_from->toDateString());

        // The setting is raised after this connection's first sync.
        config()->set('finuoso.bank_sync.initial_history_days', 90);
        $this->fake->posted('OLD', 'ACT-1', '2026-01-05', -9.00, 'Old Bakery');
        $this->travelTo(CarbonImmutable::parse('2026-03-21 12:00:00'));
        $this->sync();

        $this->assertSame('2025-12-22', $this->fake->fetches[1]['from']);
        $this->assertSame('2025-12-22', $this->connection->fresh()->fetched_from->toDateString());
        $this->assertSame(1, RemoteTransaction::query()->where('external_id', 'OLD')->count());

        // Once filled, the next sync is the ordinary overlap again.
        $before = count($this->fake->fetches);
        $this->travelTo(CarbonImmutable::parse('2026-03-22 12:00:00'));
        $this->sync();
        $this->assertSame('2026-03-11', $this->fake->fetches[$before]['from']);
    }

    public function test_a_full_history_window_stays_inside_the_providers_limit(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 90);

        $this->sync();

        // From the start of Dec 20 to midday Mar 20 is 90 days and twelve hours,
        // which SimpleFIN caps with a warning; the first whole day inside is Dec 21.
        $from = CarbonImmutable::parse($this->fake->fetches[0]['from']);
        $this->assertSame('2025-12-21', $from->toDateString());
        $this->assertLessThanOrEqual(90, $from->diffInDays(CarbonImmutable::now()));
    }

    public function test_a_window_wider_than_the_provider_allows_is_chunked(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 30);
        $this->fake->capabilities = new ProviderCapabilities(true, maxWindowDays: 14, maxHistoryDays: 90, minIntervalMinutes: 60, revocable: false);

        $this->sync();

        $this->assertSame(['2026-02-18', '2026-03-04', '2026-03-18'], array_column($this->fake->fetches, 'from'));
    }

    public function test_a_dead_credential_needs_attention_and_does_not_throw(): void
    {
        $this->fake->failWith = new ProviderAuthFailed('The bank asked to re-authenticate.');

        $report = $this->sync();

        $this->assertFalse($report->succeeded());
        $connection = $this->connection->fresh();
        $this->assertSame(BankConnectionStatus::NeedsAttention, $connection->status);
        $this->assertSame('The bank asked to re-authenticate.', $connection->last_error);
        $this->assertStringContainsString('Needs attention', $this->sync()->skipped);
    }

    public function test_a_billing_lapse_is_recorded_but_the_connection_stays_active_to_retry(): void
    {
        $this->fake->failWith = new ProviderPaymentRequired('The Bridge subscription needs payment.');

        $report = $this->sync();

        $this->assertFalse($report->succeeded());
        $connection = $this->connection->fresh();
        $this->assertSame(BankConnectionStatus::Active, $connection->status);
        $this->assertSame('The Bridge subscription needs payment.', $connection->last_error);
        $this->assertTrue($this->sync()->succeeded());
        $this->assertNull($this->connection->fresh()->last_error);
    }

    public function test_an_unreachable_provider_is_recorded_and_rethrown_for_the_job_to_retry(): void
    {
        $this->fake->failWith = new ProviderUnavailable('Bridge timed out.');

        try {
            $this->sync();
            $this->fail('Expected the failure to be rethrown.');
        } catch (ProviderUnavailable) {
        }

        $connection = $this->connection->fresh();
        $this->assertSame(BankConnectionStatus::Active, $connection->status);
        $this->assertSame('Bridge timed out.', $connection->last_error);
    }

    public function test_the_row_quota_parks_the_rows_and_flags_the_connection(): void
    {
        $this->link();
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), Transaction::class => 1]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -1.00, 'One');
        $this->fake->posted('T2', 'ACT-1', '2026-03-11', -2.00, 'Two');

        $this->sync();

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(BankConnectionStatus::NeedsAttention, $this->connection->fresh()->status);
        $this->assertSame(RemoteTransactionState::Staged, $this->state('T1'));
    }

    /**
     * The staging half of the row quota. Refused inside mirror(), it escaped the
     * engine: the job failed on every scheduled run, since nothing changed
     * between them, and AlertOnFailedJob heard about a full account.
     */
    public function test_a_quota_refusal_while_staging_flags_the_connection_rather_than_failing_the_job(): void
    {
        $this->link();
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), RemoteTransaction::class => 1]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -1.00, 'One');
        $this->fake->posted('T2', 'ACT-1', '2026-03-11', -2.00, 'Two');

        $report = $this->sync();

        $this->assertFalse($report->succeeded());
        $this->assertSame(0, RemoteTransaction::query()->count());
        $connection = $this->connection->fresh();
        $this->assertSame(BankConnectionStatus::NeedsAttention, $connection->status);
        $this->assertStringContainsString('limit', $connection->last_error);
    }

    /**
     * One row a column cannot hold used to roll back the whole mirror, and the
     * provider sends it again on the next sync — a connection stopped for good
     * by a single value.
     */
    public function test_a_row_the_ledger_cannot_hold_is_dropped_with_a_warning_and_the_rest_sync(): void
    {
        $this->link();
        $this->fake->posted('GOOD', 'ACT-1', '2026-03-10', -5.00, 'Corner Grocer');
        $this->fake->posted('INF', 'ACT-1', '2026-03-10', INF, 'Overflow');
        $this->fake->posted('NAN', 'ACT-1', '2026-03-10', NAN, 'Not a number');
        $this->fake->posted('HUGE', 'ACT-1', '2026-03-10', 1e12, 'Past DECIMAL(12,2)');
        $this->fake->posted(str_repeat('L', 101), 'ACT-1', '2026-03-10', -1.00, 'Id past its column');
        $this->fake->transactions[] = new ProviderTransaction('NODATE', 'ACT-1', null, null, -1.00, 'Posted, but no date', null, null, false);

        $report = $this->sync();

        $this->assertSame(['GOOD'], RemoteTransaction::query()->pluck('external_id')->all());
        $this->assertSame(1, $report->written);
        $this->assertStringContainsString('5 transactions', $this->connection->fresh()->last_error);
        $this->assertTrue($this->sync()->succeeded(), 'the next sync is not stuck on them');
    }

    public function test_a_balance_the_ledger_cannot_hold_reads_as_unknown(): void
    {
        $this->fake->accounts = [new ProviderAccount('ACT-1', 'Checking', 'Fake Bank', 'USD', INF, 1e13, CarbonImmutable::now())];

        $this->assertTrue($this->sync()->succeeded());

        $remote = RemoteAccount::query()->sole();
        $this->assertSame([null, null], [$remote->balance, $remote->available_balance]);
    }

    /**
     * The job's ShouldBeUnique spaces only the queue; Sync now runs inline
     * beside it, and two walks of one connection race on every staged row.
     */
    public function test_a_connection_already_syncing_is_not_synced_again_at_the_same_time(): void
    {
        $lock = BankSyncer::lock($this->connection);
        $lock->get();

        $this->assertSame('a sync is already running', $this->sync()->skipped);
        $this->assertSame([], $this->fake->fetches);

        $lock->release();
        $this->fake->failWith = new ProviderUnavailable('Bridge timed out.');
        try {
            $this->sync();
        } catch (ProviderUnavailable) {
        }
        $this->assertTrue($this->sync()->succeeded(), 'a rethrown failure releases the lock');
    }

    public function test_nothing_syncs_while_accounts_are_off_or_the_user_is_suspended_or_the_feature_is_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->assertSame('Accounts are turned off', $this->sync()->skipped);

        $this->user->settings()->update(['accounts_enabled' => true]);
        $this->user->forceFill(['suspended_at' => now()])->save();
        $this->assertSame('the account is suspended', $this->sync()->skipped);

        $this->user->forceFill(['suspended_at' => null])->save();
        config()->set('finuoso.bank_sync.enabled', false);
        $this->assertSame('bank sync is turned off', $this->sync()->skipped);

        $this->assertSame([], $this->fake->fetches);
    }

    /**
     * Switching a provider off has to stop its existing connections, not only
     * new ones — or they keep syncing every six hours, and once the operator
     * also removes its credentials every sync fails as the *user's* problem.
     * Nothing is changed on the connection, so switching back resumes it.
     */
    public function test_a_connection_through_a_provider_no_longer_served_is_skipped(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');

        config()->set('finuoso.bank_sync.providers.fake.enabled', false);
        $this->assertSame('Fake Bank is no longer served on this server', $this->sync()->skipped);

        config()->set('finuoso.bank_sync.providers.fake.enabled', true);
        $this->fake->configured = false;
        $this->assertSame('Fake Bank is no longer served on this server', $this->sync()->skipped);

        $this->assertSame([], $this->fake->fetches);
        $this->assertSame(BankConnectionStatus::Active, $this->connection->fresh()->status);

        $this->fake->configured = true;
        $this->assertSame(1, $this->sync()->written);
    }

    /** The drain: a pivot to another provider must not stop every user's sync at once. */
    public function test_a_connection_on_a_retiring_provider_keeps_syncing(): void
    {
        $this->link();
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -42.10, 'Corner Grocer');
        config()->set('finuoso.bank_sync.provider', 'something-else');

        $this->assertSame(1, $this->sync()->written);
    }

    public function test_the_command_queues_only_connections_that_are_due(): void
    {
        Queue::fake();
        $recent = new BankConnection(['provider' => 'fake', 'last_synced_at' => now()->subMinutes(5)]);
        $recent->credentials = [];
        $recent->forceFill(['user_id' => $this->user->id])->save();

        $this->artisan('finuoso:bank-sync')->assertSuccessful();

        Queue::assertPushed(SyncBankConnection::class, 1);
        Queue::assertPushed(SyncBankConnection::class, fn ($job) => $job->bankConnection->is($this->connection));
    }

    public function test_the_command_skips_a_read_only_account(): void
    {
        // A lapsed account keeps what it has but stops gathering more: the
        // scheduled sync is a write made on its behalf. docs/access-rules.md.
        Queue::fake();
        $other = User::factory()->create();
        $theirs = new BankConnection(['provider' => 'fake']);
        $theirs->credentials = [];
        $theirs->forceFill(['user_id' => $other->id])->save();
        $this->app->instance(AccountAccess::class, new ReadOnlyAccess([$this->user->id]));

        $this->artisan('finuoso:bank-sync')->assertSuccessful();

        Queue::assertPushed(SyncBankConnection::class, 1);
        Queue::assertPushed(SyncBankConnection::class, fn ($job) => $job->bankConnection->is($theirs));
    }

    public function test_a_connection_synced_just_after_the_last_tick_is_due_at_the_next_one(): void
    {
        // The job stamps last_synced_at seconds after the tick that queued it,
        // so at the next tick it is a few seconds short of the full interval.
        Queue::fake();
        // The fake provider's interval is 60 minutes.
        $this->connection->forceFill(['last_synced_at' => now()->subMinutes(59)])->save();

        $this->artisan('finuoso:bank-sync')->assertSuccessful();

        Queue::assertPushed(SyncBankConnection::class, 1);
    }

    public function test_a_connection_synced_well_short_of_the_interval_is_not_due(): void
    {
        Queue::fake();
        $this->connection->forceFill(['last_synced_at' => now()->subMinutes(20)])->save();

        $this->artisan('finuoso:bank-sync')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_a_job_that_fails_unexpectedly_says_so_on_the_connection(): void
    {
        (new SyncBankConnection($this->connection))->failed(new \RuntimeException('SQLSTATE secret detail'));

        $this->connection->refresh();
        $this->assertSame(BankSyncer::UNEXPECTED_FAILURE, $this->connection->last_error);
        $this->assertNotNull($this->connection->last_error_at);
    }

    public function test_a_provider_that_stayed_down_keeps_the_message_already_recorded(): void
    {
        $this->connection->forceFill(['last_error' => 'SimpleFIN answered with HTTP 503.', 'last_error_at' => now()])->save();

        (new SyncBankConnection($this->connection))->failed(new ProviderUnavailable('SimpleFIN answered with HTTP 503.'));

        $this->assertSame('SimpleFIN answered with HTTP 503.', $this->connection->refresh()->last_error);
    }

    public function test_the_command_does_nothing_while_the_feature_is_off(): void
    {
        Queue::fake();
        config()->set('finuoso.bank_sync.enabled', false);

        $this->artisan('finuoso:bank-sync')->assertSuccessful();

        Queue::assertNothingPushed();
    }
}
