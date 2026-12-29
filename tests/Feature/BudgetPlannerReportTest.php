<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Next-Year Planner as a page: its route under the year, the columns that
 * appear only when there is something to put in them, and its CSV. The
 * arithmetic is BudgetPlannerReportServiceTest's.
 */
class BudgetPlannerReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 15));
        $this->user = $this->signIn();
    }

    private function line(string $name, array $budgets, array $tracked): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'group_name' => 'Food']);

        foreach ($budgets as $year => $amount) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => $year, 'amount' => $amount]);
        }

        foreach ($tracked as $year => $months) {
            foreach (is_array($months) ? $months : [1 => $months] + array_fill(2, 11, 0.0) as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }
    }

    /**
     * A whole year adding up to $total that closes at $pace a month, so the
     * seasonal projection of a year at that pace agrees with its run rate.
     *
     * @return array<int, float>
     */
    private function yearEndingAt(float $pace, float $total): array
    {
        return [1 => $total - 2 * $pace, 11 => $pace, 12 => $pace] + array_fill(1, 12, 0.0);
    }

    public function test_the_planner_suggests_next_year_from_this_one(): void
    {
        $this->line('Groceries', [2026 => 7200], [2025 => $this->yearEndingAt(650, 7000), 2026 => array_fill(1, 10, 650.0)]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('Next-Year Planner — 2027')
            ->assertSeeInOrder(['2026 Budget', '2026 Projected', '2025 Actual', 'Change', 'Suggested 2027', 'Why'])
            ->assertSeeInOrder(['Groceries', '$7,200.00', '$7,800.00', '$7,000.00', '11%', '$7,800', '$650 / mo', '2026 projected year end'])
            ->assertSee('Start the 2027 budget')
            ->assertSee(route('budget.index', ['year' => 2027]), false)
            ->assertDontSee('2027 Budget</th>', false)
            ->assertSee('>Next-Year Planner</option>', false);
    }

    public function test_a_zero_budget_is_distinct_from_no_budget_after_a_payoff(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 29, 12));
        $payments = array_fill(1, 7, 280) + [8 => 177.94] + array_fill(9, 4, 0);
        $this->line('Paid card', [2026 => 0, 2027 => 0], [2026 => $payments]);
        $this->line('Unplanned', [], [2026 => $payments]);

        $this->get('/reports/budget/2026/planner')->assertOk()
            ->assertSeeInOrder(['Paid card', '$2,137.94', '$2,138', '2026 budget was $0', 'Unplanned', 'No 2026 budget']);
    }

    public function test_columns_without_data_are_left_out(): void
    {
        $this->line('Groceries', [2026 => 7200], []);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertDontSee('2025 Actual')
            ->assertDontSee('Average</th>', false)
            ->assertSee('Nothing is tracked yet')
            ->assertSee('carried from the 2026 budget');
    }

    public function test_an_existing_next_budget_gets_its_own_column_and_button(): void
    {
        $this->line('Groceries', [2026 => 7200, 2027 => 7500], [2026 => array_fill(1, 10, 650.0)]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('2027 Budget</th>', false)
            ->assertSee('$300 below')
            ->assertSee('Open the 2027 budget')
            ->assertSee('Left over in the 2027 budget as written');
    }

    public function test_a_past_year_plans_the_year_after_it(): void
    {
        $this->line('Groceries', [2025 => 7000], [2025 => 7400]);

        $this->get('/reports/budget/2025/planner')
            ->assertOk()
            ->assertSee('Next-Year Planner — 2026')
            ->assertSee('2025 Actual')
            ->assertSee('Return to current year (2026)');
    }

    public function test_december_of_an_open_year_is_not_called_complete(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 27, 12));
        $this->line('Groceries', [2026 => 7200], [2024 => [12 => 600.0], 2026 => array_fill(1, 12, 600.0)]);
        $this->line('Power', [2026 => 1200], [2026 => array_fill(1, 11, 100.0)]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertDontSee('2026 is complete')
            ->assertSee('2026 is not over yet')
            ->assertSee('Figures run through December 27, 2026.')
            ->assertSee('December is still under way, so each line is projected to reach at least its usual month.')
            ->assertSee('No entry yet in December for Power.')
            ->assertDontSee('counted as $0')
            ->assertSee('2026 Projected')
            ->assertSeeInOrder(['so these are left out:', '2024 (1 month).']);

        $body = $this->get('/reports/budget/2026/export?report=planner')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Figures run through",2026-12-27', $body);
        $this->assertStringContainsString('"No entry yet in December",Power', $body);
        $this->assertStringContainsString('"Left out, not tracked in all 12 months",2024', $body);
        $this->assertStringContainsString('"2026 Projected"', $body);
    }

    public function test_only_a_short_year_behind_it_says_so_rather_than_nothing_tracked(): void
    {
        $this->line('Groceries', [2026 => 7200], [2025 => [12 => 600.0]]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('No full year is tracked yet')
            ->assertDontSee('Nothing is tracked yet')
            ->assertDontSee('2025 Actual');
    }

    public function test_no_categories_is_an_empty_state_that_keeps_the_selector(): void
    {
        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('There are no categories to plan yet')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);
    }

    public function test_the_csv_export_carries_the_planner(): void
    {
        $this->line('Groceries', [2026 => 7200], [2025 => $this->yearEndingAt(650, 7000), 2026 => array_fill(1, 10, 650.0)]);

        $response = $this->get('/reports/budget/2026/export?report=planner')->assertOk();
        $this->assertStringContainsString('finuoso-budget-planner-2026.csv', $response->headers->get('content-disposition'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('Suggested 2027', $body);
        $this->assertStringContainsString('"2026 Projected","2026 Low","2026 High","2025 Actual"', $body);
        $this->assertStringContainsString('Groceries,Food,7200.00,7800.00,7700.00,7800.00,7000.00,,1,11,7800.00,"2026 projected year end",', $body);
    }

    public function test_a_finished_year_exports_no_spread(): void
    {
        $this->line('Groceries', [2025 => 7000], [2025 => 7400]);

        $body = $this->get('/reports/budget/2025/export?report=planner')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('2025 Low', $body);
        $this->assertStringContainsString('Groceries,Food,7000.00,7400.00,,,0,,7400.00,', $body);
    }

    /** Pace says $7,800 and the budget's way $7,700: the projection's own spread, under the figure. */
    public function test_a_projected_line_shows_its_low_high_spread(): void
    {
        $this->line('Groceries', [2026 => 7200], [2026 => array_fill(1, 10, 650.0)]);
        $this->line('Rent', [2026 => 12000], [2026 => array_fill(1, 10, 1000.0)]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('the range under one is where the other')
            ->assertSeeInOrder(['Groceries', '$7,800.00', '$7,700 – $7,800'])
            ->assertSee('planner-spread', false)
            // Every method agrees on Rent, so it has no range to show.
            ->assertDontSee('$12,000 – $12,000');
    }

    public function test_a_finished_year_shows_no_spread(): void
    {
        $this->line('Groceries', [2025 => 7000], [2025 => array_fill(1, 12, 600.0)]);

        $this->get('/reports/budget/2025/planner')
            ->assertOk()
            ->assertDontSee('planner-spread', false)
            ->assertDontSee('the range under one');
    }

    /** A gym that stopped charging in August, on a line with nothing tracked this year. */
    private function quietGymWithLedger(): Category
    {
        $this->line('Gym', [2026 => 600], [2025 => array_fill(1, 12, 50.0)]);
        $this->line('Anchor', [2026 => 120], [2026 => array_fill(1, 10, 10.0)]);
        $gym = Category::query()->where('name', 'Gym')->sole();
        $account = Account::factory()->for($this->user)->create();

        foreach (['2026-05-03', '2026-06-03', '2026-07-03', '2026-08-03'] as $date) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $date, 'amount' => -50, 'payee' => 'Planet Fitness', 'category_id' => $gym->id,
            ]);
        }

        return $gym;
    }

    public function test_a_quiet_line_names_its_repeating_charges_and_links_to_its_items(): void
    {
        $gym = $this->quietGymWithLedger();

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSeeInOrder([
                'Budgeted, nothing tracked in 2026',
                'Repeating in the ledger:',
                'Planet Fitness, $50.00 monthly, 4 charges since May 2026, last charged Aug 3, 2026, none since',
                "Open this line's items in 2026",
            ], false)
            ->assertSee(e(route('budget.index', ['year' => 2026, 'itemize' => $gym->id])), false)
            // A reading, never a verdict.
            ->assertDontSee('cancelled');
    }

    public function test_a_questioned_line_shows_the_items_it_is_made_of(): void
    {
        $gym = $this->quietGymWithLedger();
        $budget = Budget::query()->where('category_id', $gym->id)->where('year', 2026)->sole();
        $budget->items()->create(['name' => 'Planet Fitness', 'amount' => 600, 'sort_order' => 1]);

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSeeInOrder(['Made up of:', 'Planet Fitness $600']);
    }

    public function test_with_accounts_off_the_ledger_says_nothing(): void
    {
        $this->quietGymWithLedger();
        $this->user->settings->fill(['accounts_enabled' => false])->save();

        $this->get('/reports/budget/2026/planner')
            ->assertOk()
            ->assertSee('Budgeted, nothing tracked in 2026')
            ->assertDontSee('Repeating in the ledger:');
    }
}
