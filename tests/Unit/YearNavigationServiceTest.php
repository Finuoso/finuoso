<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\YearNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two per-year rollups /budget/manage renders from. Both are one grouped
 * query over every year, which is the reason they exist rather than the manage
 * screen calling a per-year service in a loop.
 */
class YearNavigationServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private YearNavigationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new YearNavigationService;
    }

    private function budget(User $user, CashFlow $flow, int $year, float $amount): Budget
    {
        $category = Category::factory()->for($user)->create(['cash_flow' => $flow]);

        return Budget::factory()->for($user)->create([
            'category_id' => $category->id, 'year' => $year, 'amount' => $amount,
        ]);
    }

    public function test_totals_by_year_sums_each_cash_flow_newest_first(): void
    {
        $this->budget($this->user, CashFlow::Income, 2026, 60000);
        $this->budget($this->user, CashFlow::Income, 2026, 5000);
        $this->budget($this->user, CashFlow::Expense, 2026, 45000);
        $this->budget($this->user, CashFlow::Transfer, 2026, 4000);
        $this->budget($this->user, CashFlow::Expense, 2024, 100);

        $totals = $this->service->totalsByYear();

        $this->assertSame([2026, 2024], array_keys($totals));
        $this->assertSame(4, $totals[2026]['entries']);
        $this->assertSame(65000.0, $totals[2026]['cashFlows'][CashFlow::Income->value]);
        $this->assertSame(45000.0, $totals[2026]['cashFlows'][CashFlow::Expense->value]);
        $this->assertSame(4000.0, $totals[2026]['cashFlows'][CashFlow::Transfer->value]);
    }

    /**
     * `entries` counts *funded* categories, not rows. A $0 row and no row at all
     * are the same figure everywhere money is added up, so counting the
     * placeholder would let /budget/manage claim categories are budgeted beside
     * the em dash BudgetRemaining::budgeted() prints for the same year.
     */
    public function test_totals_by_year_does_not_count_a_zero_budget_as_a_category(): void
    {
        $this->budget($this->user, CashFlow::Expense, 2026, 1200);
        $this->budget($this->user, CashFlow::Expense, 2026, 0);
        $this->budget($this->user, CashFlow::Income, 2026, 0);

        $totals = $this->service->totalsByYear();

        $this->assertSame(1, $totals[2026]['entries']);
        // The zero rows are still summed — they are real rows, worth $0.
        $this->assertSame(1200.0, $totals[2026]['cashFlows'][CashFlow::Expense->value]);
        $this->assertSame(0.0, $totals[2026]['cashFlows'][CashFlow::Income->value]);
    }

    /**
     * A year of nothing but $0 rows is still a budget year — it is in the picker
     * and POST /budget/{year} 422s on it — so it stays in the list, counting
     * nothing, and the view renders its "nothing yet" form.
     */
    public function test_totals_by_year_keeps_a_year_holding_only_zero_budgets(): void
    {
        $this->budget($this->user, CashFlow::Expense, 2026, 0);

        $totals = $this->service->totalsByYear();

        $this->assertArrayHasKey(2026, $totals);
        $this->assertSame(0, $totals[2026]['entries']);
    }

    /**
     * A cash flow with nothing budgeted has no key at all — the convention
     * BudgetSummaryService sets, so every read of `cashFlows` stays `?? 0`.
     */
    public function test_totals_by_year_omits_a_cash_flow_with_no_budget(): void
    {
        $this->budget($this->user, CashFlow::Expense, 2026, 100);

        $totals = $this->service->totalsByYear();

        $this->assertArrayHasKey(CashFlow::Expense->value, $totals[2026]['cashFlows']);
        $this->assertArrayNotHasKey(CashFlow::Income->value, $totals[2026]['cashFlows']);
    }

    /**
     * The query joins categories, which carries a user_id of its own. forUser()
     * qualifies its column, so the scope stays on budgets.user_id.
     */
    public function test_totals_by_year_ignores_another_users_budgets(): void
    {
        $stranger = User::factory()->create();
        $this->budget($stranger, CashFlow::Income, 2026, 99999);
        $this->budget($this->user, CashFlow::Income, 2026, 100);

        $totals = $this->service->totalsByYear();

        $this->assertSame(1, $totals[2026]['entries']);
        $this->assertSame(100.0, $totals[2026]['cashFlows'][CashFlow::Income->value]);
    }

    public function test_totals_by_year_is_empty_with_no_budgets(): void
    {
        $this->assertSame([], $this->service->totalsByYear());
    }

    public function test_tracked_counts_by_year_counts_only_the_users_entries(): void
    {
        $category = Category::factory()->for($this->user)->create();
        TrackingEntry::factory()->for($this->user)->count(2)->sequence(
            ['month' => 1], ['month' => 2],
        )->create(['category_id' => $category->id, 'year' => 2026]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2025, 'month' => 4,
        ]);

        $stranger = User::factory()->create();
        $theirs = Category::factory()->for($stranger)->create();
        TrackingEntry::factory()->for($stranger)->create([
            'category_id' => $theirs->id, 'year' => 2026, 'month' => 6,
        ]);

        // assertEquals, not assertSame: this one is a lookup table and, like
        // budgetCountsByYear, orders its rows however the driver pleases.
        $this->assertEquals([2026 => 2, 2025 => 1], $this->service->trackedCountsByYear());
    }

    // ---------------------------------------------------------- year discovery

    public function test_years_with_data_unions_budgeted_and_tracked_years(): void
    {
        $this->budget($this->user, CashFlow::Expense, 2026, 100);
        $this->tracked(2024);
        // A year holding both must appear once, not twice.
        $this->tracked(2026);

        $this->assertSame([2026, 2024], $this->service->yearsWithData());
    }

    public function test_a_tracked_year_with_no_budget_joins_the_picker(): void
    {
        // The state a backfill produces, and the one deleting a year from
        // /budget/manage produces deliberately. Left budget-derived, the picker
        // never offered it and the year was reachable only by typing its URL.
        $this->tracked(2024);

        $this->assertContains(2024, $this->service->navigableYears(now()->year));
    }

    public function test_the_arrows_agree_with_the_picker(): void
    {
        // A picker offering a year the «/» arrows skip past is worse than not
        // offering it at all, so both read the same list.
        $this->tracked(2024);
        $this->budget($this->user, CashFlow::Expense, 2026, 100);

        $this->assertSame(2024, $this->service->previousYearWithData(2026));
        $this->assertSame(2026, $this->service->nextYearWithData(2024));
    }

    public function test_the_arrows_run_out_at_the_ends(): void
    {
        $this->tracked(2024);

        $this->assertNull($this->service->previousYearWithData(2024));
        $this->assertNull($this->service->nextYearWithData(2024));
    }

    public function test_the_latest_budget_year_ignores_tracking_only_years(): void
    {
        // Both callers copy a budget forward, and a year holding only tracking
        // has no budget to copy.
        $this->budget($this->user, CashFlow::Expense, 2025, 100);
        $this->tracked(2026);

        $this->assertSame(2025, $this->service->latestBudgetYear());
    }

    private function tracked(int $year): void
    {
        $category = Category::factory()->for($this->user)->create();
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => 1,
        ]);
    }
}
