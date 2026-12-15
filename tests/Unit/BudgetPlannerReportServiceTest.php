<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetPlannerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetPlannerReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetPlannerReportService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = app(BudgetPlannerReportService::class);
        // October: ten elapsed months.
        $this->today = Carbon::create(2026, 10, 15);
    }

    /**
     * @param  array<int, float>  $budgets  year => amount
     * @param  array<int, float|array<int, float>>  $tracked  year => a year total (put in January) or [month => amount]
     */
    private function line(string $name, array $budgets, array $tracked, array $attributes = [], array $entry = []): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name] + $attributes);

        foreach ($budgets as $year => $amount) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => $year, 'amount' => $amount]);
        }

        foreach ($tracked as $year => $months) {
            foreach (is_array($months) ? $months : [1 => $months] as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ] + $entry);
            }
        }

        return $category;
    }

    private function row(array $report, string $name): object
    {
        return $report['sections']->flatten(2)->firstWhere('name', $name);
    }

    public function test_the_suggestion_is_this_years_projected_year_end(): void
    {
        $this->line('Groceries', [2026 => 7200], [2026 => array_fill(1, 10, 650.0)]);

        $report = $this->service->report(2026, $this->today);
        $row = $this->row($report, 'Groceries');

        $this->assertSame(2027, $report['planYear']);
        $this->assertTrue($report['currentUsable']);
        $this->assertSame(7800.0, $row->current);
        $this->assertSame(7800.0, $row->suggested);
        $this->assertSame('2026 projected year end', $row->reason);
    }

    public function test_a_thin_year_is_skipped_for_the_latest_tracked_one(): void
    {
        $this->line('Groceries', [2026 => 7200], [2025 => 7000, 2026 => [1 => 900]]);

        $report = $this->service->report(2026, $this->today);
        $row = $this->row($report, 'Groceries');

        $this->assertFalse($report['currentUsable']);
        $this->assertSame(7000.0, $row->suggested);
        $this->assertSame('2025 actual, the latest year tracked', $row->reason);
        $this->assertNull($row->trend);
    }

    public function test_an_unusual_year_gives_way_to_the_average_of_the_others(): void
    {
        $this->line('Car repair', [2026 => 600], [
            2024 => 500, 2025 => 700, 2026 => array_fill(1, 10, 300.0),
        ]);

        $row = $this->row($this->service->report(2026, $this->today), 'Car repair');

        $this->assertSame(3600.0, $row->current);
        $this->assertSame(600.0, $row->suggested);
        $this->assertSame('2026 was unusually high, so the 2024–2025 average', $row->reason);
        $this->assertContains('outlier', array_column($row->flags, 'key'));
    }

    public function test_a_small_difference_is_never_called_unusual(): void
    {
        $this->line('Stamps', [], [2024 => 20, 2025 => 20, 2026 => array_fill(1, 10, 5.0)]);

        $row = $this->row($this->service->report(2026, $this->today), 'Stamps');

        $this->assertSame(60.0, $row->suggested);
        $this->assertNotContains('outlier', array_column($row->flags, 'key'));
    }

    public function test_no_history_carries_the_budget_and_no_budget_suggests_nothing(): void
    {
        $this->line('Planned', [2026 => 1200], []);
        $this->line('Blank', [], []);

        $report = $this->service->report(2026, $this->today);

        $this->assertFalse($report['hasHistory']);
        $this->assertSame(1200.0, $this->row($report, 'Planned')->suggested);
        $this->assertSame('No tracked history, so carried from the 2026 budget', $this->row($report, 'Planned')->reason);
        $this->assertNull($this->row($report, 'Blank')->suggested);
    }

    public function test_a_run_over_budget_is_counted_back_from_the_latest_year(): void
    {
        $this->line('Dining', [2024 => 1000, 2025 => 1000, 2026 => 1000], [
            2024 => 900, 2025 => 1300, 2026 => array_fill(1, 10, 120.0),
        ]);
        $this->line('Gas', [2025 => 2000, 2026 => 2000], [
            2025 => 1500, 2026 => array_fill(1, 10, 120.0),
        ]);

        $report = $this->service->report(2026, $this->today);

        $this->assertContains(
            ['key' => 'run-over', 'label' => 'Over budget 2 years running'],
            $this->row($report, 'Dining')->flags,
        );
        $this->assertContains(
            ['key' => 'run-under', 'label' => 'Under budget 2 years running'],
            $this->row($report, 'Gas')->flags,
        );
        $this->assertSame(2, $report['attentionCount']);
    }

    public function test_unbudgeted_and_unused_lines_are_marked(): void
    {
        $this->line('Hobbies', [], [2026 => array_fill(1, 10, 50.0)]);
        $this->line('Gym', [2026 => 600], []);

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(['unbudgeted'], array_column($this->row($report, 'Hobbies')->flags, 'key'));
        $this->assertSame(['unused'], array_column($this->row($report, 'Gym')->flags, 'key'));
        // Nothing tracked for the line is a real zero once the year has months.
        $this->assertSame(0.0, $this->row($report, 'Gym')->suggested);
    }

    public function test_a_line_gone_quiet_is_marked_even_when_last_year_projects_onto_it(): void
    {
        // Last year's November and December give the projection $100 the line
        // has not actually spent this year.
        $this->line('Gym', [2026 => 600], [2025 => array_fill(1, 12, 50.0)]);
        $this->line('Anchor', [2026 => 120], [2026 => array_fill(1, 10, 10.0)]);

        $row = $this->row($this->service->report(2026, $this->today), 'Gym');

        $this->assertSame(100.0, $row->current);
        $this->assertContains('unused', array_column($row->flags, 'key'));
    }

    public function test_estimated_history_is_marked_and_does_not_count_as_attention(): void
    {
        $this->line('Groceries', [], [2025 => 7000], [], ['source' => TrackingSource::Estimate]);
        $this->line('Anchor', [], [2026 => array_fill(1, 10, 10.0)]);

        $report = $this->service->report(2026, $this->today);

        $this->assertContains('estimated', array_column($this->row($report, 'Groceries')->flags, 'key'));
        $this->assertSame(1, $report['attentionCount']); // Anchor's unbudgeted flag only
    }

    public function test_trend_and_average_read_the_earlier_years(): void
    {
        $this->line('Groceries', [], [
            2023 => 6000, 2024 => 6400, 2025 => 7000, 2026 => array_fill(1, 10, 650.0),
        ]);

        $report = $this->service->report(2026, $this->today);
        $row = $this->row($report, 'Groceries');

        $this->assertSame([2025, 2024, 2023], $report['historyYears']);
        $this->assertSame(7000.0, $row->last);
        $this->assertSame(['direction' => 'up', 'pct' => 11], $row->trend);
        $this->assertSame(6466.67, $row->average);
        $this->assertSame(3, $row->average_years);
    }

    public function test_totals_and_budget_remaining_follow_the_suggestions(): void
    {
        $this->line('Pay', [2026 => 60000], [2026 => array_fill(1, 10, 5000.0)], ['cash_flow' => CashFlow::Income]);
        $this->line('Rent', [2026 => 24000], [2026 => array_fill(1, 10, 2100.0)]);
        $this->line('To savings', [2026 => 6000], [2026 => array_fill(1, 10, 500.0)], ['cash_flow' => CashFlow::Transfer]);

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(25200.0, $report['totals'][CashFlow::Expense->value]['suggested']);
        $this->assertSame(30000.0, $report['remaining']['budget']['amount']);
        $this->assertSame(28800.0, $report['remaining']['suggested']['amount']);
        $this->assertNull($report['remaining']['next_budget']);
    }

    public function test_an_existing_next_year_budget_is_compared_line_by_line(): void
    {
        $this->line('Rent', [2026 => 24000, 2027 => 26000], [2026 => array_fill(1, 10, 2100.0)]);
        $this->line('Gas', [2026 => 2000], [2026 => array_fill(1, 10, 150.0)]);

        $report = $this->service->report(2026, $this->today);

        $this->assertTrue($report['hasNextBudget']);
        $this->assertSame(26000.0, $this->row($report, 'Rent')->next_budget);
        $this->assertSame(800.0, $this->row($report, 'Rent')->gap);
        // A line the new budget has not reached yet reads as zero, not unknown.
        $this->assertSame(0.0, $this->row($report, 'Gas')->next_budget);
        $this->assertSame(-1800.0, $this->row($report, 'Gas')->gap);
    }

    public function test_a_finished_year_plans_from_its_actuals(): void
    {
        $this->line('Groceries', [2025 => 7000], [2025 => 7400]);

        $report = $this->service->report(2025, $this->today);
        $row = $this->row($report, 'Groceries');

        $this->assertTrue($report['complete']);
        $this->assertSame(2026, $report['planYear']);
        $this->assertSame(7400.0, $row->suggested);
        $this->assertSame('2025 actual', $row->reason);
    }

    public function test_only_a_questioned_line_carries_its_repeating_charges(): void
    {
        $gym = $this->line('Gym', [2026 => 600], [2025 => array_fill(1, 12, 50.0)]);
        $anchor = $this->line('Anchor', [2026 => 120], [2026 => array_fill(1, 10, 10.0)]);
        $account = Account::factory()->for($this->user)->create();

        foreach ([$gym, $anchor] as $line) {
            foreach (['2026-05-03', '2026-06-03', '2026-07-03', '2026-08-03'] as $date) {
                Transaction::factory()->for($this->user)->for($account)->create([
                    'date' => $date, 'amount' => -50, 'payee' => 'Planet Fitness', 'category_id' => $line->id,
                ]);
            }
        }

        $report = $this->service->report(2026, $this->today);
        $row = $this->row($report, 'Gym');

        // It informs and changes nothing: the suggestion (last year's November
        // and December, projected onto a quiet line) and the flag both stand.
        $this->assertSame(100.0, $row->suggested);
        $this->assertContains('unused', array_column($row->flags, 'key'));
        $this->assertCount(1, $row->recurring);
        $this->assertTrue($row->recurring[0]->lapsed);
        $this->assertSame([], $row->items);

        // A line running to plan has the same ledger and is left alone.
        $this->assertSame([], $this->row($report, 'Anchor')->recurring);
    }
}
