<?php

namespace Tests\Feature;

use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Where to Focus is the second budget report: its own route under the year, the
 * shared report selector pointing both ways, and its own CSV behind the same
 * export endpoint. The arithmetic is BudgetFocusServiceTest's.
 */
class BudgetFocusReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 8, 9));
        $this->user = $this->signIn();
    }

    private function line(string $name, float $budget, array $months): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'group_name' => 'Food']);

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        }

        foreach ($months as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
            ]);
        }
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
        $this->line('Groceries', 7200, array_fill(1, 6, 900.0));
        $this->line('Dining', 2400, array_fill(1, 7, 300.0));
        $this->estimate('Groceries', 7, 600);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('Groceries includes')
            ->assertDontSee('Dining includes');

        $body = $this->get('/reports/budget/2026/export?report=focus')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Includes estimated months",Groceries', $body);
    }

    public function test_the_report_ranks_overages_and_lists_unbudgeted_spending(): void
    {
        $this->line('Coffee', 240, [1 => 40, 2 => 40, 3 => 40]);
        $this->line('Groceries', 7200, [1 => 750, 2 => 750, 3 => 750]);
        $this->line('Hobbies', 0, [1 => 80]);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('Where to Focus — 2026')
            ->assertSeeInOrder(['Where the overage is', 'Groceries', '$450.00', 'Coffee', '$60.00'])
            ->assertSee('Most months')
            ->assertSee('To land on budget')
            ->assertSeeInOrder(['Spent with no budget', 'Hobbies'])
            ->assertSee('id="exportReportModal"', false);
    }

    public function test_the_selector_links_each_report_to_the_other_for_the_same_year(): void
    {
        $this->line('Groceries', 7200, [1 => 750]);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('value="focus" data-url="'.route('reports.budget.focus', 2026).'"', false)
            ->assertSee('data-url="'.route('reports.budget', 2026).'"', false);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('data-url="'.route('reports.budget.focus', 2026).'"', false)
            ->assertSee('>Where to Focus</option>', false);
    }

    public function test_year_navigation_stays_on_the_report_and_remembers_the_year(): void
    {
        $this->line('Groceries', 7200, [1 => 750]);

        $this->get('/reports/budget/2025/focus')
            ->assertOk()
            ->assertSee(route('reports.budget.focus', 2026), false)
            ->assertSee('Return to current year (2026)');

        // The remembered-year rule: an explicit year here follows to the planner.
        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', '2025']);
    }

    public function test_the_empty_states_keep_the_selector_and_drop_the_export(): void
    {
        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('No spending is budgeted for 2026')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);

        $this->line('Groceries', 7200, []);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('Nothing is tracked for 2026 yet');
    }

    public function test_a_year_with_nothing_over_says_so(): void
    {
        $this->line('Groceries', 7200, [1 => 500]);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('Nothing is over budget for 2026')
            ->assertDontSee('Where the overage is');
    }

    public function test_the_csv_export_carries_the_focus_report(): void
    {
        $this->line('Groceries', 7200, [1 => 750, 2 => 750, 3 => 750]);
        $this->line('Hobbies', 0, [1 => 80]);

        $response = $this->get('/reports/budget/2026/export?report=focus')->assertOk();
        $this->assertStringContainsString('finuoso-budget-focus-2026.csv', $response->headers->get('content-disposition'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('Where to Focus 2026', $body);
        $this->assertStringContainsString('Groceries,Food,1800.00,2250.00,450.00,100,3,7200.00,9000.00,550.00', $body);
        $this->assertStringContainsString('Hobbies,Food,80.00,1', $body);

        // Without the parameter the endpoint is still the Summary's file.
        $summary = $this->get('/reports/budget/2026/export')->assertOk();
        $this->assertStringContainsString('finuoso-budget-report-2026.csv', $summary->headers->get('content-disposition'));
    }
}
