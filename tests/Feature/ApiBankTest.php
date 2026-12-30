<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Contracts\AccountAccess;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AccessLevel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The bank half of /api/v1: the held-review list and its answers, the
 * connections, and Sync now. What each decision does to the ledger is
 * BankReviewTest's; this is what a phone is told. docs/api-rules.md.
 */
class ApiBankTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private string $token;

    private BankConnection $connection;

    private Account $ledger;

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

        [$this->user, $this->token] = $this->apiToken();
        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        $this->ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id, 'external_id' => 'ACT-1',
            'name' => 'Everyday Checking', 'account_id' => $this->ledger->id, 'sync_from' => '2026-03-01',
        ]);
    }

    private function api(string $method, string $uri, array $data = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))->json($method, '/api/v1'.$uri, $data);
    }

    private function sync(): TestResponse
    {
        return $this->api('POST', "/bank-connections/{$this->connection->id}/sync");
    }

    /** @return array{0: Transaction, 1: RemoteTransaction} a typed row, and the bank row held for resembling it */
    private function holdOne(): array
    {
        $typed = $this->ledger->transactions()->forceCreate(['user_id' => $this->user->id, 'account_id' => $this->ledger->id,
            'date' => '2026-03-10', 'payee' => 'Rent (typed)', 'amount' => -900.00, 'source' => TransactionSource::Manual]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -900.00, 'PROPERTY MGMT LLC');
        $this->fake->posted('T2', 'ACT-1', '2026-03-13', -42.50, 'Corner Grocer');
        $this->sync()->assertOk()->assertExactJson(['data' => ['finished' => true, 'written' => 1, 'held' => 1, 'history_pending' => false]]);

        return [$typed, RemoteTransaction::query()->where('external_id', 'T1')->firstOrFail()];
    }

    public function test_the_review_lists_a_held_row_beside_the_one_it_resembles_and_counts_it(): void
    {
        [$typed, $held] = $this->holdOne();

        $this->api('GET', '/bank-review')->assertOk()
            ->assertJsonCount(1, 'data.held')
            ->assertJsonPath('data.held.0.id', $held->id)
            ->assertJsonPath('data.held.0.account_id', $this->ledger->id)
            ->assertJsonPath('data.held.0.date', '2026-03-12')
            ->assertJsonPath('data.held.0.amount', '-900.00')
            ->assertJsonPath('data.held.0.match.id', $typed->id)
            ->assertJsonPath('data.held.0.resembles', null)
            ->assertJsonPath('data.dismissed', [])
            ->assertJsonPath('data.unreachable', 0);
        $this->api('GET', '/counts')->assertOk()
            ->assertJsonPath('data.held', 1)
            ->assertJsonPath('data.accounts.0.held', 1);
    }

    public function test_the_same_one_pairs_and_unpair_takes_it_back(): void
    {
        [$typed, $held] = $this->holdOne();
        $before = $this->ledger->transactions()->count();

        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $typed->id])->assertOk()
            ->assertJsonPath('data.state', 'written')
            ->assertJsonPath('data.transaction.id', $typed->id);
        $this->assertSame($before, $this->ledger->transactions()->count());
        $this->api('GET', '/bank-review')->assertJsonPath('data.held', [])
            ->assertJsonPath('data.paired.0.id', $held->id)
            ->assertJsonPath('data.paired.0.transaction.id', $typed->id);

        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'unpair'])->assertOk()
            ->assertJsonPath('data.state', 'held')
            ->assertJsonPath('data.transaction', null);
    }

    public function test_add_writes_one_row_and_a_repeat_says_it_was_already_answered(): void
    {
        [, $held] = $this->holdOne();
        $before = $this->ledger->transactions()->count();

        $made = $this->api('POST', "/bank-review/{$held->id}", ['action' => 'add'])->assertOk()
            ->assertJsonPath('data.transaction.payee', 'PROPERTY MGMT LLC')
            ->assertJsonPath('data.transaction.source', 'sync');
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'add'])
            ->assertUnprocessable()->assertJsonPath('code', 'already_answered');
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'])->assertJsonPath('code', 'already_answered');

        $this->assertSame($before + 1, $this->ledger->transactions()->count());
        $this->api('GET', '/transactions/'.$made->json('data.transaction.id'))->assertOk();
    }

    public function test_dismiss_and_restore(): void
    {
        [, $held] = $this->holdOne();

        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'])->assertOk()->assertJsonPath('data.state', 'dismissed');
        $this->api('GET', '/bank-review')->assertJsonPath('data.dismissed.0.id', $held->id);
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'restore'])->assertOk()->assertJsonPath('data.state', 'held');
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'restore'])->assertJsonPath('code', 'already_answered');
    }

    public function test_a_wrong_pairing_is_a_validation_error_and_not_already_answered(): void
    {
        [, $held] = $this->holdOne();
        $other = $this->ledger->transactions()->where('payee', 'Corner Grocer')->firstOrFail();
        $theirs = Transaction::factory()->create();

        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $other->id])
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $theirs->id])
            ->assertUnprocessable()->assertJsonValidationErrors('transaction_id');
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'same'])->assertJsonValidationErrors('transaction_id');
        $this->assertSame(RemoteTransactionState::Held, $held->fresh()->state);
    }

    public function test_another_users_rows_and_connections_are_not_found(): void
    {
        [, $held] = $this->holdOne();
        [, $stranger] = $this->apiToken();

        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'], $stranger)->assertNotFound();
        $this->api('POST', "/bank-connections/{$this->connection->id}/sync", token: $stranger)->assertNotFound();
        $this->api('GET', '/bank-review', token: $stranger)->assertOk()->assertJsonPath('data.held', []);
        $this->api('GET', '/bank-connections', token: $stranger)->assertOk()->assertExactJson(['data' => []]);
        $this->assertSame(RemoteTransactionState::Held, $held->fresh()->state);
    }

    public function test_the_answers_and_the_sync_need_the_bank_scope_and_a_writable_account(): void
    {
        [, $held] = $this->holdOne();
        [, $without] = $this->apiToken($this->user, ['read:ledger', 'write:transactions', 'edit:transactions']);

        $this->api('GET', '/bank-review', token: $without)->assertOk();
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'], $without)->assertJsonPath('code', 'missing_scope');
        $this->api('POST', "/bank-connections/{$this->connection->id}/sync", token: $without)->assertJsonPath('code', 'missing_scope');

        $this->app->instance(AccountAccess::class, new class implements AccountAccess
        {
            public function levelFor(User $user): AccessLevel
            {
                return AccessLevel::readOnly('Paused.');
            }
        });
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'])->assertJsonPath('code', 'read_only');
        $this->sync()->assertJsonPath('code', 'read_only');
    }

    public function test_with_bank_sync_off_the_routes_are_404_and_me_says_so(): void
    {
        [, $held] = $this->holdOne();
        $this->api('GET', '/me')->assertJsonPath('data.bank_sync_enabled', true);

        config()->set('finuoso.bank_sync.enabled', false);

        $this->api('GET', '/me')->assertJsonPath('data.bank_sync_enabled', false);
        $this->api('GET', '/bank-review')->assertNotFound();
        $this->api('POST', "/bank-review/{$held->id}", ['action' => 'dismiss'])->assertNotFound();
        $this->api('GET', '/bank-connections')->assertNotFound();
        $this->sync()->assertNotFound();
        $this->api('GET', '/counts')->assertOk()->assertJsonPath('data.held', 0);
    }

    public function test_a_connection_says_when_it_can_sync_and_too_soon_is_not_a_429(): void
    {
        $this->api('GET', '/bank-connections')->assertOk()->assertExactJson(['data' => [[
            'id' => $this->connection->id, 'name' => 'Fake Bank', 'status' => 'active', 'status_label' => 'Active',
            'problem' => null, 'can_sync' => true, 'sync_wait_minutes' => 0, 'account_ids' => [$this->ledger->id],
        ]]]);

        $this->sync()->assertOk();

        $wait = $this->api('GET', '/bank-connections')->assertJsonPath('data.0.can_sync', false)->json('data.0.sync_wait_minutes');
        $this->assertGreaterThan(0, $wait);
        $this->sync()->assertUnprocessable()->assertJsonPath('code', 'sync_too_soon');

        $this->travel($wait)->minutes();
        $this->api('GET', '/bank-connections')->assertJsonPath('data.0.can_sync', true)->assertJsonPath('data.0.sync_wait_minutes', 0);
    }

    /** An app stops sending anything until a 429's Retry-After, so an hour's limit on one button must not be one. */
    public function test_the_hourly_limit_refuses_the_sync_alone(): void
    {
        config()->set('finuoso.bank_sync.sync_now_per_hour', 1);
        $this->sync()->assertOk();

        $this->sync()->assertUnprocessable()->assertJsonPath('code', 'sync_too_soon');
        $this->api('GET', '/me')->assertOk();
    }

    public function test_a_connection_that_needs_its_owner_cannot_sync_and_a_disconnected_one_is_not_listed(): void
    {
        $this->connection->forceFill(['status' => BankConnectionStatus::NeedsAttention, 'last_error' => 'Reconnect your bank.'])->save();
        $this->api('GET', '/bank-connections')
            ->assertJsonPath('data.0.status', 'needs_attention')
            ->assertJsonPath('data.0.problem', 'Reconnect your bank.')
            ->assertJsonPath('data.0.can_sync', false)
            ->assertJsonPath('data.0.sync_wait_minutes', null);
        $this->sync()->assertUnprocessable()->assertJsonPath('code', 'sync_failed');

        $this->connection->forceFill(['status' => BankConnectionStatus::Disconnected])->save();
        $this->api('GET', '/bank-connections')->assertExactJson(['data' => []]);
    }
}
