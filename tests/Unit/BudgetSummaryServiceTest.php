<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Support\BudgetMonths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetSummaryServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetSummaryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new BudgetSummaryService;
    }

    public function test_months_elapsed_prorates_past_current_and_future_years(): void
    {
        $today = Carbon::create(2026, 7, 6);

        $this->assertSame(12, $this->service->monthsElapsed(2025, $today));
        $this->assertSame(7, $this->service->monthsElapsed(2026, $today), 'in-progress month counts');
        $this->assertSame(0, $this->service->monthsElapsed(2027, $today));
    }

    public function test_tracked_months_are_months_holding_an_entry_up_to_now(): void
    {
        $today = Carbon::create(2026, 7, 6);
        [$a, $b] = Category::factory()->count(2)->for($this->user)->create();
        foreach ([[$a, 2], [$b, 2], [$a, 5], [$b, 3], [$a, 9]] as [$category, $month]) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => 10,
            ]);
        }

        // Distinct, ascending, and never a month the calendar has not reached:
        // a figure typed ahead into September is not a result yet.
        $this->assertSame([2, 3, 5], $this->service->trackedMonths(2026, $today));
        $this->assertSame([], $this->service->trackedMonths(2027, $today));
    }

    public function test_over_months_reweighs_the_budget_and_copies_the_rows(): void
    {
        $today = Carbon::create(2026, 12, 14);
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 12000,
        ]);

        $ytd = $this->service->ytdComparison(2026, $today);
        $tracked = $this->service->overMonths($ytd, BudgetMonths::even([$category->id => 12000]), range(1, 5));

        $this->assertSame(5000.0, $tracked->first()->expected_ytd, 'five twelfths, not twelve');
        $this->assertSame(12000.0, $ytd->first()->expected_ytd, 'the calendar rows are left as they were');
    }

    public function test_ytd_comparison_prorates_budget_and_sums_actuals(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 1200,
        ]);
        // Actuals: months 1-3 of 100 each, plus one AFTER the elapsed window
        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => 100,
            ]);
        }
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'month' => 11, 'amount' => 500,
        ]);

        $row = $this->service->ytdComparison(2026, Carbon::create(2026, 3, 15))->firstOrFail();

        $this->assertSame(1200.0, $row->annual_budget);
        $this->assertSame(300.0, $row->expected_ytd);  // 1200 * 3/12
        $this->assertSame(300.0, $row->actual_ytd);    // month 11 excluded
    }

    public function test_ytd_comparison_respects_sort_order_within_a_group(): void
    {
        $second = Category::factory()->for($this->user)->create(['name' => 'Second', 'group_name' => 'Food', 'sort_order' => 1]);
        $first = Category::factory()->for($this->user)->create(['name' => 'First', 'group_name' => 'Food', 'sort_order' => 0]);
        Budget::factory()->for($this->user)->create(['category_id' => $second->id, 'year' => 2026]);
        Budget::factory()->for($this->user)->create(['category_id' => $first->id, 'year' => 2026]);

        $names = $this->service->ytdComparison(2026)->pluck('name')->all();

        $this->assertSame(['First', 'Second'], $names);
    }

    public function test_totals_for_year_groups_by_group_and_cash_flow(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $food1 = Category::factory()->for($this->user)->create(['group_name' => 'Food']);
        $food2 = Category::factory()->for($this->user)->create(['group_name' => 'Food']);

        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 5000]);
        Budget::factory()->for($this->user)->create(['category_id' => $food1->id, 'year' => 2026, 'amount' => 300]);
        Budget::factory()->for($this->user)->create(['category_id' => $food2->id, 'year' => 2026, 'amount' => 200]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame(500.0, $totals['groups'][CashFlow::Expense->value]['Food']);
        $this->assertSame(5000.0, $totals['cashFlows'][CashFlow::Income->value]);
        $this->assertSame(500.0, $totals['cashFlows'][CashFlow::Expense->value]);
    }

    /**
     * A group name is unique only within a cash flow, so "Other" may exist in
     * both sections. Keyed by name alone the two collided and one silently won,
     * which showed up as a Cash In group displaying the Cash Out total.
     */
    public function test_totals_for_year_keeps_same_named_groups_in_different_cash_flows_apart(): void
    {
        $income = Category::factory()->for($this->user)->income()->create(['group_name' => 'Other']);
        $expense = Category::factory()->for($this->user)->create(['group_name' => 'Other']);

        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 1200]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 340]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame(1200.0, $totals['groups'][CashFlow::Income->value]['Other']);
        $this->assertSame(340.0, $totals['groups'][CashFlow::Expense->value]['Other']);
    }

    public function test_totals_for_year_includes_categories_with_no_budget_row_as_zero(): void
    {
        $budgeted = Category::factory()->for($this->user)->create(['group_name' => 'Food']);
        Category::factory()->for($this->user)->create(['group_name' => 'Food']); // no Budget row for 2026

        Budget::factory()->for($this->user)->create(['category_id' => $budgeted->id, 'year' => 2026, 'amount' => 300]);

        $totals = $this->service->totalsForYear(2026);

        $this->assertSame(300.0, $totals['groups'][CashFlow::Expense->value]['Food']);
    }

    public function test_ytd_comparison_includes_categories_with_no_budget_row_for_the_year(): void
    {
        $unbudgeted = Category::factory()->for($this->user)->create(['name' => 'Unbudgeted']);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $unbudgeted->id, 'year' => 2026, 'month' => 1, 'amount' => 75,
        ]);

        $row = $this->service->ytdComparison(2026, Carbon::create(2026, 3, 15))
            ->firstWhere('category_id', $unbudgeted->id);

        $this->assertNotNull($row, 'category with no budgets row should still be present, not dropped');
        $this->assertSame(0.0, $row->annual_budget);
        $this->assertSame(0.0, $row->expected_ytd);
        $this->assertSame(75.0, $row->actual_ytd);
    }
}
