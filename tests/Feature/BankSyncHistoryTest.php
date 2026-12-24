<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\BankSyncer;
use App\BankSync\ProviderRegistry;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The history rule (docs/bank-sync-rules.md): while a provider is still
 * gathering a new connection's history, a sync saves what it got but records
 * neither `fetched_from` nor `last_synced_at`, and tries again shortly, so the
 * older rows that arrive later are still inside the next window. Played the
 * way Plaid sends it: the latest days first, the older ones after.
 */
class BankSyncHistoryTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private Account $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = User::factory()->create();
        $this->ledger = Account::factory()->for($this->user)->create();
    }

    /** A linked connection whose provider so far holds only the last few days. */
    private function connection(): BankConnection
    {
        $connector = app(BankConnector::class);
        $connection = $connector->connect($this->user, 'fake', ['setup_token' => 'tok']);
        $connector->discover($connection);
        $connector->link($connection->remoteAccounts()->sole(), $this->ledger, CarbonImmutable::now()->subDays(80));

        $this->fake->posted('NEW-1', 'ACT-1', CarbonImmutable::now()->subDays(3)->toDateString(), -12.50, 'Cafe');
        $this->fake->posted('NEW-2', 'ACT-1', CarbonImmutable::now()->subDays(10)->toDateString(), -40.00, 'Grocer');

        return $connection->fresh();
    }

    /** What the provider finishes gathering a minute later. */
    private function olderRowsArrive(): void
    {
        $this->fake->posted('OLD-1', 'ACT-1', CarbonImmutable::now()->subDays(55)->toDateString(), -20.00, 'Hardware');
        $this->fake->posted('OLD-2', 'ACT-1', CarbonImmutable::now()->subDays(70)->toDateString(), 1500.00, 'Payroll');
    }

    public function test_a_sync_before_the_history_is_complete_saves_rows_but_records_nothing_and_comes_back(): void
    {
        Queue::fake();
        $connection = $this->connection();
        $this->fake->historyAnswers = [false];

        $report = app(BankSyncer::class)->sync($connection);

        $this->assertTrue($report->historyPending);
        $this->assertSame(2, $report->written, 'what arrived is saved');
        $connection->refresh();
        $this->assertNull($connection->fetched_from);
        $this->assertNull($connection->last_synced_at);
        $this->assertNull($connection->last_error, 'still arriving is not a failure');
        Queue::assertPushed(SyncBankConnection::class, fn (SyncBankConnection $job) => $job->bankConnection->is($connection)
            && CarbonImmutable::now()->diffInSeconds($job->delay) >= BankSyncer::HISTORY_RETRY_SECONDS - 5);

        $this->olderRowsArrive();
        $report = app(BankSyncer::class)->sync($connection);

        $this->assertFalse($report->historyPending);
        $this->assertSame(4, $this->ledger->transactions()->count(), 'the older rows were still inside the window');
        $connection->refresh();
        $this->assertNotNull($connection->fetched_from);
        $this->assertNotNull($connection->last_synced_at);

        // Recorded once complete, so it is never asked again.
        app(BankSyncer::class)->sync($connection, CarbonImmutable::now()->addHours(2));
        $this->assertSame(2, $this->fake->historyChecks);
    }

    public function test_without_the_rule_the_older_rows_would_be_lost(): void
    {
        // The control: a provider claiming completeness too early leaves the
        // older rows outside every later window. This is the failure the rule
        // exists for, pinned so the test above is known to test something.
        $connection = $this->connection();

        app(BankSyncer::class)->sync($connection);
        $this->olderRowsArrive();
        app(BankSyncer::class)->sync($connection->fresh(), CarbonImmutable::now()->addHours(2));

        $this->assertSame(2, $this->ledger->transactions()->count());
    }

    public function test_the_queued_sync_releases_itself_until_the_history_is_complete(): void
    {
        config()->set('queue.default', 'database');
        $connection = $this->connection();
        $this->fake->historyAnswers = [false, false];

        SyncBankConnection::dispatch($connection);
        $this->work();

        $this->assertSame(1, DB::table('jobs')->count(), 'one job, released: the engine\'s own retry is dropped by its uniqueness');
        $this->assertNull($connection->fresh()->last_synced_at);

        $this->travel(BankSyncer::HISTORY_RETRY_SECONDS + 1)->seconds();
        $this->work();
        $this->assertSame(2, $this->fake->historyChecks);
        $this->assertNull($connection->fresh()->last_synced_at);

        $this->olderRowsArrive();
        $this->travel(BankSyncer::HISTORY_RETRY_SECONDS + 1)->seconds();
        $this->work();

        $this->assertSame(3, $this->fake->historyChecks);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'releases are not failures');
        $this->assertNotNull($connection->fresh()->last_synced_at);
        $this->assertSame(4, $this->ledger->transactions()->count());
    }

    public function test_out_of_runs_the_job_ends_cleanly_and_the_connection_stays_due(): void
    {
        config()->set('queue.default', 'database');
        $connection = $this->connection();
        $this->fake->historyAnswers = array_fill(0, 20, false);

        SyncBankConnection::dispatch($connection);
        for ($i = 0; $i < 14; $i++) {
            $this->work();
            $this->travel(BankSyncer::HISTORY_RETRY_SECONDS + 1)->seconds();
        }

        $this->assertSame(12, $this->fake->historyChecks);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNull($connection->fresh()->last_synced_at, 'still due, so the schedule asks again');
    }

    public function test_the_card_says_older_transactions_are_still_coming_while_the_history_is_pending(): void
    {
        Queue::fake();
        $this->signIn($this->user);
        $connection = $this->connection();
        $this->get('/accounts')->assertSee('Not synced yet')->assertDontSee('Fetching older transactions');

        $this->fake->historyAnswers = [false];
        app(BankSyncer::class)->sync($connection);
        $this->get('/accounts')->assertSee('Fetching older transactions…')->assertDontSee('Not synced yet');

        $this->olderRowsArrive();
        app(BankSyncer::class)->sync($connection->fresh());
        $this->get('/accounts')->assertSee('Last synced')->assertDontSee('Fetching older transactions');
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);
    }
}
