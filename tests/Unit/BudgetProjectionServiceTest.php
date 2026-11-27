<?php

namespace Tests\Unit;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetProjectionService;
use App\Services\BudgetSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetProjectionServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetProjectionService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new BudgetProjectionService(new BudgetSummaryService);
        $this->today = Carbon::create(2026, 8, 9);
    }

    /** @param  array<int, array<int, float>>  $byYear  year => [month => amount] */
    private function line(float $budget, array $byYear): Category
    {
        $category = Category::factory()->for($this->user)->create();

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        }

        foreach ($byYear as $year => $months) {
            foreach ($months as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }

        return $category;
    }

    public function test_without_last_year_the_expected_figure_is_the_run_rate(): void
    {
        $category = $this->line(1200, [2026 => [1 => 300, 2 => 300]]);

        $result = $this->service->yearEnd(2026, $this->today);
        $figure = $result['categories'][$category->id];

        $this->assertSame(2, $result['trackedMonths']);
        $this->assertFalse($result['complete']);
        $this->assertSame(600.0, $figure->actual);
        $this->assertSame(3600.0, $figure->pace);
        $this->assertNull($figure->seasonal);
        // $600 tracked plus ten months at $100.
        $this->assertSame(1600.0, $figure->budget);
        $this->assertSame(3600.0, $figure->expected);
        $this->assertSame('pace', $figure->basis);
        $this->assertSame(1600.0, $figure->low);
        $this->assertSame(3600.0, $figure->high);
    }

    public function test_last_years_remaining_months_carry_the_seasonal_figure(): void
    {
        // A line whose December is the expensive month.
        $last = array_fill(1, 11, 100.0) + [12 => 900.0];
        $category = $this->line(0, [2025 => $last, 2026 => array_fill(1, 6, 100.0)]);

        $figure = $this->service->yearEnd(2026, $this->today)['categories'][$category->id];

        $this->assertSame(1200.0, $figure->pace);
        // 600 tracked + Jul–Nov at 100 + December's 900.
        $this->assertSame(2000.0, $figure->seasonal);
        $this->assertSame(2000.0, $figure->expected);
        $this->assertSame('seasonal', $figure->basis);
    }

    public function test_seasonal_needs_last_year_to_cover_every_remaining_month(): void
    {
        $category = $this->line(0, [2025 => [1 => 100, 2 => 100], 2026 => [1 => 100]]);

        $figure = $this->service->yearEnd(2026, $this->today)['categories'][$category->id];

        $this->assertNull($figure->seasonal);
        $this->assertSame('pace', $figure->basis);
    }

    public function test_a_category_with_no_entry_in_a_tracked_month_spent_nothing_in_it(): void
    {
        $busy = $this->line(0, [2026 => [1 => 100, 2 => 100, 3 => 100, 4 => 100]]);
        $once = $this->line(0, [2026 => [1 => 400]]);

        $result = $this->service->yearEnd(2026, $this->today);

        $this->assertSame(4, $result['trackedMonths']);
        $this->assertSame(1200.0, $result['categories'][$once->id]->pace);
    }

    public function test_a_finished_year_is_simply_what_was_tracked(): void
    {
        $category = $this->line(1200, [2026 => [1 => 300, 2 => 300]]);

        $result = $this->service->yearEnd(2026, Carbon::create(2027, 2, 1));
        $figure = $result['categories'][$category->id];

        $this->assertTrue($result['complete']);
        $this->assertSame(600.0, $figure->expected);
        $this->assertSame('actual', $figure->basis);
        $this->assertNull($figure->pace);
    }

    public function test_before_anything_is_tracked_it_falls_back_to_last_year_then_the_budget(): void
    {
        $withHistory = $this->line(1200, [2025 => [1 => 700, 6 => 800]]);
        $budgetOnly = $this->line(2400, []);
        $nothing = $this->line(0, []);

        $figures = $this->service->yearEnd(2026, $this->today)['categories'];

        $this->assertSame(1500.0, $figures[$withHistory->id]->expected);
        $this->assertSame('seasonal', $figures[$withHistory->id]->basis);
        // Last year tracked something, so a line absent from it spent nothing.
        $this->assertSame(0.0, $figures[$budgetOnly->id]->expected);
        $this->assertSame(0.0, $figures[$nothing->id]->expected);
    }

    public function test_a_year_that_has_not_started_is_its_budget(): void
    {
        $category = $this->line(0, []);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2027, 'amount' => 900]);

        $figure = $this->service->yearEnd(2027, $this->today)['categories'][$category->id];

        $this->assertSame(900.0, $figure->expected);
        $this->assertSame('budget', $figure->basis);
    }
}
