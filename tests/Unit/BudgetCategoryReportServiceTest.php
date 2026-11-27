<?php

namespace Tests\Unit;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\BudgetCategoryReportService;
use App\Services\BudgetFocusService;
use App\Services\BudgetReportService;
use App\Services\CategoryPayeeSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Category Detail report's arithmetic. Every figure it shares with another
 * report — the month tint, the proration, the year history — is pinned against
 * that report here, since agreeing with them is the point.
 */
class BudgetCategoryReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Carbon $today;

    private BudgetCategoryReportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::create(2026, 8, 9);
        $this->travelTo($this->today);
        $this->user = $this->signIn();
        $this->service = app(BudgetCategoryReportService::class);
    }

    /** @param  array<int, float>  $months */
    private function line(string $name, float $budget, array $months, CashFlow $flow = CashFlow::Expense, int $year = 2026): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => $flow]);

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => $year, 'amount' => $budget]);
        }

        foreach ($months as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
            ]);
        }

        return $category;
    }

    public function test_each_month_is_read_against_a_twelfth_and_runs_a_total(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100, 2 => 400, 3 => 80]);

        $page = $this->service->report(2026, $groceries, $this->today);

        $this->assertSame('ready', $page['state']);
        $this->assertSame(3, $page['trackedMonths']);
        $this->assertSame(100.0, $page['share']);

        [$jan, $feb, $mar, $apr] = $page['months'];
        $this->assertSame(0.0, $jan->diff);
        $this->assertFalse($jan->unfavorable);
        $this->assertSame(300.0, $feb->diff);
        $this->assertTrue($feb->unfavorable);
        // The worksheet's own judgment: 300% of share is an alert.
        $this->assertSame('alert', $feb->level);
        $this->assertSame(-20.0, $mar->diff);
        $this->assertSame(580.0, $mar->cum_actual);
        $this->assertSame(300.0, $mar->cum_budget);

        // Nobody has tracked April: unknown, never zero.
        $this->assertFalse($apr->tracked);
        $this->assertNull($apr->actual);
        $this->assertNull($apr->cum_actual);

        $this->assertSame(580.0, $page['actual']);
        $this->assertSame(300.0, $page['expected']);
        $this->assertSame(280.0, $page['difference']);
        $this->assertTrue($page['unfavorable']);
        $this->assertSame(1, $page['monthsOff']);
        $this->assertTrue($page['inProgress']);
        // (1200 − 580) over the nine months not yet tracked.
        $this->assertSame(68.89, $page['toLand']);

        // Each month's share of the heaviest, which carried the line; an
        // untracked month carries nothing.
        $this->assertSame([0.25, 1.0, 0.2, 0.0], array_map(fn ($row) => $row->weight, [$jan, $feb, $mar, $apr]));
    }

    public function test_a_month_tracked_elsewhere_counts_as_nothing_spent_here(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        $this->line('Dining', 600, [1 => 50, 2 => 50]);

        $page = $this->service->report(2026, $groceries, $this->today);

        $feb = $page['months'][1];
        $this->assertTrue($feb->tracked);
        $this->assertFalse($feb->entered);
        $this->assertSame(0.0, $feb->actual);
        $this->assertSame(200.0, $page['expected']);
    }

    public function test_the_overage_agrees_with_where_to_focus(): void
    {
        $groceries = $this->line('Groceries', 7200, [1 => 750, 2 => 750, 3 => 750]);
        $this->line('Coffee', 240, [1 => 40, 2 => 40]);

        $focus = app(BudgetFocusService::class)->report(2026, $this->today)['over']->firstWhere('category_id', $groceries->id);
        $page = $this->service->report(2026, $groceries, $this->today);

        $this->assertSame($focus->over, $page['difference']);
        $this->assertSame($focus->expected, $page['expected']);
        $this->assertSame($focus->months_over, $page['monthsOff']);
        $this->assertSame($focus->to_land, $page['toLand']);
        $this->assertSame($focus->projected, $page['projected']);
    }

    public function test_income_is_costly_when_it_comes_in_short(): void
    {
        $salary = $this->line('Salary', 60000, [1 => 5000, 2 => 4000], CashFlow::Income);

        $page = $this->service->report(2026, $salary, $this->today);

        $this->assertFalse($page['months'][0]->unfavorable);
        $this->assertTrue($page['months'][1]->unfavorable);
        $this->assertSame(-1000.0, $page['difference']);
        $this->assertTrue($page['unfavorable']);
        $this->assertSame(1, $page['monthsOff']);
        // Landing on budget is a spending idea.
        $this->assertNull($page['toLand']);
    }

    public function test_a_line_with_no_budget_reads_its_actuals_and_claims_no_difference(): void
    {
        $hobbies = $this->line('Hobbies', 0, [1 => 80]);

        $page = $this->service->report(2026, $hobbies, $this->today);

        $this->assertSame(80.0, $page['actual']);
        $this->assertNull($page['difference']);
        $this->assertNull($page['months'][0]->diff);
        $this->assertNull($page['months'][0]->budget);
    }

    public function test_an_untracked_year_says_so(): void
    {
        $groceries = $this->line('Groceries', 1200, []);

        $this->assertSame('untracked', $this->service->report(2026, $groceries, $this->today)['state']);
    }

    public function test_the_history_is_the_summarys_category_chart_entry(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100, 2 => 120]);
        foreach ([2024 => 900, 2025 => 1100] as $year => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $groceries->id, 'year' => $year, 'month' => 6, 'amount' => $amount,
            ]);
        }
        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => 2027, 'amount' => 1500]);

        $page = $this->service->report(2026, $groceries, $this->today);
        $summary = app(BudgetReportService::class)->multiYear(2026, BudgetAmountDisplay::Annual, $this->today);

        $this->assertSame($summary['categoryChart']['categories'][$groceries->id], $page['history']['categories'][$groceries->id]);
        $this->assertSame($summary['pastYears'], $page['history']['pastYears']);
        $this->assertSame($summary['nextBudgetYear'], $page['history']['nextBudgetYear']);
    }

    public function test_a_foreign_or_missing_id_falls_back_to_the_busiest_spending_line(): void
    {
        $this->line('Coffee', 240, [1 => 40]);
        $groceries = $this->line('Groceries', 7200, [1 => 750]);
        $this->line('Salary', 60000, [1 => 5000], CashFlow::Income);
        $theirs = Category::factory()->for(User::factory()->create())->create();

        $this->assertSame($groceries->id, $this->service->resolveCategory(null, 2026, $this->today)->id);
        $this->assertSame($groceries->id, $this->service->resolveCategory($theirs->id, 2026, $this->today)->id);
        $this->assertSame($groceries->id, $this->service->resolveCategory(999999, 2026, $this->today)->id);
    }

    // ---------------------------------------------------------------- payees

    public function test_payees_are_split_aware_grouped_by_merchant_and_net_of_refunds(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        $other = $this->line('Household', 0, []);
        $account = Account::factory()->for($this->user)->create();
        $spend = fn (string $date, float $amount, string $payee, ?int $categoryId = null) => Transaction::factory()
            ->for($this->user)->for($account)
            ->create(['date' => $date, 'amount' => $amount, 'payee' => $payee, 'category_id' => $categoryId ?? $groceries->id]);

        $spend('2026-01-05', -80, 'KROGER #123');
        $spend('2026-02-05', -70, 'KROGER #456');
        $spend('2026-02-09', 10, 'KROGER #456');
        $spend('2026-03-01', -25, 'Corner Shop');
        $spend('2025-12-30', -500, 'KROGER #123');

        // A split counts its own slice to its own line, never the parent's.
        $parent = $spend('2026-03-10', -100, 'Target', $groceries->id);
        $parent->forceFill(['category_id' => null])->save();
        TransactionSplit::factory()->for($parent)->create(['category_id' => $groceries->id, 'amount' => 40]);
        TransactionSplit::factory()->for($parent)->create(['category_id' => $other->id, 'amount' => 60]);

        $payees = app(CategoryPayeeSummary::class)->forYear($groceries, 2026);

        // Named by the spelling the bank used most often in the group.
        $this->assertSame(['KROGER #456', 'Target', 'Corner Shop'], array_column($payees['rows'], 'name'));
        $this->assertSame([140.0, 40.0, 25.0], array_column($payees['rows'], 'total'));
        $this->assertSame([3, 1, 1], array_column($payees['rows'], 'count'));
        $this->assertSame('2026-02-09', $payees['rows'][0]->last_on);
        $this->assertSame(205.0, $payees['total']);
    }

    public function test_payees_are_absent_with_accounts_off_or_no_ledger(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);

        $this->assertNull(app(CategoryPayeeSummary::class)->forYear($groceries, 2026), 'No account at all.');

        Account::factory()->for($this->user)->create();
        $this->assertSame([], app(CategoryPayeeSummary::class)->forYear($groceries, 2026)['rows']);

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->user->setRelation('settings', $this->user->settings()->first());
        $this->assertNull(app(CategoryPayeeSummary::class)->forYear($groceries, 2026));
    }
}
