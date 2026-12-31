<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Import\DuplicateDetector;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\CardChargeObserver;
use App\Services\CategoryPayeeSummary;
use App\Services\RecurringChargeObserver;
use App\Services\TransactionSummaryService;
use App\Support\LedgerFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The day-range rule (docs/architecture.md): every reader that asks the ledger
 * for a span of days gets the last one too. SQLite keeps a date column with a
 * time on the end, so a plain `<= '2026-12-31'` left that day out while MySQL
 * kept it. The bank review page's half is in BankReviewTest.
 */
class DayRangeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        $this->groceries = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
    }

    private function spend(string $date, float $amount, array $extra = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create(
            ['date' => $date, 'amount' => -$amount, 'category_id' => $this->groceries->id] + $extra,
        );
    }

    private function split(string $date, float $amount): void
    {
        $parent = $this->spend($date, $amount, ['category_id' => null]);
        TransactionSplit::factory()->for($parent)->create(['category_id' => $this->groceries->id, 'amount' => $amount]);
    }

    public function test_the_worksheet_totals_count_both_ends_of_the_year_and_nothing_past_them(): void
    {
        $this->spend('2024-12-31', 1000);
        $this->spend('2025-01-01', 5);
        $this->spend('2025-12-31', 100);
        $this->split('2025-12-31', 20);
        $this->spend('2026-01-01', 1000);

        $totals = app(TransactionSummaryService::class)->totalsForYear(2025);

        $this->assertSame(['5.00', '120.00'], [$totals[$this->groceries->id.'_1'], $totals[$this->groceries->id.'_12']]);
    }

    public function test_a_cells_transactions_come_to_the_worksheets_own_total_on_the_last_day_of_a_month(): void
    {
        $this->spend('2025-11-29', 1);
        $this->spend('2025-11-30', 20);
        $this->split('2025-11-30', 4);
        $this->spend('2025-12-01', 1000);

        $service = app(TransactionSummaryService::class);
        $cell = $service->cellBreakdown($this->groceries, 2025, 11);

        $this->assertSame('25.00', $cell['total']);
        $this->assertSame($service->totalsForYear(2025)[$this->groceries->id.'_11'], $cell['total']);
        $this->assertCount(3, $cell['rows']);
    }

    public function test_the_running_balance_holds_where_a_page_breaks_inside_a_day(): void
    {
        // 52 rows on one day: page 1 ends on the third, with two before it.
        Transaction::factory()->count(52)->for($this->user)->for($this->account)
            ->create(['date' => '2025-06-10', 'amount' => 1]);

        $newest = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->viewData('balances');

        $this->assertSame(52.0, max($newest));
        $this->assertSame(3.0, min($newest));
    }

    public function test_the_ledger_filter_keeps_its_to_day(): void
    {
        $this->spend('2025-11-14', 1);
        $first = $this->spend('2025-11-15', 1);
        $last = $this->spend('2025-11-16', 1);
        $this->spend('2025-11-17', 1);

        $ids = fn (array $filter) => LedgerFilter::fromArray($filter)->apply($this->account->transactions())->orderBy('date')->pluck('id')->all();

        $this->assertSame([$first->id, $last->id], $ids(['from' => '2025-11-15', 'to' => '2025-11-16']));
        $this->assertSame([$last->id], $ids(['from' => '2025-11-16', 'to' => '2025-11-16']));
        // The last day a date column holds, which is how a client says "no end".
        $this->assertCount(4, $ids(['to' => '9999-12-31']));
    }

    public function test_a_cards_reading_takes_in_the_last_day_of_its_window(): void
    {
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard, 'starting_balance' => 0]);
        foreach (['2025-12-31' => 50, '2026-06-30' => 100, '2026-07-01' => 1000] as $date => $amount) {
            Transaction::factory()->for($this->user)->for($card)->create(['date' => $date, 'amount' => -$amount]);
        }

        $seen = app(CardChargeObserver::class)->observe($card, Carbon::create(2026, 7, 15));

        $this->assertSame(100.0, round((float) array_sum(array_column($seen->months, 'charged')), 2));
        $this->assertSame(50.0, $seen->openingOwed);
        $this->assertSame(150.0, $seen->closingOwed);
    }

    public function test_category_details_payees_count_december_31(): void
    {
        $this->spend('2025-12-30', 10);
        $this->spend('2025-12-31', 100);
        $this->split('2025-12-31', 20);

        $this->assertSame(130.0, app(CategoryPayeeSummary::class)->forYear($this->groceries, 2025)['total']);
    }

    public function test_a_charge_made_today_is_the_last_one_seen(): void
    {
        foreach (['2026-05-10', '2026-06-10', '2026-07-10'] as $date) {
            $this->spend($date, 12, ['payee' => 'NETFLIX.COM']);
        }

        $found = app(RecurringChargeObserver::class)->forCategory($this->groceries, Carbon::create(2026, 7, 10));

        $this->assertSame(3, $found[0]->count);
    }

    public function test_a_near_match_on_the_last_day_of_the_window_is_flagged(): void
    {
        $existing = $this->spend('2026-03-13', 42.5);

        $rows = (new DuplicateDetector($this->account))->flagNearMatches([[
            'date' => '2026-03-10', 'amount' => -42.5, 'fingerprint' => 'x', 'error' => null,
            'duplicate' => false, 'possible_duplicate' => false, 'duplicate_of' => null,
        ]]);

        $this->assertTrue($rows[0]['possible_duplicate']);
        $this->assertSame($existing->id, $rows[0]['matched_id']);
    }

    public function test_a_year_whose_only_transaction_is_on_december_31_can_be_brought_in(): void
    {
        $this->travelTo(Carbon::create(2026, 8, 9, 12));
        $this->spend('2025-12-31', 10);

        $this->assertContains(2025, $this->get('/backfill')->assertOk()->viewData('ledgerYears'));
    }
}
