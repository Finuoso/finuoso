<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Year-End Forecast as a page: its route under the year, its empty states,
 * the closing card's two forms and its CSV. The arithmetic is
 * BudgetForecastServiceTest's.
 */
class BudgetForecastReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 15));
        $this->user = $this->signIn();
    }

    private function line(string $name, CashFlow $flow, float $budget, array $tracked): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => $flow, 'group_name' => 'Home']);

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        }

        foreach ($tracked as $year => $months) {
            foreach ($months as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }
    }

    private function household(): void
    {
        $this->line('Pay', CashFlow::Income, 60000, [2026 => array_fill(1, 10, 5000.0)]);
        $this->line('Rent', CashFlow::Expense, 24000, [2026 => array_fill(1, 10, 2100.0)]);
    }

    /** An estimated worksheet cell, as Fill from budget or Copy a month stores one. */
    private function estimate(string $name, int $month, float $amount): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => Category::query()->where('name', $name)->value('id'),
            'year' => 2026, 'month' => $month, 'amount' => $amount, 'source' => TrackingSource::Estimate,
        ]);
    }

    public function test_lines_resting_on_estimates_are_named_on_the_page_and_in_the_file(): void
    {
        $this->line('Groceries', CashFlow::Expense, 7200, [2026 => array_fill(1, 6, 600.0)]);
        $this->line('Rent', CashFlow::Expense, 12000, [2026 => array_fill(1, 7, 1000.0)]);
        $this->estimate('Groceries', 7, 600);
        // Typed ahead of the clock (August 9): no report reads it yet.
        $this->estimate('Rent', 11, 1000);

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSee('Groceries includes')
            ->assertSee('estimated months, filled from the budget or copied from another month')
            ->assertDontSee('Rent includes');

        $body = $this->get('/reports/budget/2026/export?report=forecast')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Includes estimated months",Groceries', $body);
    }

    public function test_a_year_without_estimates_names_none(): void
    {
        $this->line('Rent', CashFlow::Expense, 12000, [2026 => array_fill(1, 7, 1000.0)]);

        $this->get('/reports/budget/2026/forecast')->assertOk()->assertDontSee('estimated months');
        $body = $this->get('/reports/budget/2026/export?report=forecast')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Includes estimated months', $body);
    }

    public function test_the_forecast_leads_with_what_is_left_over(): void
    {
        $this->household();

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSee('Year-End Forecast — 2026')
            ->assertSeeInOrder(['Projected left over at year end', '$34,800.00', 'Against the budget', '$1,200.00', 'Left over so far', '$29,000.00'])
            ->assertSeeInOrder(['If the rest of the year', 'The rest of the year goes to budget', '$35,000.00'])
            ->assertSeeInOrder(['Furthest from plan', 'Rent'])
            ->assertSee('Show every line')
            ->assertSee('>Year-End Forecast</option>', false)
            ->assertSee('id="exportReportModal"', false);
    }

    public function test_spare_money_lists_destinations_without_ranking_them(): void
    {
        $this->household();
        DebtAccount::factory()->for($this->user)->create(['balance' => 4000]);

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSeeInOrder(['Where it could go', 'Debts', '$4,000.00', 'Retirement', 'In alphabetical order'])
            ->assertDontSee('is projected to end');
    }

    public function test_a_year_ending_short_points_at_where_to_focus_instead(): void
    {
        $this->line('Rent', CashFlow::Expense, 24000, [2026 => array_fill(1, 10, 2100.0)]);

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSee('2026 is projected to end')
            ->assertSee(route('reports.budget.focus', 2026), false)
            ->assertDontSee('Where it could go');
    }

    public function test_earlier_years_appear_once_there_are_some(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [2025 => array_fill(1, 12, 4000.0), 2026 => array_fill(1, 10, 5000.0)]);

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSeeInOrder(['The same point in earlier years', '2026', '$50,000.00', '2025', '$40,000.00']);
    }

    public function test_a_finished_year_reads_as_how_it_ended(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [2025 => array_fill(1, 12, 4000.0)]);

        $this->get('/reports/budget/2025/forecast')
            ->assertOk()
            ->assertSee('2025 is complete')
            ->assertDontSee('Figures run through')
            ->assertSee('Left over at year end')
            ->assertDontSee('If the rest of the year');
    }

    public function test_december_of_an_open_year_is_not_called_complete(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 27, 12));
        $this->line('Pay', CashFlow::Income, 60000, [
            2024 => [12 => 3500.0], 2025 => array_fill(1, 12, 4000.0), 2026 => array_fill(1, 12, 5000.0),
        ]);
        $this->line('Power', CashFlow::Expense, 1200, [2026 => array_fill(1, 11, 100.0)]);

        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertDontSee('2026 is complete')
            ->assertSee('2026 is not over yet')
            ->assertSee('Figures run through December 27, 2026.')
            ->assertSee('December is still under way, so each line is projected to reach at least its usual month.')
            ->assertSee('No entry yet in December for Power.')
            ->assertDontSee('counted as $0')
            ->assertSee('Projected left over at year end')
            // December is under way, so the whole-year methods still differ.
            ->assertSee('If the rest of the year')
            ->assertSeeInOrder(['The same point in earlier years', '$48,000.00', '2024', 'is left out for not'])
            ->assertDontSee('$3,500.00');

        $body = $this->get('/reports/budget/2026/export?report=forecast')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Figures run through",2026-12-27', $body);
        $this->assertStringContainsString('"No entry yet in December",Power', $body);
        $this->assertStringContainsString('"Projected year end",58900.00', $body);
        $this->assertStringContainsString('"Left out, not tracked in all of those months",2024', $body);
        $this->assertStringNotContainsString('2024,3500.00', $body);
    }

    public function test_the_empty_states_keep_the_selector_and_drop_the_export(): void
    {
        $this->get('/reports/budget/2026/forecast')
            ->assertOk()
            ->assertSee('There are no categories to forecast yet')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);

        $this->line('Rent', CashFlow::Expense, 24000, []);

        $this->get('/reports/budget/2026/forecast')->assertOk()->assertSee('Nothing is tracked for 2026 yet');
        $this->get('/reports/budget/2027/forecast')->assertOk()->assertSee('2027 has not started');
    }

    public function test_the_csv_export_carries_the_forecast(): void
    {
        $this->household();

        $response = $this->get('/reports/budget/2026/export?report=forecast')->assertOk();
        $this->assertStringContainsString('finuoso-budget-forecast-2026.csv', $response->headers->get('content-disposition'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('Year-End Forecast 2026', $body);
        $this->assertStringContainsString('"Projected year end",34800.00', $body);
        $this->assertStringContainsString('Rent,Home,24000.00,21000.00,25200.00,25000.00,25200.00,-1200.00', $body);
    }
}
