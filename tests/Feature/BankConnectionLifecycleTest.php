<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use App\Services\LedgerDataPurger;
use App\Services\UserAccountDeleter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The obligations a bank connection carries beyond its own rows: the
 * credential is unreadable at rest and in serialization, and every way the
 * rows are destroyed also tells the provider to forget the credential.
 */
class BankConnectionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new FakeBankProvider;
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
    }

    private function connection(User $user): BankConnection
    {
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank']);
        $connection->credentials = ['token' => 'sekrit-token'];
        $connection->forceFill(['user_id' => $user->id])->save();

        RemoteAccount::query()->forceCreate([
            'user_id' => $user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-1', 'name' => 'Checking',
        ]);

        return $connection;
    }

    public function test_the_credential_is_encrypted_at_rest_and_hidden_from_serialization(): void
    {
        $connection = $this->connection(User::factory()->create());

        $stored = DB::table('bank_connections')->value('credentials');
        $this->assertStringNotContainsString('sekrit-token', $stored);
        $this->assertSame(['token' => 'sekrit-token'], $connection->fresh()->credentials);
        $this->assertArrayNotHasKey('credentials', $connection->fresh()->toArray());
    }

    public function test_purging_ledger_data_removes_connections_and_revokes_them(): void
    {
        $user = $this->signIn();
        $this->connection($user);
        $purger = app(LedgerDataPurger::class);

        $this->assertTrue($purger->hasData());
        $this->assertSame(1, $purger->summary()['connections']);

        $purger->purge();

        $this->assertSame(0, BankConnection::query()->count());
        $this->assertSame(0, RemoteAccount::query()->count());
        $this->assertSame([['token' => 'sekrit-token']], $this->fake->revoked);
    }

    public function test_closing_an_account_revokes_its_connections(): void
    {
        User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $this->connection($user);

        app(UserAccountDeleter::class)->delete($user);

        $this->assertSame(0, BankConnection::query()->count());
        $this->assertSame([['token' => 'sekrit-token']], $this->fake->revoked);
    }

    public function test_a_provider_that_fails_to_revoke_does_not_stop_the_purge(): void
    {
        $user = $this->signIn();
        $this->connection($user);
        $this->app->instance(FakeBankProvider::class, new class extends FakeBankProvider
        {
            public function revoke(array $secret): bool
            {
                throw new \RuntimeException('provider down');
            }
        });
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));

        app(LedgerDataPurger::class)->purge();

        $this->assertSame(0, BankConnection::query()->count());
    }
}
