<?php

namespace Tests\Unit;

use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\LedgerExportOptions;
use App\Services\LedgerExportService;
use App\Support\LedgerFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerExportServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private LedgerExportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create([
            'name' => 'Everyday Checking',
            'starting_balance' => 100,
        ]);
        $this->service = new LedgerExportService;
    }

    private function rows(?LedgerExportOptions $options = null, ?LedgerFilter $filter = null): array
    {
        return iterator_to_array(
            $this->service->csvRows(
                $this->account,
                $filter ?? new LedgerFilter,
                $options ?? new LedgerExportOptions,
            ),
            false,
        );
    }

    public function test_rows_come_out_oldest_first_though_the_ledger_shows_newest_first(): void
    {
        foreach (['2026-03-01', '2026-01-01', '2026-02-01'] as $date) {
            Transaction::factory()->for($this->user)->for($this->account)
                ->create(['date' => $date, 'amount' => -10]);
        }

        $dates = array_column(array_slice($this->rows(), 1), 0);

        $this->assertSame(['2026-01-01', '2026-02-01', '2026-03-01'], $dates);
    }

    public function test_the_header_follows_the_options(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create();

        $this->assertSame(
            ['Date', 'Payee', 'Category', 'Memo', 'Amount', 'Status', 'Transfer'],
            $this->rows()[0],
        );

        $this->assertSame(
            ['Date', 'Payee', 'Category', 'Memo', 'Debit', 'Credit', 'Status', 'Transfer'],
            $this->rows(new LedgerExportOptions(debitCredit: true))[0],
        );

        $this->assertSame(
            ['Date', 'Payee', 'Category', 'Memo', 'Amount', 'Status', 'Transfer', 'Balance'],
            $this->rows(new LedgerExportOptions(balance: true))[0],
        );
    }

    public function test_debit_and_credit_are_positive_magnitudes_in_their_own_column(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-01', 'amount' => -40.5, 'payee' => 'Cafe']);
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-02', 'amount' => 1200, 'payee' => 'Payroll']);

        $rows = array_slice($this->rows(new LedgerExportOptions(debitCredit: true)), 1);

        $this->assertSame(['40.50', ''], array_slice($rows[0], 4, 2));
        $this->assertSame(['', '1200.00'], array_slice($rows[1], 4, 2));
    }

    public function test_a_split_transaction_expands_into_one_row_per_split(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);

        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-01-03', 'amount' => -40, 'payee' => 'Whole Foods', 'memo' => 'Weekly shop',
        ]);
        TransactionSplit::factory()->for($transaction)->create([
            'category_id' => $groceries->id, 'amount' => 30, 'memo' => 'Produce', 'sort_order' => 0,
        ]);
        TransactionSplit::factory()->for($transaction)->create([
            'category_id' => $household->id, 'amount' => 10, 'sort_order' => 1,
        ]);

        $rows = array_slice($this->rows(), 1);

        $this->assertCount(2, $rows);
        // The split's unsigned magnitude takes the parent's direction.
        $this->assertSame(['2026-01-03', 'Whole Foods', 'Groceries', 'Produce', '-30.00'], array_slice($rows[0], 0, 5));
        // A split with no memo of its own falls back to the parent's.
        $this->assertSame(['2026-01-03', 'Whole Foods', 'Household', 'Weekly shop', '-10.00'], array_slice($rows[1], 0, 5));
    }

    public function test_splits_collapse_to_one_row_that_does_not_claim_a_category(): void
    {
        $stale = Category::factory()->for($this->user)->create(['name' => 'Stale']);
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-01-03', 'amount' => -40, 'category_id' => $stale->id,
        ]);
        TransactionSplit::factory()->for($transaction)->create(['amount' => 40]);

        $rows = array_slice($this->rows(new LedgerExportOptions(splitRows: false)), 1);

        $this->assertCount(1, $rows);
        // The stored category_id survives splitting and stops being the
        // operative fact, so it must not be presented as the category.
        $this->assertSame('— Split —', $rows[0][2]);
        $this->assertSame('-40.00', $rows[0][4]);
    }

    public function test_the_running_balance_starts_from_the_accounts_opening_figure(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-01', 'amount' => -40]);
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-02', 'amount' => 15]);

        $rows = array_slice($this->rows(new LedgerExportOptions(balance: true)), 1);

        $this->assertSame('60.00', end($rows[0]));
        $this->assertSame('75.00', end($rows[1]));
    }

    public function test_the_balance_lands_only_on_the_row_that_completes_a_split_transaction(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-01', 'amount' => -40]);
        TransactionSplit::factory()->for($transaction)->create(['amount' => 30, 'sort_order' => 0]);
        TransactionSplit::factory()->for($transaction)->create(['amount' => 10, 'sort_order' => 1]);

        $rows = array_slice($this->rows(new LedgerExportOptions(balance: true)), 1);

        // An intermediate figure would be a balance the account never held.
        $this->assertSame('', end($rows[0]));
        $this->assertSame('60.00', end($rows[1]));
    }

    public function test_a_transfer_names_its_peer_account(): void
    {
        $savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $out = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-01', 'amount' => -500, 'payee' => 'Transfer to Savings']);
        $in = Transaction::factory()->for($this->user)->for($savings)
            ->create(['date' => '2026-01-01', 'amount' => 500, 'transfer_id' => $out->id]);
        $out->update(['transfer_id' => $in->id]);

        $rows = array_slice($this->rows(), 1);

        $this->assertSame('Savings', $rows[0][6]);
    }

    public function test_the_filter_narrows_the_export_the_same_way_it_narrows_the_page(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-01', 'amount' => -10]);
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-06-01', 'amount' => -20]);

        $rows = array_slice($this->rows(null, new LedgerFilter(from: '2026-05-01')), 1);

        $this->assertCount(1, $rows);
        $this->assertSame('2026-06-01', $rows[0][0]);
    }

    public function test_qif_records_qualify_the_category_and_carry_native_splits(): void
    {
        $category = Category::factory()->for($this->user)
            ->create(['name' => 'Groceries', 'group_name' => 'Food']);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-01-01', 'amount' => -40, 'category_id' => $category->id,
            'status' => TransactionStatus::Cleared,
        ]);
        $split = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['date' => '2026-01-02', 'amount' => -60]);
        TransactionSplit::factory()->for($split)
            ->create(['category_id' => $category->id, 'amount' => 60]);

        $records = iterator_to_array(
            $this->service->qifRecords($this->account, new LedgerFilter),
            false,
        );

        $this->assertSame('Food:Groceries', $records[0]->category);
        $this->assertTrue($records[0]->cleared);
        $this->assertSame([], $records[0]->splits);

        // A split record's L line is suppressed in favor of its S lines.
        $this->assertNull($records[1]->category);
        $this->assertSame('-60.00', $records[1]->splits[0]->amount);
        $this->assertSame('Food:Groceries', $records[1]->splits[0]->category);

        $this->assertSame('2026-01-01', $records[0]->date);
    }

    public function test_a_paychecks_deductions_keep_their_sign_in_both_files(): void
    {
        $deposit = Transaction::factory()->for($this->user)->for($this->account)->create(['date' => '2026-01-05', 'amount' => 3500]);
        foreach ([5000, -1000, -500] as $order => $amount) {
            TransactionSplit::factory()->for($deposit)->create(['category_id' => null, 'amount' => $amount, 'sort_order' => $order]);
        }

        $qif = iterator_to_array($this->service->qifRecords($this->account, new LedgerFilter), false);
        $this->assertSame(['5000.00', '-1000.00', '-500.00'], array_map(fn ($split) => $split->amount, $qif[0]->splits));

        $this->assertSame(['5000.00', '-1000.00', '-500.00'], array_column(array_slice($this->rows(), 1), 4));
    }
}
