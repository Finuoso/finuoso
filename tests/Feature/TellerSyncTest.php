<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\BankSyncer;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The second provider through the *unchanged* engine: connected by
 * BankConnector, synced by BankSyncer, with nothing in either knowing it is
 * Teller. Teller's own category name reaches the user's category through the
 * same name tier a CSV's category column does.
 */
class TellerSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_teller_enrollment_connects_links_and_syncs_like_any_provider(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'teller');
        config()->set('finuoso.bank_sync.providers.teller', [
            'enabled' => true, 'application_id' => 'app_test', 'environment' => 'sandbox', 'cert' => '', 'key' => '',
        ]);
        $fixture = fn (string $name) => json_decode(file_get_contents(base_path("tests/Fixtures/teller/{$name}.json")), true);
        Http::fake([
            'api.teller.io/accounts/acc_checking01/balances' => Http::response($fixture('balances')),
            'api.teller.io/accounts/acc_checking01/transactions*' => Http::response($fixture('transactions')),
            'api.teller.io/accounts' => Http::response($fixture('accounts')),
        ]);
        $user = User::factory()->create();
        $ledger = Account::factory()->for($user)->create(['active' => true]);
        $groceries = Category::factory()->for($user)->create(['name' => 'Groceries']);
        $connector = app(BankConnector::class);

        $connection = $connector->connect($user, 'teller', ['accessToken' => 'token_sandbox', 'enrollment' => ['id' => 'enr_example01']]);
        $connector->discover($connection);
        $connector->link($connection->remoteAccounts()->sole(), $ledger, CarbonImmutable::parse('2026-03-01'));
        $report = app(BankSyncer::class)->sync($connection->fresh());

        $this->assertSame(2, $report->written, 'two posted rows; the pending one stays staged');
        $grocer = Transaction::query()->where('external_id', 'txn_001')->sole();
        $this->assertSame([TransactionSource::Sync, $groceries->id, 'Corner Grocer'], [$grocer->source, $grocer->category_id, $grocer->payee]);
        $this->assertSame(RemoteTransactionState::Pending, RemoteTransaction::query()->where('external_id', 'txn_003')->value('state'));
    }
}
