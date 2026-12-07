<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Enums\RemoteTransactionState;
use App\Models\RemoteTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The reconnect-and-link rule in docs/bank-sync-rules.md: a connection is
 * repaired in place, a ledger has one live feed, and a dead connection's
 * ledgers can be taken over by its replacement.
 */
class BankConnectorTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private BankConnector $connector;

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
        $this->connector = app(BankConnector::class);
    }

    private function connectAndDiscover(string $token = 'tok'): BankConnection
    {
        $connection = $this->connector->connect($this->user, 'fake', ['setup_token' => $token]);
        $this->connector->discover($connection);

        return $connection;
    }

    public function test_connect_stores_the_grant_for_its_owner_and_discover_records_accounts(): void
    {
        $connection = $this->connectAndDiscover();

        $this->assertSame(['token' => 'tok'], $connection->fresh()->credentials);
        $this->assertSame($this->user->id, $connection->user_id);
        $this->assertSame(['ACT-1'], $connection->remoteAccounts()->pluck('external_id')->all());
    }

    public function test_a_provider_not_offered_is_refused_before_anything_is_claimed(): void
    {
        $this->fake->configured = false;

        $this->expectException(ConnectionRefused::class);
        try {
            $this->connector->connect($this->user, 'fake', ['setup_token' => 'tok']);
        } finally {
            $this->assertSame([], $this->fake->claims);
        }
    }

    /** A form rendered before a pivot collected the old provider's input; it must not reach the new one. */
    public function test_a_provider_still_served_but_no_longer_offered_takes_no_new_connections(): void
    {
        config()->set('finuoso.bank_sync.provider', 'something-else');

        $this->expectException(ConnectionRefused::class);
        try {
            $this->connector->connect($this->user, 'fake', ['setup_token' => 'tok']);
        } finally {
            $this->assertSame([], $this->fake->claims);
        }
    }

    /** The drain: a connection on a retiring provider stays repairable until its ledgers have moved. */
    public function test_a_connection_on_a_retiring_provider_can_still_be_reconnected(): void
    {
        $connection = $this->connectAndDiscover();
        $connection->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        config()->set('finuoso.bank_sync.provider', 'something-else');

        $this->connector->reconnect($connection, ['setup_token' => 'fresh']);

        $this->assertSame(BankConnectionStatus::Active, $connection->fresh()->status);

        config()->set('finuoso.bank_sync.providers.fake.enabled', false);
        $this->expectException(ConnectionRefused::class);
        $this->connector->reconnect($connection, ['setup_token' => 'again']);
    }

    /** A setup token works once, so the cap must refuse before the claim spends it. */
    public function test_the_connection_cap_refuses_before_the_token_is_spent(): void
    {
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), BankConnection::class => 1]);
        $this->connector->connect($this->user, 'fake', ['setup_token' => 'first']);

        try {
            $this->connector->connect($this->user, 'fake', ['setup_token' => 'second']);
            $this->fail('Expected the cap to refuse.');
        } catch (ValidationException) {
        }

        $this->assertSame(['first'], array_column($this->fake->claims, 'setup_token'));
    }

    public function test_reconnect_repairs_the_same_connection_and_keeps_its_links(): void
    {
        $connection = $this->connectAndDiscover();
        $ledger = Account::factory()->for($this->user)->create();
        $remote = $connection->remoteAccounts()->sole();
        $this->connector->link($remote, $ledger);
        $connection->forceFill(['status' => BankConnectionStatus::NeedsAttention, 'last_error' => 'Payment required'])->save();

        $this->connector->reconnect($connection, ['setup_token' => 'fresh']);

        $connection->refresh();
        $this->assertSame(BankConnectionStatus::Active, $connection->status);
        $this->assertNull($connection->last_error);
        $this->assertSame(['token' => 'fresh'], $connection->credentials);
        $this->assertSame($ledger->id, $remote->fresh()->account_id);
        $this->assertSame(1, BankConnection::query()->count());
    }

    public function test_a_refused_reconnect_leaves_the_connection_as_it_was(): void
    {
        $connection = $this->connectAndDiscover();

        try {
            $this->connector->reconnect($connection, ['setup_token' => 'bad']);
            $this->fail('Expected the claim to be refused.');
        } catch (ProviderAuthFailed) {
        }

        $this->assertSame(['token' => 'tok'], $connection->fresh()->credentials);
    }

    public function test_an_existing_ledger_with_nothing_in_the_banks_window_takes_everything_unless_told_otherwise(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20'));
        $remote = $this->connectAndDiscover()->remoteAccounts()->sole();
        $ledger = Account::factory()->for($this->user)->create();
        // History that stops before the oldest day the bank can send repeats nothing.
        $this->own($ledger, '2025-11-30', TransactionSource::Import);

        $this->assertSame(['2025-12-21', 'clear'], $this->suggested($remote, $ledger));
        $this->connector->link($remote, $ledger);
        $this->assertSame('2025-12-21', $remote->fresh()->sync_from->toDateString());

        $this->connector->link($remote, $ledger, CarbonImmutable::parse('2026-01-01'));
        $this->assertSame('2026-01-01', $remote->fresh()->sync_from->toDateString());
    }

    public function test_an_existing_ledger_with_its_own_rows_in_the_banks_window_picks_up_where_they_leave_off(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20'));
        $remote = $this->connectAndDiscover()->remoteAccounts()->sole();
        $ledger = Account::factory()->for($this->user)->create();
        $this->own($ledger, '2026-02-01', TransactionSource::Import);
        $this->own($ledger, '2026-03-05', TransactionSource::Manual);

        // The day after the newest, less the near-match window the duplicate tiers hold.
        $this->assertSame(['2026-03-03', 'ledger'], $this->suggested($remote, $ledger));

        // A row dated ahead of today never pushes the start into the future.
        $this->own($ledger, '2026-03-25', TransactionSource::Manual);
        $this->assertSame(['2026-03-20', 'ledger'], $this->suggested($remote, $ledger));
    }

    public function test_a_ledger_a_feed_wrote_into_still_hands_over_rather_than_reading_its_own_rows(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20'));
        $remote = $this->connectAndDiscover()->remoteAccounts()->sole();
        $ledger = Account::factory()->for($this->user)->create();
        $this->own($ledger, '2026-03-10', TransactionSource::Import);
        $this->own($ledger, '2026-02-10', TransactionSource::Sync);

        $this->assertSame(['2026-02-08', 'handover'], $this->suggested($remote, $ledger));
    }

    private function own(Account $ledger, string $date, TransactionSource $source): void
    {
        Transaction::factory()->create(['account_id' => $ledger->id, 'user_id' => $this->user->id, 'date' => $date, 'source' => $source]);
    }

    /** @return array{0: string, 1: string} */
    private function suggested(RemoteAccount $remote, Account $ledger): array
    {
        [$date, $why] = $this->connector->suggestedStart($remote->fresh(), $ledger);

        return [$date->toDateString(), $why];
    }

    public function test_a_ledger_a_live_feed_owns_cannot_be_taken(): void
    {
        $ledger = Account::factory()->for($this->user)->create();
        $first = $this->connectAndDiscover('one')->remoteAccounts()->sole();
        $this->connector->link($first, $ledger);
        $second = $this->connectAndDiscover('two')->remoteAccounts()->sole();

        $this->expectException(ConnectionRefused::class);
        $this->connector->link($second, $ledger);
    }

    public function test_a_dead_connections_ledger_moves_to_its_replacement(): void
    {
        $ledger = Account::factory()->for($this->user)->create();
        $old = $this->connectAndDiscover('one');
        $this->connector->link($old->remoteAccounts()->sole(), $ledger);
        $old->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        $replacement = $this->connectAndDiscover('two')->remoteAccounts()->sole();

        $this->connector->link($replacement, $ledger);

        $this->assertSame($ledger->id, $replacement->fresh()->account_id);
        $this->assertNull($old->remoteAccounts()->sole()->account_id);
    }

    public function test_another_users_ledger_is_refused(): void
    {
        $remote = $this->connectAndDiscover()->remoteAccounts()->sole();
        $theirs = Account::factory()->for(User::factory())->create();

        $this->expectException(ConnectionRefused::class);
        $this->connector->link($remote, $theirs);
    }

    public function test_disconnect_releases_links_wipes_the_credential_and_revokes_it(): void
    {
        $ledger = Account::factory()->for($this->user)->create();
        $connection = $this->connectAndDiscover();
        $this->connector->link($connection->remoteAccounts()->sole(), $ledger);

        $this->connector->disconnect($connection);

        $connection->refresh();
        $this->assertSame(BankConnectionStatus::Disconnected, $connection->status);
        $this->assertSame([], $connection->credentials);
        $this->assertNull(RemoteAccount::query()->sole()->account_id);
        $this->assertSame([['token' => 'tok']], $this->fake->revoked);
    }

    public function test_disconnect_deletes_every_row_it_never_wrote_and_keeps_the_written_ones(): void
    {
        $connection = $this->connectAndDiscover();
        $remote = $connection->remoteAccounts()->sole();
        foreach (RemoteTransactionState::cases() as $i => $state) {
            RemoteTransaction::query()->forceCreate([
                'user_id' => $this->user->id, 'remote_account_id' => $remote->id, 'external_id' => "T{$i}",
                'posted_on' => '2026-03-01', 'transacted_on' => '2026-03-01', 'amount' => -1, 'payee' => 'Shop',
                'state' => $state, 'last_seen_at' => now(),
            ]);
        }

        $this->connector->disconnect($connection);

        $this->assertSame(
            [RemoteTransactionState::Written],
            RemoteTransaction::query()->pluck('state')->unique()->values()->all(),
        );
        $this->assertSame(1, RemoteAccount::query()->count(), 'the bank accounts stay as the record');
    }
}
