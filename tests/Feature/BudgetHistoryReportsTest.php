<?php

namespace Tests\Feature;

use App\Enums\BudgetReport;
use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsBudgetHistory;
use Tests\TestCase;

/**
 * Plan Accuracy, Seasonality and Month in Review as pages: their routes under
 * the year, their empty states and their CSVs. The arithmetic belongs to each
 * report's own service test.
 */
class BudgetHistoryReportsTest extends TestCase
{
    use BuildsBudgetHistory;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 15));
        $this->user = $this->signIn();
    }

    public function test_every_report_is_an_option_on_every_report(): void
    {
        $this->accuracyHousehold();

        foreach (BudgetReport::cases() as $report) {
            $response = $this->get(route($report->routeName(), 2026))->assertOk();

            foreach (BudgetReport::cases() as $option) {
                $response->assertSee('data-url="'.route($option->routeName(), 2026).'"', false);
            }
        }
    }

    public function test_plan_accuracy_names_the_lines_that_keep_missing(): void
    {
        $this->accuracyHousehold();

        $this->get('/reports/budget/2026/accuracy')
            ->assertOk()
            ->assertSee('Plan Accuracy — 2025–2026')
            ->assertSeeInOrder(['Typical miss per line, 2026', '12%', 'On plan, 2026', '1 of 3'])
            ->assertSeeInOrder(['Year by year', '2026', '10 months', '2025', '12 months'])
            ->assertSeeInOrder(['Over budget every year', 'Groceries', '+$1,350.00', 'Under budget every year', 'Gas', '−$550.00'])
            ->assertSee('Show every line')
            ->assertSee('id="exportReportModal"', false);
    }

    public function test_plan_accuracy_needs_a_budgeted_year_with_tracking(): void
    {
        $this->get('/reports/budget/2026/accuracy')->assertOk()->assertSee('There are no categories yet');

        $this->historyLine('Rent', CashFlow::Expense, [], [2026 => [1 => 1000.0]]);

        $this->get('/reports/budget/2026/accuracy')
            ->assertOk()
            ->assertSee('has both a budget and tracking')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);
    }

    public function test_the_plan_accuracy_csv_carries_each_year(): void
    {
        $this->accuracyHousehold();

        $response = $this->get('/reports/budget/2026/export?report=accuracy')->assertOk();
        $this->assertStringContainsString('finuoso-budget-accuracy-2026.csv', $response->headers->get('content-disposition'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('2026,10,17000.00,18080.00,3,1,12,80.00,-17000.00,-18080.00', $body);
        $this->assertStringContainsString('Groceries,Home,6000.00,7200.00,1200.00,5000.00,6500.00,1500.00,over', $body);
    }

    public function test_seasonality_shows_which_months_a_line_lands_in(): void
    {
        $this->seasonalHousehold();

        $this->get('/reports/budget/2026/seasonality')
            ->assertOk()
            ->assertSee('Seasonality — 2025–2026')
            ->assertSeeInOrder(['Heaviest month', 'September', '$1,700.00', 'Lines with a season'])
            ->assertSeeInOrder(['Insurance', 'heavy in', 'Mar and Sep', '$700.00'])
            ->assertSee('over in 2')
            ->assertSee('id="exportReportModal"', false);
    }

    public function test_seasonality_with_nothing_tracked(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], []);

        $this->get('/reports/budget/2026/seasonality')
            ->assertOk()
            ->assertSee('Nothing is tracked up to 2026 yet')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);
    }

    public function test_the_seasonality_csv_is_to_the_cent(): void
    {
        $this->seasonalHousehold();

        $response = $this->get('/reports/budget/2026/export?report=seasonality')->assertOk();
        $this->assertStringContainsString('finuoso-budget-seasonality-2026.csv', $response->headers->get('content-disposition'));
        $this->assertStringContainsString(
            'Insurance,Home,0.00,0.00,600.00,0.00,0.00,0.00,0.00,0.00,700.00,0.00,0.00,0.00,108.33,100.00,yes',
            $response->streamedContent(),
        );
    }

    public function test_month_in_review_opens_on_the_latest_tracked_month(): void
    {
        $this->monthHousehold();

        $this->get('/reports/budget/2026/month')
            ->assertOk()
            ->assertSee('Month in Review — October 2026')
            ->assertSeeInOrder(['Left over in October', '$4,170.00', 'Against a twelfth of the budget', '−$330.00', 'Against October 2025', '+$120.00'])
            ->assertSeeInOrder(['Furthest over a twelfth of budget', 'Groceries', '+$300.00', 'Unlike recent months', 'Gifts'])
            ->assertSee(route('reports.budget.month', ['year' => 2026, 'month' => 8]), false)
            ->assertDontSee(route('reports.budget.month', ['year' => 2026, 'month' => 3]), false);
    }

    public function test_month_in_review_lines_open_their_category_detail(): void
    {
        $this->monthHousehold();
        $groceries = Category::query()->where('name', 'Groceries')->firstOrFail();

        $this->get('/reports/budget/2026/month')
            ->assertOk()
            ->assertSee('href="'.route('reports.budget.category', ['year' => 2026, 'category' => $groceries->id]).'">Groceries</a>', false);
    }

    public function test_month_in_review_takes_the_month_from_the_address(): void
    {
        $this->monthHousehold();

        $this->get('/reports/budget/2026/month?month=8')
            ->assertOk()
            ->assertSee('Month in Review — August 2026')
            ->assertSee('Against recent months');

        // Nonsense is the latest month rather than an error.
        $this->get('/reports/budget/2026/month?month=40')->assertOk()->assertSee('October 2026');
    }

    public function test_month_in_review_with_nothing_tracked(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], []);

        $this->get('/reports/budget/2026/month')
            ->assertOk()
            ->assertSee('Nothing is tracked for 2026 yet')
            ->assertSee('id="reportSelect"', false)
            ->assertDontSee('id="exportReportModal"', false);
    }

    public function test_a_missing_bill_is_distinct_from_an_explicit_zero_in_the_month_and_export(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 29, 12));
        $this->historyLine('Pay', CashFlow::Income, [], [2026 => [12 => 3728.82]]);
        $recent = [9 => 209, 10 => 209, 11 => 209];
        $this->historyLine('Utilities', CashFlow::Expense, [2026 => 2520], [2026 => $recent]);
        $this->historyLine('Travel', CashFlow::Expense, [2026 => 2520], [2026 => $recent + [12 => 0]]);

        $this->get('/reports/budget/2026/month?month=12')->assertOk()
            ->assertSee('December is still under way. No entry yet for Utilities, counted as $0.')
            ->assertSeeInOrder(['Unlike recent months', 'Travel', 'usually', 'Utilities', 'Not entered']);
        $this->get(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 12, 'step' => 1]))
            ->assertOk()->assertSee('No entry yet for Utilities');
        $csv = $this->get('/reports/budget/2026/export?report=month&month=12')->assertOk()->streamedContent();
        $this->assertStringContainsString('"No entry yet in Dec (counted as 0)",Utilities', $csv);
        $this->assertStringContainsString('Utilities,Home,,210.00,,209.00,', $csv);
        $this->assertStringContainsString('Travel,Home,0.00,210.00,-210.00,209.00,', $csv);
        $this->assertStringContainsString('3728.82', $csv);

        // Once the month is over the same blank is an alert.
        $this->travelTo(Carbon::create(2027, 1, 5, 12));
        $this->get('/reports/budget/2026/month?month=12')->assertOk()
            ->assertSee('No entry in December for Utilities, counted as $0.')
            ->assertDontSee('still under way');
    }

    public function test_a_line_paid_a_few_times_a_year_is_not_named_as_missing(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 29, 12));
        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], [2026 => array_fill(1, 11, 1000)]);
        $premium = $this->historyLine('Car premium', CashFlow::Expense, [2026 => 1200], [2026 => [3 => 600, 9 => 600]]);
        $this->get('/reports/budget/2026/month?month=6')->assertOk()
            ->assertSee('No entry in June for Car premium, counted as $0.')->assertSee('Not entered');

        $premium->update(['irregular' => true]);
        $this->get('/reports/budget/2026/month?month=6')->assertOk()
            ->assertSee('Car premium')->assertDontSee('No entry in June')->assertDontSee('Not entered');
        $this->assertStringNotContainsString('No entry', $this->get('/reports/budget/2026/export?report=month&month=6')->streamedContent());
    }

    public function test_the_month_csv_follows_the_month_on_the_page(): void
    {
        $this->monthHousehold();

        $response = $this->get('/reports/budget/2026/export?report=month')->assertOk();
        $this->assertStringContainsString('finuoso-budget-month-2026.csv', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('Groceries,Home,800.00,500.00,300.00,500.00,450.00', $response->streamedContent());

        $august = $this->get('/reports/budget/2026/export?report=month&month=8')->streamedContent();
        $this->assertStringContainsString('Aug 2026', $august);
        $this->assertStringContainsString('Groceries,Home,500.00,500.00,0.00,425.00,', $august);
    }
}
