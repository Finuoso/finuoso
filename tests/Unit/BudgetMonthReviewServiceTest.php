<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\User;
use App\Services\BudgetMonthReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsBudgetHistory;
use Tests\TestCase;

class BudgetMonthReviewServiceTest extends TestCase
{
    use BuildsBudgetHistory;
    use RefreshDatabase;

    private User $user;

    private BudgetMonthReviewService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = app(BudgetMonthReviewService::class);
        $this->today = Carbon::create(2026, 10, 15);
    }

    private function row(array $report, string $name): object
    {
        return $report['sections']->flatten(1)->firstWhere('name', $name);
    }

    public function test_the_latest_tracked_month_is_set_beside_its_three_yardsticks(): void
    {
        $this->monthHousehold();

        $report = $this->service->report(2026, null, $this->today);

        $this->assertSame('ready', $report['state']);
        $this->assertSame(10, $report['month']);
        $this->assertSame([7, 8, 9, 10], $report['trackedMonths']);
        $this->assertSame([[2026, 9], [2026, 8], [2026, 7]], $report['trailing']);

        $groceries = $this->row($report, 'Groceries');
        $this->assertSame(800.0, $groceries->actual);
        $this->assertSame(500.0, $groceries->budget);
        $this->assertSame(300.0, $groceries->vs_budget);
        $this->assertSame(500.0, $groceries->recent);
        $this->assertSame(450.0, $groceries->last_year);
        // No budget is no difference from one, rather than a difference from zero.
        $this->assertNull($this->row($report, 'Gifts')->vs_budget);
    }

    public function test_left_over_is_worked_for_each_yardstick(): void
    {
        $this->monthHousehold();

        $left = $this->service->report(2026, null, $this->today)['left'];

        $this->assertSame(4170.0, $left['actual']);
        $this->assertSame(4500.0, $left['budget']);
        $this->assertSame(4500.0, $left['recent']);
        $this->assertSame(4050.0, $left['last_year']);
    }

    public function test_the_lists_name_what_ran_over_and_what_was_unlike_recent_months(): void
    {
        $this->monthHousehold();

        $report = $this->service->report(2026, null, $this->today);

        $this->assertSame(['Groceries'], $report['overBudget']->pluck('name')->all());
        $this->assertSame(['Groceries', 'Gifts'], $report['unusual']->pluck('name')->all());
    }

    public function test_a_month_back_at_a_level_it_was_just_at_is_not_unusual(): void
    {
        // One holiday in July drags the average up for three months after it.
        $this->historyLine('Rent', CashFlow::Expense, [], [2026 => array_fill(6, 5, 1000.0)]);
        $this->historyLine('Vacation', CashFlow::Expense, [], [2026 => [7 => 2200.0]]);

        $this->assertSame(['Vacation'], $this->service->report(2026, 7, $this->today)['unusual']->pluck('name')->all());

        $october = $this->service->report(2026, 10, $this->today);
        $this->assertSame(733.33, $october['sections']->flatten(1)->firstWhere('name', 'Vacation')->recent);
        $this->assertTrue($october['unusual']->isEmpty());
    }

    public function test_a_chosen_month_has_its_own_comparisons(): void
    {
        $this->monthHousehold();

        $report = $this->service->report(2026, 8, $this->today);

        $this->assertSame(8, $report['month']);
        // July, then back past nine untracked months to last October.
        $this->assertSame([[2026, 7], [2025, 10]], $report['trailing']);
        $this->assertSame(425.0, $this->row($report, 'Groceries')->recent);
        // August 2025 was never tracked, which is not the same as nothing spent.
        $this->assertFalse($report['hasLastYear']);
        $this->assertNull($this->row($report, 'Groceries')->last_year);
        $this->assertNull($report['left']['last_year']);
    }

    public function test_the_recent_average_skips_untracked_months_and_reaches_into_last_year(): void
    {
        $this->monthHousehold();

        $report = $this->service->report(2026, 7, $this->today);

        $this->assertSame([[2025, 10]], $report['trailing']);
        $this->assertSame(450.0, $this->row($report, 'Groceries')->recent);
    }

    public function test_a_month_with_nothing_tracked_falls_back_to_the_latest(): void
    {
        $this->monthHousehold();

        $this->assertSame(10, $this->service->report(2026, 3, $this->today)['month']);
    }

    public function test_the_first_month_ever_tracked_has_nothing_before_it(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], [2026 => [1 => 1000.0]]);

        $report = $this->service->report(2026, null, $this->today);

        $this->assertSame([], $report['trailing']);
        $this->assertNull($this->row($report, 'Rent')->recent);
        $this->assertTrue($report['unusual']->isEmpty());
    }

    public function test_states_without_a_month(): void
    {
        $this->assertSame('empty', $this->service->report(2026, null, $this->today)['state']);

        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], []);

        $this->assertSame('untracked', $this->service->report(2026, null, $this->today)['state']);
    }
}
