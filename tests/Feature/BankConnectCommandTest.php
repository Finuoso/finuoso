<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

class BankConnectCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1', 'Everyday Checking');
        $this->fake->account('ACT-2', 'Savings');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
    }

    public function test_it_claims_a_token_and_links_the_accounts_it_finds(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $ledger = Account::factory()->for($user)->create(['name' => 'Checking', 'active' => true]);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsQuestion('Setup token', 'good-token')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', 'Checking', ["Don't link", 'Checking'])
            ->expectsQuestion('Write transactions posted on or after (YYYY-MM-DD)', '2026-03-01')
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $connection = BankConnection::query()->sole();
        $this->assertSame(['token' => 'good-token'], $connection->credentials);
        $this->assertSame($user->id, $connection->user_id);

        $linked = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $this->assertSame($ledger->id, $linked->account_id);
        $this->assertSame('2026-03-01', $linked->sync_from->toDateString());
        $this->assertNull(RemoteAccount::query()->where('external_id', 'ACT-2')->value('account_id'));
    }

    public function test_reconnect_gives_an_existing_connection_new_credentials(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $connection = new BankConnection(['provider' => 'fake', 'status' => 'needs_attention']);
        $connection->credentials = ['token' => 'stale'];
        $connection->forceFill(['user_id' => $user->id])->save();

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--reconnect' => $connection->id])
            ->expectsQuestion('Setup token', 'fresh')
            ->expectsOutputToContain('active again')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $this->assertSame(['token' => 'fresh'], $connection->fresh()->credentials);
        $this->assertSame(1, BankConnection::query()->count());
    }

    public function test_a_refused_token_makes_no_connection(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsQuestion('Setup token', 'bad')
            ->expectsOutputToContain('not accepted')
            ->assertFailed();

        $this->assertSame(0, BankConnection::query()->count());
    }

    public function test_it_refuses_while_bank_sync_is_off(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])->assertFailed();
    }
}
