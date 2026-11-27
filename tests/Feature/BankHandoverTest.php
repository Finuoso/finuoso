<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\BankSyncer;
use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Import\LedgerWriter;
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
 * The handover rule and the drain in docs/bank-sync-rules.md, end to end: a
 * ledger moving to a new feed loses no days and doubles no rows, and during a
 * pivot it can move while the old connection is still live.
 *
 * Two providers: "old", being retired, and "fake", the one offered.
 */
class BankHandoverTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $old;

    private FakeBankProvider $new;

    private User $user;

    private Account $ledger;

    private BankConnector $connector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['old' => ['enabled' => true], 'fake' => ['enabled' => true]]);

        $this->old = new class extends FakeBankProvider
        {
            public function key(): string
            {
                return 'old';
            }
        };
        $this->new = new FakeBankProvider;
        $this->app->instance($this->old::class, $this->old);
        $this->app->instance(FakeBankProvider::class, $this->new);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['old' => $this->old::class, 'fake' => FakeBankProvider::class]));

        $this->user = User::factory()->create();
        $this->ledger = Account::factory()->for($this->user)->create(['active' => true, 'name' => 'Checking']);
        $this->connector = app(BankConnector::class);
    }

    private function connection(string $provider, string $account = 'ACT-1'): BankConnection
    {
        $connection = new BankConnection(['provider' => $provider]);
        $connection->credentials = ['token' => $provider];
        $connection->forceFill(['user_id' => $this->user->id])->save();
        RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => $account, 'name' => "{$provider} {$account}",
        ]);

        return $connection;
    }

    private function remote(BankConnection $connection): RemoteAccount
    {
        return $connection->remoteAccounts()->orderBy('id')->firstOrFail();
    }

    /** The old feed has written up to 2026-03-05, then stopped. */
    private function oldFeedStoppedOnTheFifth(): BankConnection
    {
        $old = $this->connection('old');
        $this->old->account('ACT-1');
        $this->old->posted('O1', 'ACT-1', '2026-03-01', -20.00, 'Cafe');
        $this->old->posted('O2', 'ACT-1', '2026-03-04', -42.10, 'CORNER GROCER #12');
        $this->old->posted('O3', 'ACT-1', '2026-03-05', -9.99, 'STREAMING CO');
        $this->connector->link($this->remote($old), $this->ledger, CarbonImmutable::parse('2026-03-01'));
        $this->assertSame(3, app(BankSyncer::class)->sync($old->fresh())->written);

        return $old;
    }

    public function test_a_ledger_moved_to_a_new_feed_picks_up_where_the_old_one_stopped(): void
    {
        $old = $this->oldFeedStoppedOnTheFifth();
        $old->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();

        $new = $this->connection('fake');
        $this->new->account('ACT-1');
        // The same two last rows the old feed wrote, as another provider words them.
        $this->new->posted('N1', 'ACT-1', '2026-03-04', -42.10, 'Corner Grocer');
        $this->new->posted('N2', 'ACT-1', '2026-03-05', -9.99, 'Streaming Co');
        // What the old feed never delivered: after its last sync, before today.
        $this->new->posted('N3', 'ACT-1', '2026-03-08', -61.25, 'Hardware Store');
        $this->new->posted('N4', 'ACT-1', '2026-03-15', 2500.00, 'Payroll');

        $this->connector->link($this->remote($new), $this->ledger);

        $this->assertSame('2026-03-03', $this->remote($new)->sync_from->toDateString(),
            'the day after the newest row, less the near-match window');

        $report = app(BankSyncer::class)->sync($new->fresh());

        $this->assertSame(2, $report->written, 'the undelivered days are written, not lost');
        $this->assertSame(2, $report->held, 'the overlap is held, not doubled');
        $this->assertSame(
            ['N3', 'N4'],
            Transaction::query()->where('account_id', $this->ledger->id)->whereIn('external_id', ['N1', 'N2', 'N3', 'N4'])->orderBy('date')->pluck('external_id')->all(),
        );
        $this->assertSame(RemoteTransactionState::Held, RemoteTransaction::query()->where('external_id', 'N1')->sole()->state);
    }

    /** A connection dead for longer than the first window would otherwise reach. */
    public function test_a_feed_that_has_written_nothing_is_fetched_back_to_its_start(): void
    {
        config()->set('finuoso.bank_sync.initial_history_days', 30);
        (new LedgerWriter)->write($this->ledger, [
            ['date' => '2026-01-05', 'payee' => 'Cafe', 'memo' => null, 'amount' => -20.0, 'category_id' => null, 'external_id' => 'O1'],
        ], TransactionSource::Sync);

        $new = $this->connection('fake');
        $this->new->account('ACT-1');
        $this->new->posted('N1', 'ACT-1', '2026-01-20', -61.25, 'Hardware Store');
        $this->connector->link($this->remote($new), $this->ledger);

        $report = app(BankSyncer::class)->sync($new->fresh());

        $this->assertSame('2026-01-03', $this->new->fetches[0]['from']);
        $this->assertSame(1, $report->written);

        $before = count($this->new->fetches);
        app(BankSyncer::class)->sync($new->fresh(), CarbonImmutable::now()->addHours(6));
        $this->assertSame('2026-03-10', $this->new->fetches[$before]['from'], 'once the feed has written, the ordinary window resumes');
    }

    public function test_a_handover_never_starts_after_today(): void
    {
        (new LedgerWriter)->write($this->ledger, [
            ['date' => '2026-03-25', 'payee' => 'Dated ahead', 'memo' => null, 'amount' => -1.0, 'category_id' => null, 'external_id' => 'O1'],
        ], TransactionSource::Sync);

        $this->assertSame('2026-03-20', $this->connector->handoverFrom($this->ledger)->toDateString());
    }

    /** Found driving the Accounts page: Save pressed again on an unchanged link. */
    public function test_re_saving_a_link_keeps_its_own_start(): void
    {
        $old = $this->oldFeedStoppedOnTheFifth();

        $this->connector->link($this->remote($old), $this->ledger);

        $this->assertSame('2026-03-01', $this->remote($old)->sync_from->toDateString());
    }

    public function test_an_explicit_start_still_wins_over_the_handover(): void
    {
        $this->oldFeedStoppedOnTheFifth()->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        $new = $this->connection('fake');

        $this->connector->link($this->remote($new), $this->ledger, CarbonImmutable::parse('2026-03-18'));

        $this->assertSame('2026-03-18', $this->remote($new)->sync_from->toDateString());
    }

    /** The drain: one ledger moves while the old connection keeps syncing the rest. */
    public function test_a_live_feed_on_a_retiring_provider_gives_its_ledger_to_the_offered_one(): void
    {
        $old = $this->oldFeedStoppedOnTheFifth();
        $savings = Account::factory()->for($this->user)->create(['active' => true, 'name' => 'Savings']);
        $this->old->account('ACT-2', 'Savings');
        RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $old->id,
            'external_id' => 'ACT-2', 'name' => 'old ACT-2', 'account_id' => $savings->id, 'sync_from' => '2026-03-01',
        ]);
        $new = $this->connection('fake');

        $this->assertFalse($this->connector->keeps($this->remote($old), $this->remote($new)));
        $this->connector->link($this->remote($new), $this->ledger);

        $this->assertSame($this->ledger->id, $this->remote($new)->account_id);
        $this->assertNull($this->remote($old)->account_id);
        $this->assertSame('2026-03-03', $this->remote($new)->sync_from->toDateString());

        $this->old->posted('O4', 'ACT-2', '2026-03-19', 5.00, 'Interest');
        $this->assertSame(1, app(BankSyncer::class)->sync($old->fresh(), CarbonImmutable::now()->addHours(6))->written,
            'the old connection still feeds the ledger it kept');
        $this->assertSame(BankConnectionStatus::Active, $old->fresh()->status);
    }

    public function test_a_draining_connection_with_nothing_left_linked_stops_syncing(): void
    {
        $old = $this->oldFeedStoppedOnTheFifth();
        $this->connector->link($this->remote($this->connection('fake')), $this->ledger);
        $fetches = count($this->old->fetches);

        $report = app(BankSyncer::class)->sync($old->fresh(), CarbonImmutable::now()->addHours(6));

        $this->assertSame('its accounts have all moved to another feed', $report->skipped);
        $this->assertCount($fetches, $this->old->fetches);
    }

    public function test_a_live_feed_keeps_its_ledger_against_anything_but_the_offered_provider(): void
    {
        $this->oldFeedStoppedOnTheFifth();
        $sibling = $this->connection('old', 'ACT-9');

        $this->expectException(ConnectionRefused::class);
        $this->connector->link($this->remote($sibling), $this->ledger);
    }

    public function test_a_live_feed_on_the_offered_provider_keeps_its_ledger(): void
    {
        config()->set('finuoso.bank_sync.provider', 'old');
        $this->oldFeedStoppedOnTheFifth();
        $new = $this->connection('fake');

        $this->expectException(ConnectionRefused::class);
        $this->connector->link($this->remote($new), $this->ledger);
    }
}
