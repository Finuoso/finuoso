<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\CsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The ledger's Export modal end to end: the button, the route's guards, and the
 * three timeframes crossed with the two formats.
 *
 * The load-bearing case is the last one — an exported CSV re-imports through
 * CsvImportService unchanged. That is the whole point of the feature, and it is
 * the same proof TrackingCsvServiceTest applies to the worksheet's round trip.
 */
class LedgerExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create([
            'name' => 'Everyday Checking',
            'starting_balance' => 0,
        ]);
    }

    private function transaction(array $attributes = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create($attributes + [
            'date' => '2026-01-05', 'amount' => -25, 'payee' => 'Cafe',
        ]);
    }

    private function export(array $params = []): string
    {
        return $this->get(route('ledger.export', [$this->account, ...$params]))
            ->assertOk()
            ->streamedContent();
    }

    public function test_the_ledger_offers_an_export_once_it_has_rows(): void
    {
        $this->get(route('ledger.index', $this->account))
            ->assertOk()
            ->assertDontSee('ledgerExportModal');

        $this->transaction();

        $this->get(route('ledger.index', $this->account))
            ->assertOk()
            ->assertSee('ledgerExportModal')
            ->assertSee(route('ledger.export', $this->account));
    }

    public function test_the_route_is_gone_when_accounts_are_turned_off(): void
    {
        $this->transaction();
        $this->user->settings()->create(['accounts_enabled' => false]);

        $this->get(route('ledger.export', $this->account))->assertNotFound();
    }

    public function test_another_users_account_is_not_found(): void
    {
        $other = Account::factory()->for(User::factory())->create();

        $this->get(route('ledger.export', $other))->assertNotFound();
    }

    public function test_the_csv_carries_a_bom_a_header_and_the_rows(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $this->transaction(['category_id' => $category->id, 'memo' => 'Flat white']);

        $body = $this->export();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('Date,Payee,Category,Memo,Amount,Status,Transfer', $body);
        // Quoted because PHP's fputcsv quotes any field holding a space — the
        // shared CsvWriter's behavior, not this exporter's.
        $this->assertStringContainsString('2026-01-05,Cafe,Dining,"Flat white",-25.00,Uncleared,', $body);
    }

    public function test_the_timeframe_parameters_are_the_ledgers_own(): void
    {
        $this->transaction(['date' => '2026-01-05', 'payee' => 'January']);
        $this->transaction(['date' => '2026-06-05', 'payee' => 'June']);

        $everything = $this->export();
        $this->assertStringContainsString('January', $everything);
        $this->assertStringContainsString('June', $everything);

        $ranged = $this->export(['from' => '2026-05-01']);
        $this->assertStringNotContainsString('January', $ranged);
        $this->assertStringContainsString('June', $ranged);

        $searched = $this->export(['search' => 'Janu']);
        $this->assertStringContainsString('January', $searched);
        $this->assertStringNotContainsString('June', $searched);
    }

    public function test_the_debit_credit_option_splits_the_amount_column(): void
    {
        $this->transaction(['amount' => -25]);
        $this->transaction(['date' => '2026-01-06', 'amount' => 300, 'payee' => 'Payroll']);

        $body = $this->export(['debit_credit' => 1]);

        $this->assertStringContainsString('Date,Payee,Category,Memo,Debit,Credit,Status,Transfer', $body);
        $this->assertStringContainsString('Cafe,,,25.00,,', $body);
        $this->assertStringContainsString('Payroll,,,,300.00,', $body);
    }

    public function test_the_running_balance_is_refused_when_a_filter_is_active(): void
    {
        $this->transaction();

        $this->assertStringContainsString('Balance', $this->export(['balance' => 1]));

        // Not merely hidden in the modal: a filtered set has holes, so the
        // column is never produced however the URL is built.
        $filtered = $this->export(['balance' => 1, 'from' => '2026-01-01']);
        $this->assertStringNotContainsString('Balance', $filtered);
    }

    public function test_the_qif_export_uses_the_accounts_type_and_native_splits(): void
    {
        $category = Category::factory()->for($this->user)
            ->create(['name' => 'Dining', 'group_name' => 'Food']);
        $transaction = $this->transaction(['amount' => -40]);
        TransactionSplit::factory()->for($transaction)
            ->create(['category_id' => $category->id, 'amount' => 40]);

        $body = $this->export(['format' => 'qif']);

        $this->assertStringStartsWith("!Type:Bank\r\n", $body);
        $this->assertStringNotContainsString("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString("SFood:Dining\r\n\$-40.00\r\n", $body);
        $this->assertStringContainsString("^\r\n", $body);
    }

    public function test_an_unknown_format_is_rejected(): void
    {
        $this->transaction();

        $this->get(route('ledger.export', [$this->account, 'format' => 'ofx']))
            ->assertSessionHasErrors('format');
    }

    public function test_an_exported_csv_reimports_through_the_ledger_importer_unchanged(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $this->transaction(['category_id' => $category->id, 'memo' => 'Flat white', 'amount' => -25]);
        $this->transaction(['date' => '2026-02-01', 'amount' => 900, 'payee' => 'Payroll']);

        $csv = $this->export();

        $path = tempnam(sys_get_temp_dir(), 'ledger').'.csv';
        file_put_contents($path, $csv);

        $service = app(CsvImportService::class);
        // Date, Payee, Category, Memo, Amount — the export's own column order.
        $preview = $service->preview($this->account, $path, [
            'date' => 0, 'payee' => 1, 'category' => 2, 'memo' => 3, 'amount' => 4,
        ]);

        // Every row parses, resolves to the category it left with, and comes
        // back as already present — which is the round trip proving itself.
        $this->assertCount(2, $preview);
        foreach ($preview as $row) {
            $this->assertNull($row['error']);
            $this->assertTrue($row['duplicate'], 'row should fingerprint as a duplicate');
        }
        $this->assertSame($category->id, $preview[0]['category_id']);
        $this->assertSame(-25.0, $preview[0]['amount']);
        $this->assertSame(900.0, $preview[1]['amount']);

        @unlink($path);
    }

    public function test_a_debit_credit_export_reimports_with_the_directional_mapping(): void
    {
        $this->transaction(['amount' => -25]);
        $this->transaction(['date' => '2026-02-01', 'amount' => 900, 'payee' => 'Payroll']);

        $path = tempnam(sys_get_temp_dir(), 'ledger').'.csv';
        file_put_contents($path, $this->export(['debit_credit' => 1]));

        // The pair is read as directional columns, which is the ledger
        // importer's other mode — so either export shape round-trips.
        $preview = app(CsvImportService::class)->preview($this->account, $path, [
            'date' => 0, 'payee' => 1, 'memo' => 3, 'debit' => 4, 'credit' => 5,
        ]);

        $this->assertSame(-25.0, $preview[0]['amount']);
        $this->assertSame(900.0, $preview[1]['amount']);
        $this->assertTrue($preview[0]['duplicate']);
        $this->assertTrue($preview[1]['duplicate']);

        @unlink($path);
    }
}
