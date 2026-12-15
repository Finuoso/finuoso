<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetFocusService;
use App\Services\BudgetProjectionService;
use App\Services\BudgetSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetFocusServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetFocusService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new BudgetFocusService(new BudgetSummaryService, new BudgetProjectionService(new BudgetSummaryService));
        $this->today = Carbon::create(2026, 8, 9);
    }

    /** @param  array<int, float>  $months  month => amount */
    private function line(string $name, float $budget, array $months, array $attributes = []): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name] + $attributes);

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'amount' => $budget,
            ]);
        }

        foreach ($months as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
            ]);
        }

        return $category;
    }

    public function test_lines_rank_by_dollars_over_not_by_percent(): void
    {
        // 200% of budget, $40 over.
        $this->line('Coffee', 240, [1 => 40, 2 => 40]);
        // 125% of budget, $300 over.
        $this->line('Groceries', 7200, [1 => 750, 2 => 750]);

        $report = $this->service->report(2026, $this->today);

        $this->assertSame('ready', $report['state']);
        $this->assertSame(['Groceries', 'Coffee'], $report['over']->pluck('name')->all());
        $this->assertSame(300.0, $report['over'][0]->over);
        $this->assertSame(340.0, $report['totalOver']);
        $this->assertSame(88, $report['over'][0]->share_pct);
    }

    public function test_the_budget_to_date_follows_tracked_months_not_elapsed_ones(): void
    {
        // Read in August with only two months tracked: $1,300 against two
        // months of budget is over; against eight it would vanish.
        $this->line('Groceries', 7200, [1 => 650, 2 => 650]);

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(2, $report['trackedMonths']);
        $this->assertSame(1200.0, $report['over'][0]->expected);
        $this->assertSame(100.0, $report['over'][0]->over);
    }

    public function test_pattern_separates_a_single_spike_from_a_line_over_most_months(): void
    {
        $this->line('Car repair', 1200, [1 => 100, 2 => 100, 3 => 900, 4 => 100]);
        $this->line('Dining', 1200, [1 => 150, 2 => 160, 3 => 90, 4 => 170]);
        $this->line('Rent', 12000, [1 => 1100, 2 => 1100, 3 => 1100, 4 => 1100]);

        $rows = $this->service->report(2026, $this->today)['over']->keyBy('name');

        $this->assertSame('once', $rows['Car repair']->pattern);
        $this->assertSame(1, $rows['Car repair']->months_over);
        $this->assertFalse($rows['Car repair']->steady);
        $this->assertSame('most', $rows['Dining']->pattern);
        $this->assertSame(3, $rows['Dining']->months_over);
        $this->assertTrue($rows['Rent']->steady);
    }

    public function test_no_pattern_is_claimed_from_fewer_than_three_months(): void
    {
        $this->line('Dining', 1200, [1 => 150, 2 => 160]);

        $row = $this->service->report(2026, $this->today)['over'][0];

        $this->assertNull($row->pattern);
        $this->assertNull($row->steady);
    }

    public function test_an_in_progress_year_projects_and_says_what_lands_on_budget(): void
    {
        // $600 of a $1,200 budget spent in two months; ten months remain.
        $this->line('Dining', 1200, [1 => 300, 2 => 300]);
        // The whole year's budget already gone.
        $this->line('Gifts', 240, [1 => 200, 2 => 100]);

        $report = $this->service->report(2026, $this->today);
        $rows = $report['over']->keyBy('name');

        $this->assertTrue($report['inProgress']);
        $this->assertSame(3600.0, $rows['Dining']->projected);
        $this->assertSame(60.0, $rows['Dining']->to_land);
        $this->assertFalse($rows['Dining']->budget_spent);
        $this->assertNull($rows['Gifts']->to_land);
        $this->assertTrue($rows['Gifts']->budget_spent);
    }

    public function test_a_past_year_carries_no_projection(): void
    {
        $this->line('Dining', 1200, [1 => 300, 2 => 300]);

        $report = $this->service->report(2026, Carbon::create(2027, 3, 1));

        $this->assertFalse($report['inProgress']);
        $this->assertNull($report['over'][0]->projected);
        $this->assertNull($report['over'][0]->to_land);
    }

    public function test_concentration_speaks_for_the_top_three_and_under_lines_offset(): void
    {
        $this->line('A', 1200, [1 => 500]);  // 400 over
        $this->line('B', 1200, [1 => 400]);  // 300 over
        $this->line('C', 1200, [1 => 300]);  // 200 over
        $this->line('D', 1200, [1 => 200]);  // 100 over
        $this->line('Under', 1200, [1 => 40]); // 60 under

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(1000.0, $report['totalOver']);
        $this->assertSame(['count' => 3, 'pct' => 90], $report['concentration']);
        $this->assertSame(60.0, $report['totalUnder']);
    }

    public function test_spending_with_no_budget_is_listed_apart_and_never_ranked(): void
    {
        $this->line('Groceries', 7200, [1 => 700, 2 => 700]);
        $this->line('Hobbies', 0, [1 => 80, 2 => 20]);
        $this->line('Unused', 0, []);

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(['Groceries'], $report['over']->pluck('name')->all());
        $this->assertSame(['Hobbies'], $report['unbudgeted']->pluck('name')->all());
        $this->assertSame(100.0, $report['unbudgetedTotal']);
        $this->assertSame(2, $report['unbudgeted'][0]->months);
    }

    public function test_income_and_transfers_are_left_out(): void
    {
        $this->line('Paycheck', 1200, [1 => 5000], ['cash_flow' => CashFlow::Income]);
        $this->line('To Savings', 1200, [1 => 5000], ['cash_flow' => CashFlow::Transfer]);
        $this->line('Groceries', 7200, [1 => 500]);

        $report = $this->service->report(2026, $this->today);

        $this->assertTrue($report['over']->isEmpty());
        $this->assertSame(100.0, $report['totalUnder']);
    }

    public function test_states_without_figures(): void
    {
        $this->assertSame('no-budget', $this->service->report(2026, $this->today)['state']);

        $this->line('Groceries', 7200, []);
        $this->assertSame('untracked', $this->service->report(2026, $this->today)['state']);

        // A future year has no elapsed months, so tracking in it does not count.
        $this->assertSame('no-budget', $this->service->report(2027, $this->today)['state']);
    }
}
