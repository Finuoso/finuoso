<?php

namespace Tests\Feature;

use App\Enums\BankConnectionStatus;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Teller's adapter left the tree with the service, so a connection still naming
 * it is disconnected in a migration: only a disconnected row is never asked for
 * its adapter. The ProviderRegistry note, and the Teller note in
 * docs/bank-sync-rules.md.
 */
class DisconnectTellerConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private function connection(User $user, string $provider): BankConnection
    {
        $connection = new BankConnection(['provider' => $provider, 'label' => 'Bank', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 'tok'];
        $connection->forceFill(['user_id' => $user->id])->save();
        $ledger = Account::factory()->for($user)->create();
        RemoteAccount::query()->forceCreate([
            'user_id' => $user->id, 'bank_connection_id' => $connection->id,
            'external_id' => $provider.'-1', 'name' => 'Checking', 'account_id' => $ledger->id,
        ]);

        return $connection;
    }

    public function test_teller_connections_are_disconnected_and_every_other_one_is_left_alone(): void
    {
        $user = User::factory()->create();
        $teller = $this->connection($user, 'teller');
        $simplefin = $this->connection($user, 'simplefin');

        (require database_path('migrations/2026_12_07_000001_disconnect_teller_connections.php'))->up();

        $teller->refresh();
        $this->assertSame(BankConnectionStatus::Disconnected, $teller->status);
        $this->assertSame([], $teller->credentials);
        $this->assertNull($teller->remoteAccounts()->sole()->account_id);
        $this->assertSame(1, $teller->remoteAccounts()->count(), 'the rows stay as the record');

        $simplefin->refresh();
        $this->assertSame(BankConnectionStatus::Active, $simplefin->status);
        $this->assertSame(['token' => 'tok'], $simplefin->credentials);
        $this->assertNotNull($simplefin->remoteAccounts()->sole()->account_id);
    }
}
