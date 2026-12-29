<?php

namespace Tests\Unit;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetReportService;
use App\Services\BudgetSummaryService;
use App\Services\YearNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetReportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new BudgetReportService(new BudgetSummaryService, new YearNavigationService);
    }

    private function track(Category $category, int $year, int $month, float $amount): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
        ]);
    }

    public function test_past_years_exclude_the_current_and_future_tracked_years(): void
    {
        $category = Category::factory()->for($this->user)->create();
        foreach ([2024, 2025, 2026, 2027] as $year) {
            $this->track($category, $year, 1, 100);
        }

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));

        $this->assertSame([2024, 2025], $page['pastYears']);
        $this->assertSame(2026, $page['calendarYear']);
        $this->assertSame([2024, 2025, 2026], $page['stacked']['years'], 'future tracked years are clamped out');
    }

    public function test_rows_carry_past_actuals_current_columns_and_next_budget(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($category, 2025, 3, 900);
        $this->track($category, 2025, 7, 300);
        $this->track($category, 2026, 1, 250);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 2400]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2027, 'amount' => 3000]);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->firstWhere('name', 'Groceries');

        $this->assertSame(2027, $page['nextBudgetYear']);
        $this->assertSame([2025 => 1200.0], $row->actuals);
        $this->assertSame(2400.0, $row->current_budget);
        $this->assertSame(250.0, $row->current_actual);
        $this->assertSame(3000.0, $row->next_budget);
    }

    /**
     * Reading 2024 from 2026: the columns, the budget/actual pair and the
     * next-budget column all move back with the selector. A past year is
     * complete, so its "YTD" figure is the whole year — monthsElapsed answers 12
     * and no extra proration is needed anywhere.
     */
    public function test_a_past_vantage_year_moves_every_comparison_back(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($category, 2023, 4, 700);
        $this->track($category, 2024, 2, 600);
        $this->track($category, 2024, 11, 900);
        $this->track($category, 2025, 1, 5000);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2024, 'amount' => 1800]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2025, 'amount' => 2000]);

        $page = $this->service->multiYear(2024, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->firstWhere('name', 'Groceries');

        $this->assertSame([2023], $page['pastYears'], 'columns stop below the year being read');
        $this->assertSame(12, $page['monthsElapsed'], 'a finished year is twelve months of window');
        $this->assertSame(2025, $page['nextBudgetYear'], 'the next budget after the vantage year');
        $this->assertSame([2023 => 700.0], $row->actuals);
        $this->assertSame(1800.0, $row->current_budget);
        $this->assertSame(1500.0, $row->current_actual, "2024's whole year, not a to-date slice");
        $this->assertSame(2000.0, $row->next_budget);
    }

    /** The two sections that list years rather than compare them stay on the calendar. */
    public function test_a_past_vantage_year_leaves_the_all_years_sections_alone(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        foreach ([2024, 2025, 2026] as $year) {
            $this->track($income, $year, 1, 4000);
            $this->track($expense, $year, 1, 3000);
        }

        $from2024 = $this->service->multiYear(2024, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $from2026 = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));

        $this->assertSame([2024, 2025, 2026], $from2024['stacked']['years']);
        $this->assertSame($from2026['stacked'], $from2024['stacked'], 'Totals by Year is the exception');
        $this->assertSame($from2026['savingsRate'], $from2024['savingsRate'], 'and so is the savings-rate trend');
    }

    public function test_top_movers_compare_the_vantage_year_with_the_one_before_it(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($groceries, 2023, 3, 400);
        $this->track($groceries, 2023, 11, 50);
        $this->track($groceries, 2024, 3, 500);
        $this->track($groceries, 2024, 11, 100);
        // The calendar year's own move must not be the one reported.
        $this->track($groceries, 2025, 3, 9000);
        $this->track($groceries, 2026, 3, 50);

        $movers = $this->service->multiYear(2024, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9))['topMovers'];

        $this->assertCount(1, $movers);
        $this->assertSame(450.0, $movers[0]->prior);
        $this->assertSame(600.0, $movers[0]->current, 'a finished year counts all twelve months');
        $this->assertSame(150.0, $movers[0]->change);
    }

    /** A year that has not happened has no actuals to claim and nothing to compare. */
    public function test_a_future_vantage_year_has_no_window_and_no_movers(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $this->track($category, 2025, 1, 500);
        $this->track($category, 2026, 1, 500);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2028, 'amount' => 1200]);

        $page = $this->service->multiYear(2028, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->first();

        $this->assertSame(0, $page['monthsElapsed']);
        $this->assertSame([2025, 2026], $page['pastYears'], 'the calendar year is a past column from here');
        $this->assertTrue($page['topMovers']->isEmpty());
        $this->assertSame(1200.0, $row->current_budget);
        $this->assertSame(0.0, $row->current_actual, 'the view renders this as an em dash');
    }

    /** The in-progress calendar year divides by its tracked months even as a past column. */
    public function test_a_past_column_that_is_the_calendar_year_scales_by_tracked_months(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($category, 2025, 1, 2400);
        $this->track($category, 2026, 1, 400);
        $this->track($category, 2026, 2, 400);

        $page = $this->service->multiYear(2027, BudgetAmountDisplay::Monthly, Carbon::create(2026, 4, 15));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->firstWhere('name', 'Groceries');

        $this->assertSame(2400.0, $row->actuals[2025], 'one tracked month of a finished year');
        $this->assertSame(400.0, $row->actuals[2026], '800 ÷ 2 tracked months, not ÷ 4 elapsed');
    }

    public function test_next_budget_year_is_null_without_a_future_budget(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 1200]);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->first();

        $this->assertNull($page['nextBudgetYear']);
        $this->assertNull($row->next_budget);
        $this->assertNull($page['net']['nextBudget']);
    }

    public function test_monthly_display_divides_each_year_by_its_tracked_months_and_budgets_by_twelve(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        foreach (range(1, 12) as $month) {
            $this->track($category, 2024, $month, 90);
        }
        $this->track($category, 2025, 1, 200);
        $this->track($category, 2025, 7, 400);
        $this->track($category, 2026, 1, 100);
        $this->track($category, 2026, 2, 500);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 1200]);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, Carbon::create(2026, 4, 15));
        $row = $page['sections'][CashFlow::Expense->value]->flatten(1)->firstWhere('name', 'Groceries');

        $this->assertEquals([2024 => 90.0, 2025 => 300.0], $row->actuals, 'twelve months, then two');
        $this->assertSame(100.0, $row->current_budget, 'budget ÷ 12');
        $this->assertSame(300.0, $row->current_actual, '600 YTD ÷ 2 tracked months');
        $this->assertSame([2024 => 12, 2025 => 2, 2026 => 2], $page['monthCounts']);

        // Totals by Year divides the same way, so the chart and the table agree.
        $bars = $page['stacked']['sections'][CashFlow::Expense->value]['groups'][0]['values'];
        $this->assertEquals([2024 => 90.0, 2025 => 300.0, 2026 => 300.0], $bars);
    }

    /** One divisor per year, every cash flow: a line's blank month is $0, and the columns still add up. */
    public function test_monthly_subtotals_and_net_add_up_when_lines_skip_months(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent', 'group_name' => 'Home']);
        $repairs = Category::factory()->for($this->user)->create(['name' => 'Repairs', 'group_name' => 'Home']);
        foreach ([1, 2, 3, 4] as $month) {
            $this->track($income, 2026, $month, 4000);
        }
        $this->track($rent, 2026, 1, 1200);
        $this->track($rent, 2026, 2, 1200);
        $this->track($repairs, 2026, 3, 600);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, Carbon::create(2026, 9, 15));
        $home = $page['sections'][CashFlow::Expense->value]['Home'];

        $this->assertSame(4, $page['monthsTracked']);
        $this->assertSame(600.0, $home->firstWhere('name', 'Rent')->current_actual);
        $this->assertSame(150.0, $home->firstWhere('name', 'Repairs')->current_actual);
        $this->assertSame(3250.0, $page['net']['currentActual'], '4000 − (600 + 150)');
    }

    /** One entry makes the month in progress a whole one, so the page is told to say so. */
    public function test_the_month_in_progress_counts_once_it_has_an_entry_and_is_named(): void
    {
        $category = Category::factory()->for($this->user)->create();
        foreach ([9, 10, 11] as $month) {
            $this->track($category, 2026, $month, 3426);
        }
        $actual = fn (array $page) => $page['sections'][CashFlow::Expense->value]->flatten(1)->first()->current_actual;

        $before = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, Carbon::create(2026, 12, 28));
        $this->assertSame(3426.0, $actual($before));
        $this->assertNull($before['openMonth']);

        $this->track($category, 2026, 12, 600);

        $after = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, Carbon::create(2026, 12, 28));
        $this->assertSame(2719.5, $actual($after), '10,878 ÷ 4');
        $this->assertSame('December 2026', $after['openMonth']);

        $later = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, Carbon::create(2027, 1, 3));
        $this->assertNull($later['openMonth'], 'the year ended, and so did the month');
    }

    public function test_stacked_slots_follow_descending_totals_and_fold_a_ninth_group_into_other(): void
    {
        foreach (range(1, 9) as $i) {
            $category = Category::factory()->for($this->user)->create(['group_name' => 'Group'.$i]);
            // Group1 largest, Group9 smallest
            $this->track($category, 2025, 1, 1000 - $i * 100);
        }

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $groups = $page['stacked']['sections'][CashFlow::Expense->value]['groups'];

        $this->assertCount(8, $groups);
        $this->assertSame('Group1', $groups[0]['name']);
        $this->assertSame(1, $groups[0]['slot']);
        $this->assertSame('Other', $groups[7]['name']);
        $this->assertSame(8, $groups[7]['slot']);
        // Groups 8 and 9 folded: 200 + 100
        $this->assertSame(300.0, $groups[7]['values'][2025]);
    }

    public function test_stacked_group_categories_sum_to_the_group_total_and_fold_the_smallest_into_other(): void
    {
        foreach (range(1, 8) as $i) {
            $category = Category::factory()->for($this->user)->create(['group_name' => 'Housing', 'name' => 'Cat'.$i]);
            $this->track($category, 2025, 1, 800 - $i * 50);
        }

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $group = collect($page['stacked']['sections'][CashFlow::Expense->value]['groups'])
            ->firstWhere('name', 'Housing');

        // Top 6 kept, the smallest folds into the group's own "Other".
        $this->assertCount(7, $group['categories']);
        $this->assertSame('Cat1', $group['categories'][0]['name']);
        $this->assertSame('Other', $group['categories'][6]['name']);

        $sum = 0.0;
        foreach ($group['categories'] as $category) {
            $sum += $category['values'][2025] ?? 0;
        }
        $this->assertSame($group['values'][2025], round($sum, 2), 'the group total is exactly its categories summed');
    }

    public function test_a_ninth_group_folded_into_the_top_level_other_carries_no_categories(): void
    {
        foreach (range(1, 9) as $i) {
            $category = Category::factory()->for($this->user)->create(['group_name' => 'Group'.$i]);
            $this->track($category, 2025, 1, 1000 - $i * 100);
        }

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $groups = $page['stacked']['sections'][CashFlow::Expense->value]['groups'];

        $this->assertSame('Other', $groups[7]['name']);
        $this->assertSame([], $groups[7]['categories']);
    }

    public function test_net_excludes_transfers(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        $transfer = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);
        $this->track($income, 2025, 1, 5000);
        $this->track($expense, 2025, 1, 3000);
        $this->track($transfer, 2025, 1, 800);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));

        $this->assertSame(2000.0, $page['net']['byYear'][2025]);
    }

    public function test_top_movers_compare_the_same_window_and_rank_by_absolute_change(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        // Groceries: 300 → 500 in Jan–Mar window (+200); a later month must not count
        $this->track($groceries, 2025, 1, 300);
        $this->track($groceries, 2025, 11, 9999);
        // March was tracked last year and not this one, so it is in neither side.
        $this->track($groceries, 2025, 3, 8888);
        $this->track($groceries, 2026, 1, 500);
        // Fuel: 400 → 100 (−300) — bigger absolute change, ranks first
        $this->track($fuel, 2025, 2, 400);
        $this->track($fuel, 2026, 2, 100);

        $movers = $this->service->topMovers(2026, 3, BudgetAmountDisplay::Annual);

        $this->assertSame(['Fuel', 'Groceries'], $movers->pluck('name')->all());
        $this->assertSame(-300.0, $movers[0]->change);
        $this->assertSame(200.0, $movers[1]->change);
    }

    /** Three tracked months against a whole year read as a drop of nine months' spending. */
    public function test_top_movers_compare_only_the_months_both_years_tracked(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        foreach (range(1, 12) as $month) {
            $this->track($groceries, 2025, $month, 500);
        }
        foreach ([9, 10, 11] as $month) {
            $this->track($groceries, 2026, $month, 520);
        }
        $today = Carbon::create(2026, 12, 20);

        $annual = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, $today);
        $this->assertSame(3, $annual['moverMonths']);
        $this->assertSame(1500.0, $annual['topMovers'][0]->prior);
        $this->assertSame(60.0, $annual['topMovers'][0]->change);

        $monthly = $this->service->multiYear(2026, BudgetAmountDisplay::Monthly, $today);
        $this->assertSame(500.0, $monthly['topMovers'][0]->prior);
        $this->assertSame(20.0, $monthly['topMovers'][0]->change);
    }

    public function test_top_movers_are_empty_when_the_years_share_no_tracked_month(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $this->track($category, 2025, 1, 500);
        $this->track($category, 2026, 2, 500);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));

        $this->assertTrue($page['topMovers']->isEmpty());
        $this->assertSame(0, $page['moverMonths']);
    }

    public function test_top_movers_are_empty_when_the_prior_year_has_no_tracking(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $this->track($category, 2026, 1, 500);

        $this->assertTrue($this->service->topMovers(2026, 3, BudgetAmountDisplay::Annual)->isEmpty());
    }

    public function test_savings_rate_is_null_for_a_year_without_income(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        $this->track($income, 2024, 1, 4000);
        $this->track($expense, 2024, 1, 3000);
        $this->track($expense, 2025, 1, 500);

        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));

        $this->assertSame([2024, 2025], $page['savingsRate']['years']);
        $this->assertSame(0.25, $page['savingsRate']['rates'][0]);
        $this->assertNull($page['savingsRate']['rates'][1]);
    }

    public function test_summary_gauges_are_null_for_a_future_or_untracked_year(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2027, 'amount' => 1200]);

        $future = $this->service->summary(2027, Carbon::create(2026, 8, 9));
        $untracked = $this->service->summary(2026, Carbon::create(2026, 8, 9));

        $this->assertNull($future['spendGauge']);
        $this->assertNull($future['cashGauge']);
        $this->assertNull($future['monthly']);
        $this->assertNull($untracked['spendGauge'], 'a tracked-nothing year must not claim $0 spending');
        $this->assertNull($untracked['cashGauge']);
        $this->assertNull($untracked['monthly'], 'a budget with no tracked months draws no over/under chart');
    }

    public function test_summary_builds_gauges_and_monthly_deltas(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 60000]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 24000]);
        $this->track($income, 2026, 1, 5000);
        $this->track($income, 2026, 2, 5000);
        $this->track($expense, 2026, 1, 1500);
        $this->track($expense, 2026, 2, 2500);

        $summary = $this->service->summary(2026, Carbon::create(2026, 2, 20));

        $this->assertSame(4000.0, $summary['spendGauge']['views']['annual_total']['value']);
        $this->assertSame(24000.0, $summary['spendGauge']['views']['annual_total']['reference'], 'the whole year, not prorated');
        $this->assertSame(2000.0, $summary['spendGauge']['views']['monthly_average']['value'], '4000 ÷ 2 tracked months');
        $this->assertSame(2000.0, $summary['spendGauge']['views']['monthly_average']['reference'], '24000 ÷ 12');
        $this->assertSame(2, $summary['spendGauge']['monthsWithData']);
        // 10,000 income − 4,000 spent over two tracked months. The plan it is
        // measured against prorates to the same window: (60,000 − 24,000) × 2/12.
        $this->assertSame(6000.0, $summary['cashGauge']['trackedViews']['year_to_date']['value']);
        $this->assertSame(6000.0, $summary['cashGauge']['trackedViews']['year_to_date']['reference']);
        $this->assertSame(3000.0, $summary['cashGauge']['trackedViews']['monthly_average']['value'], '6000 ÷ 2 tracked months');
        $this->assertSame(3000.0, $summary['cashGauge']['trackedViews']['monthly_average']['reference']);
        $this->assertSame(2000.0, $summary['monthly']['budgetPerMonth']);
        $this->assertSame(1500.0, $summary['monthly']['actuals'][1]);
        $this->assertSame(2500.0, $summary['monthly']['actuals'][2]);
        $this->assertNull($summary['monthly']['actuals'][3], 'months past the window are null');
    }

    /**
     * Nothing in the summary block takes the page's amount unit — every card that
     * has one carries its own select and every view it could pick. The signature
     * is the enforcement (there is no unit to pass); this pins the payload shape
     * that makes it possible.
     */
    public function test_the_summary_block_carries_every_view_rather_than_one_unit(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 60000]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 24000]);
        $this->track($expense, 2026, 1, 1500);

        $summary = $this->service->summary(2026, Carbon::create(2026, 2, 20));

        $this->assertSame(
            ['annual_total', 'monthly_average'],
            array_keys($summary['spendGauge']['views']),
        );
        $this->assertSame(
            ['year_to_date', 'monthly_average'],
            array_keys($summary['cashGauge']['trackedViews']),
        );
        $this->assertArrayNotHasKey('value', $summary['cashGauge'], 'the card picks a view; the payload names none');
    }

    public function test_the_spend_gauge_averages_over_tracked_months_not_elapsed_ones(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 24000]);
        foreach ([1, 2, 3] as $month) {
            $this->track($expense, 2026, $month, 2500);
        }

        // June: six months elapsed, three of them tracked. Dividing by six would
        // report $1,250 a month against a $2,000 budget and call it a surplus.
        $summary = $this->service->summary(2026, Carbon::create(2026, 6, 15));

        $this->assertSame(3, $summary['spendGauge']['monthsWithData']);
        $this->assertSame(2500.0, $summary['spendGauge']['views']['monthly_average']['value'], '7500 ÷ 3 tracked months');
        $this->assertSame(2000.0, $summary['spendGauge']['views']['monthly_average']['reference']);
        $this->assertSame(7500.0, $summary['spendGauge']['views']['annual_total']['value']);
        // April and May are finished and hold nothing, so the year's whole
        // budget would call them two months of spending $0.
        $this->assertSame(2, $summary['spendGauge']['missingMonths']);
        $this->assertSame(6000.0, $summary['spendGauge']['views']['annual_total']['reference'], '24000 × 3/12');
        $this->assertSame(24000.0, $summary['spendGauge']['annualBudget']);
    }

    public function test_the_month_in_progress_is_never_a_missing_one(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 24000]);
        foreach ([1, 2, 3] as $month) {
            $this->track($expense, 2026, $month, 2500);
        }

        $april = $this->service->summary(2026, Carbon::create(2026, 4, 15))['spendGauge'];
        $this->assertSame(0, $april['missingMonths']);
        $this->assertSame(24000.0, $april['views']['annual_total']['reference'], 'the whole year, not prorated');

        // The same three months, looked back on: nine are missing.
        $later = $this->service->summary(2026, Carbon::create(2027, 2, 1))['spendGauge'];
        $this->assertSame(9, $later['missingMonths']);
        $this->assertSame(6000.0, $later['views']['annual_total']['reference']);
    }

    public function test_the_spend_gauge_is_null_when_only_income_is_tracked(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 24000]);
        $this->track($income, 2026, 1, 5000);

        $summary = $this->service->summary(2026, Carbon::create(2026, 2, 20));

        $this->assertNull($summary['spendGauge'], 'no expense month tracked is not a month of zero spending');
        $this->assertNotNull($summary['cashGauge'], 'the cash gauge still has something to say');
    }

    /** Three tracked months of a year were read against a plan for all twelve. */
    public function test_the_cash_gauge_measures_tracked_months_against_the_plan_for_those_months(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        $transfer = Category::factory()->for($this->user)->transfer()->create();
        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 46800]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 40632]);
        Budget::factory()->for($this->user)->create(['category_id' => $transfer->id, 'year' => 2026, 'amount' => 1200]);
        foreach ([9, 10, 11] as $month) {
            $this->track($income, 2026, $month, 4200);
            $this->track($expense, 2026, $month, 3426);
            $this->track($transfer, 2026, $month, 100);
        }

        $summary = $this->service->summary(2026, Carbon::create(2026, 12, 20));

        $this->assertSame(3, $summary['monthsTracked']);
        $this->assertSame(12, $summary['monthsElapsed']);
        $this->assertSame(3, $summary['cashGauge']['monthsTracked']);
        // (46,800 − 40,632) × 3/12, with the transfers in neither figure.
        $this->assertSame(
            ['value' => 2322.0, 'reference' => 1542.0],
            $summary['cashGauge']['trackedViews']['year_to_date'],
        );
        $this->assertSame(
            ['value' => 774.0, 'reference' => 514.0],
            $summary['cashGauge']['trackedViews']['monthly_average'],
        );
    }

    public function test_a_completed_past_year_gauges_all_twelve_months(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2025, 'amount' => 24000]);
        foreach (range(1, 12) as $month) {
            $this->track($expense, 2025, $month, 1900);
        }

        $summary = $this->service->summary(2025, Carbon::create(2026, 6, 15));

        $this->assertSame(12, $summary['spendGauge']['monthsWithData']);
        $this->assertSame(22800.0, $summary['spendGauge']['views']['annual_total']['value']);
        $this->assertSame(1900.0, $summary['spendGauge']['views']['monthly_average']['value']);
    }

    public function test_everything_is_empty_for_a_user_with_no_data(): void
    {
        $page = $this->service->multiYear(2026, BudgetAmountDisplay::Annual, Carbon::create(2026, 8, 9));
        $summary = $this->service->summary(2026, Carbon::create(2026, 8, 9));

        $this->assertSame([], $page['pastYears']);
        $this->assertNull($page['nextBudgetYear']);
        $this->assertTrue($page['sections']->isEmpty());
        $this->assertTrue($page['topMovers']->isEmpty());
        $this->assertSame([], $page['savingsRate']['years']);
        $this->assertNull($summary['spendGauge']);
        $this->assertNull($summary['cashGauge']);
        $this->assertNull($summary['monthly']);
    }
}
