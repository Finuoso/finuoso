<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransactionSummaryService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionSummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private TransactionSummaryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->service = new TransactionSummaryService;
    }

    private function transaction(array $attributes): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create($attributes);
    }

    public function test_expense_outflows_become_positive_monthly_totals(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->transaction(['category_id' => $groceries->id, 'date' => '2026-03-04', 'amount' => -50.25]);
        $this->transaction(['category_id' => $groceries->id, 'date' => '2026-03-18', 'amount' => -24.75]);
        $this->transaction(['category_id' => $groceries->id, 'date' => '2026-04-02', 'amount' => -10]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame('75.00', $totals[$groceries->id.'_3']);
        $this->assertSame('10.00', $totals[$groceries->id.'_4']);
    }

    public function test_refunds_net_against_spending_and_a_net_refund_month_goes_negative(): void
    {
        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->transaction(['category_id' => $category->id, 'date' => '2026-05-01', 'amount' => -40]);
        $this->transaction(['category_id' => $category->id, 'date' => '2026-05-08', 'amount' => 15]); // partial refund
        $this->transaction(['category_id' => $category->id, 'date' => '2026-06-01', 'amount' => 100]); // net refund month

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame('25.00', $totals[$category->id.'_5']);
        // It used to clamp to zero and then be dropped from the array, so the
        // worksheet showed no ghost at all and read as "no ledger activity".
        $this->assertSame('-100.00', $totals[$category->id.'_6']);
    }

    public function test_a_month_that_nets_to_exactly_zero_is_omitted(): void
    {
        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->transaction(['category_id' => $category->id, 'date' => '2026-07-01', 'amount' => -40]);
        $this->transaction(['category_id' => $category->id, 'date' => '2026-07-09', 'amount' => 40]);

        // A ghost is a suggestion, and "your ledger nets to precisely $0.00" is
        // not one worth making — adoptLedger() would write the row for real.
        $this->assertArrayNotHasKey($category->id.'_7', $this->service->totalsForYear(2026));
    }

    public function test_an_income_category_that_nets_to_a_clawback_goes_negative(): void
    {
        $salary = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $this->transaction(['category_id' => $salary->id, 'date' => '2026-02-15', 'amount' => 2500]);
        $this->transaction(['category_id' => $salary->id, 'date' => '2026-02-20', 'amount' => -3000]);

        $this->assertSame('-500.00', $this->service->totalsForYear(2026)[$salary->id.'_2']);
    }

    public function test_income_keeps_inflows(): void
    {
        $salary = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $this->transaction(['category_id' => $salary->id, 'date' => '2026-01-15', 'amount' => 2500]);
        $this->transaction(['category_id' => $salary->id, 'date' => '2026-01-31', 'amount' => 2500]);

        $this->assertSame('5000.00', $this->service->totalsForYear(2026)[$salary->id.'_1']);
    }

    public function test_categorized_transfer_outflow_leg_feeds_transfer_categories(): void
    {
        $savings = Account::factory()->for($this->user)->create();
        $contribution = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);

        app(TransferService::class)->create($this->account, $savings, [
            'date' => '2026-02-10', 'amount' => 300, 'category_id' => $contribution->id,
        ]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame('300.00', $totals[$contribution->id.'_2']);
        $this->assertCount(1, $totals, 'the uncategorized inflow leg must not add anything');
    }

    public function test_uncategorized_and_out_of_year_transactions_are_excluded(): void
    {
        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->transaction(['category_id' => null, 'date' => '2026-03-01', 'amount' => -99]);
        $this->transaction(['category_id' => $category->id, 'date' => '2025-12-31', 'amount' => -50]);
        $this->transaction(['category_id' => $category->id, 'date' => '2027-01-01', 'amount' => -50]);

        $this->assertSame([], $this->service->totalsForYear(2026));
    }

    public function test_only_current_users_transactions_count(): void
    {
        $foreignAccount = Account::factory()->create();
        $foreignCategory = Category::factory()->for($foreignAccount->user)->create(['cash_flow' => CashFlow::Expense]);
        Transaction::factory()->for($foreignAccount->user)->for($foreignAccount)->create([
            'category_id' => $foreignCategory->id, 'date' => '2026-03-01', 'amount' => -10,
        ]);

        $this->assertSame([], $this->service->totalsForYear(2026));
    }

    /**
     * A split transaction contributes each split row's own category, not the
     * transaction's own (untouched, no-longer-operative) category_id — and
     * never both, which would double the same dollars.
     */
    public function test_split_transaction_contributes_per_split_row_not_its_own_category(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $household = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        // Stale category_id, left over from before the transaction was split —
        // must not also contribute.
        $transaction = $this->transaction(['category_id' => $groceries->id, 'date' => '2026-03-04', 'amount' => -100]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $groceries->id, 'amount' => 60,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $household->id, 'amount' => 40,
        ]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame('60.00', $totals[$groceries->id.'_3']);
        $this->assertSame('40.00', $totals[$household->id.'_3']);
    }

    public function test_a_non_split_transaction_is_unaffected_by_the_split_query(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->transaction(['category_id' => $groceries->id, 'date' => '2026-03-04', 'amount' => -50]);

        $this->assertSame('50.00', $this->service->totalsForYear(2026)[$groceries->id.'_3']);
    }

    public function test_an_uncategorized_split_row_is_excluded(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $transaction = $this->transaction(['category_id' => $groceries->id, 'date' => '2026-03-04', 'amount' => -100]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $groceries->id, 'amount' => 60,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => null, 'amount' => 40,
        ]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame('60.00', $totals[$groceries->id.'_3']);
        $this->assertCount(1, $totals);
    }

    public function test_split_rows_across_different_cash_flow_directions_sign_independently(): void
    {
        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        // An inflow transaction split between an expense refund line and an
        // income line — each split row keeps the parent's sign (positive,
        // since the parent is an inflow) but is signed by its own category's
        // direction in the output.
        $transaction = $this->transaction(['category_id' => null, 'date' => '2026-03-04', 'amount' => 100]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $expense->id, 'amount' => 30,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $income->id, 'amount' => 70,
        ]);

        $totals = $this->service->totalsForYear(2026);

        // Expense direction keeps outflows positive; a refund into it is negative.
        $this->assertSame('-30.00', $totals[$expense->id.'_3']);
        // Income direction keeps inflows positive.
        $this->assertSame('70.00', $totals[$income->id.'_3']);
    }
}
