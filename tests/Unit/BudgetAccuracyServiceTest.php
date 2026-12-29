<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetAccuracyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsBudgetHistory;
use Tests\TestCase;

class BudgetAccuracyServiceTest extends TestCase
{
    use BuildsBudgetHistory;
    use RefreshDatabase;

    private User $user;

    private BudgetAccuracyService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = app(BudgetAccuracyService::class);
        $this->today = Carbon::create(2026, 10, 15);
    }

    private function row(array $report, string $name): object
    {
        return $report['sections']->flatten(1)->flatMap(fn (array $group) => $group['rows'])->firstWhere('name', $name);
    }

    public function test_each_year_is_measured_over_the_months_it_tracked(): void
    {
        $this->accuracyHousehold();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame('ready', $report['state']);
        $this->assertSame([2025, 2026], $report['years']);

        // Ten tracked months of 2026 against ten twelfths of its budget.
        $groceries = $this->row($report, 'Groceries')->cells;
        $this->assertSame(5000.0, $groceries[2026]->budget);
        $this->assertSame(1500.0, $groceries[2026]->diff);
        $this->assertSame(30, $groceries[2026]->pct);
        $this->assertSame('over', $groceries[2026]->verdict);
        $this->assertSame(6000.0, $groceries[2025]->budget);
        $this->assertSame('on', $this->row($report, 'Rent')->cells[2026]->verdict);
    }

    public function test_the_typical_miss_does_not_cancel_and_the_net_does(): void
    {
        $this->accuracyHousehold();

        $summary = $this->service->report(2026, $this->today)['summaries'][2026];

        $this->assertSame(10, $summary['trackedMonths']);
        $this->assertSame(3, $summary['lines']);
        $this->assertSame(1, $summary['onPlan']);
        // (0 + 1,500 + 500) over 17,000 of budget, though the net is only 1,000 over.
        $this->assertSame(12, $summary['typicalMiss']);
        $this->assertSame(17000.0, $summary['budget'][CashFlow::Expense->value]);
        $this->assertSame(18080.0, $summary['actual'][CashFlow::Expense->value]);
        $this->assertSame(80.0, $summary['unbudgeted']);
        $this->assertSame(-17000.0, $summary['leftPlanned']);
        $this->assertSame(-18080.0, $summary['leftActual']);
    }

    public function test_a_line_that_misses_the_same_way_every_year_is_named(): void
    {
        $this->accuracyHousehold();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(['Groceries'], $report['over']->pluck('name')->all());
        $this->assertSame(1350.0, $report['over'][0]->average_miss);
        $this->assertSame(['Gas'], $report['under']->pluck('name')->all());
        $this->assertSame(-550.0, $report['under'][0]->average_miss);
        $this->assertSame('on', $this->row($report, 'Rent')->tendency);
        // One year of spending and never a budget is no record at all.
        $this->assertNull($this->row($report, 'Fun')->tendency);
        $this->assertSame('unbudgeted', $this->row($report, 'Fun')->cells[2026]->verdict);
    }

    public function test_a_group_is_judged_whole(): void
    {
        $this->accuracyHousehold();

        $group = $this->service->report(2026, $this->today)['sections'][CashFlow::Expense->value]['Home'];

        // 18,080 against 17,000: lines over and under cancel, and the unbudgeted line counts.
        $this->assertSame(1080.0, $group['cells'][2026]->diff);
        $this->assertSame('on', $group['cells'][2026]->verdict);
    }

    public function test_a_half_tracked_year_is_not_a_budget_twice_too_large(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2024 => 12000], [2024 => array_fill(1, 6, 1000.0)]);

        $report = $this->service->report(2024, $this->today);

        $this->assertSame(6, $report['summaries'][2024]['trackedMonths']);
        $this->assertSame('on', $this->row($report, 'Rent')->cells[2024]->verdict);
    }

    public function test_months_typed_ahead_and_later_years_are_left_out(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2025 => 12000, 2026 => 12000],
            [2025 => array_fill(1, 12, 1000.0), 2026 => array_fill(1, 12, 1000.0)]);

        $this->assertSame(10, $this->service->report(2026, $this->today)['summaries'][2026]['trackedMonths']);
        $this->assertSame([2025], $this->service->report(2025, $this->today)['years']);
    }

    /**
     * Groceries ran $900 a month for six months, then the last four were
     * filled from the budget at $500. Counted, they pulled the line to
     * $7,400 against $5,000 of budget, a miss softened by months that are
     * the budget by construction. Left out, it is six real months against
     * six months of budget: $5,400 against $3,000.
     */
    public function test_estimated_months_are_left_out_of_both_halves(): void
    {
        $groceries = $this->historyLine('Groceries', CashFlow::Expense, [2026 => 6000], [2026 => array_fill(1, 6, 900.0)]);
        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], [2026 => array_fill(1, 10, 1000.0)]);

        foreach (range(7, 10) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $groceries->id, 'year' => 2026, 'month' => $month,
                'amount' => 500, 'source' => TrackingSource::Estimate,
            ]);
        }

        $report = $this->service->report(2026, $this->today);
        $cell = $this->row($report, 'Groceries')->cells[2026];

        $this->assertSame(3000.0, $cell->budget);
        $this->assertSame(5400.0, $cell->actual);
        $this->assertSame('over', $cell->verdict);
        // Rent's ten real months are untouched by Groceries' estimates.
        $this->assertSame(10000.0, $this->row($report, 'Rent')->cells[2026]->budget);
        $this->assertSame(10, $report['summaries'][2026]['trackedMonths']);
        $this->assertTrue($report['summaries'][2026]['estimated']);
    }

    public function test_a_year_of_nothing_but_estimates_is_not_compared(): void
    {
        $rent = $this->historyLine('Rent', CashFlow::Expense, [2025 => 12000, 2026 => 12000], [2026 => array_fill(1, 10, 1000.0)]);

        foreach (range(1, 12) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $rent->id, 'year' => 2025, 'month' => $month,
                'amount' => 1000, 'source' => TrackingSource::Estimate,
            ]);
        }

        $this->assertSame([2026], $this->service->report(2026, $this->today)['years']);
    }

    public function test_states_without_a_comparison(): void
    {
        $this->assertSame('empty', $this->service->report(2026, $this->today)['state']);

        $this->historyLine('Rent', CashFlow::Expense, [], [2026 => [1 => 1000.0]]);

        $this->assertSame('no-history', $this->service->report(2026, $this->today)['state']);
    }
}
