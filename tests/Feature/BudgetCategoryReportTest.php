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
 * Category Detail: one line's page, reached from the over-budget nudge, from
 * Where to Focus and from each Category by Year card, and linking back to the
 * Summary's card for the same line. The arithmetic is
 * BudgetCategoryReportServiceTest's.
 */
class BudgetCategoryReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 8, 9));
        $this->user = $this->signIn();
    }

    private function line(string $name, float $budget, array $months): Category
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

        return $category;
    }

    public function test_zero_does_not_mean_the_budget_is_missing(): void
    {
        $card = $this->line('Paid card', 0, array_fill(1, 7, 280) + [8 => 177.94] + array_fill(9, 4, 0));
        Budget::factory()->for($this->user)->create(['category_id' => $card->id, 'year' => 2026, 'amount' => 0]);
        $this->travelTo(Carbon::create(2026, 12, 29, 12));

        $this->get('/reports/budget/2026/category/'.$card->id)->assertOk()
            ->assertSee('$2,137.94')->assertSee('Nothing is budgeted for this line in 2026')
            ->assertDontSee('has no budget')->assertDontSee('has no 2026 budget')
            ->assertDontSee('no budget to share out');
    }

    public function test_the_page_reads_one_line_month_by_month(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100, 2 => 400]);

        // The category is part of the path, so a static copy of each line's
        // page has an address of its own.
        $this->assertSame(url('/reports/budget/2026/category/'.$groceries->id),
            route('reports.budget.category', ['year' => 2026, 'category' => $groceries->id]));

        $this->get('/reports/budget/2026/category/'.$groceries->id)
            ->assertOk()
            ->assertSee('Groceries — 2026')
            ->assertSee('Over budget so far')
            // The share is said once, above the strip; each month's cell shows its
            // actual and keeps the arithmetic for its tip.
            ->assertSeeInOrder(['Month by month', 'share of the', '$1,200.00', 'budget is', '$100.00'])
            ->assertSeeInOrder(['Jan', '$100', 'Feb', '$400', 'Feb 2026', '$400.00', '+$300.00 against its share', 'To date', '$500.00', 'of', '$200.00'])
            ->assertSee('Mar', false)
            // February is the worksheet's alert cell, so it is underlined here too,
            // and as the heaviest month it carries the darkest shade.
            ->assertSee('is-alert', false)
            ->assertSee('rgba(var(--bs-primary-rgb), 0.5)', false)
            ->assertDontSee('category-month-table', false)
            ->assertSee('Groceries by year')
            ->assertSee('id="categoryReportChart"', false)
            ->assertSee('window.initCategoryReport(', false)
            ->assertSee('id="exportReportModal"', false)
            ->assertSee('<option value="category" data-url="'.route('reports.budget.category', 2026).'"', false);
    }

    public function test_a_stale_or_foreign_id_lands_on_the_busiest_line_rather_than_a_404(): void
    {
        $this->line('Coffee', 240, [1 => 40]);
        $this->line('Groceries', 7200, [1 => 750]);
        $theirs = Category::factory()->for(User::factory()->create())->create(['name' => 'Their Line']);

        $this->get('/reports/budget/2026/category/'.$theirs->id)
            ->assertOk()
            ->assertSee('Groceries — 2026')
            ->assertDontSee('Their Line');

        $this->get('/reports/budget/2026/category')->assertOk()->assertSee('Groceries — 2026');
    }

    public function test_an_older_query_link_still_lands_on_its_line(): void
    {
        // Bookmarks and nudges cached before the category moved into the path.
        $this->line('Groceries', 7200, [1 => 750]);
        $coffee = $this->line('Coffee', 240, [1 => 40]);

        $this->get('/reports/budget/2026/category?category='.$coffee->id)
            ->assertOk()
            ->assertSee('Coffee — 2026');
    }

    public function test_every_picker_option_carries_its_own_page(): void
    {
        $groceries = $this->line('Groceries', 7200, [1 => 750]);
        $coffee = $this->line('Coffee', 240, [1 => 40]);

        $this->get('/reports/budget/2026/category/'.$groceries->id)
            ->assertOk()
            ->assertSee('value="'.$coffee->id.'" data-url="'.route('reports.budget.category', [2026, $coffee->id]).'"', false)
            ->assertSee('value="'.$groceries->id.'" data-url="'.route('reports.budget.category', [2026, $groceries->id]).'" selected', false);
    }

    public function test_moving_between_years_keeps_the_line(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $groceries->id, 'year' => 2025, 'month' => 1, 'amount' => 90,
        ]);

        $this->get('/reports/budget/2026/category/'.$groceries->id)
            ->assertOk()
            ->assertSee('href="'.url('/reports/budget/2025/category/'.$groceries->id).'"', false)
            ->assertSee("const suffix = '\\/category\\/{$groceries->id}';", false);
    }

    public function test_with_no_categories_the_page_says_so(): void
    {
        $this->get('/reports/budget/2026/category')
            ->assertOk()
            ->assertSee('There are no categories yet');
    }

    public function test_payees_show_with_a_ledger_and_are_omitted_with_accounts_off(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->create([
            'date' => '2026-01-05', 'amount' => -80, 'payee' => 'Kroger', 'category_id' => $groceries->id,
        ]);

        $url = '/reports/budget/2026/category/'.$groceries->id;
        $this->get($url)->assertOk()->assertSeeInOrder(['Top payees in 2026', 'Kroger', '$80.00']);

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->get($url)->assertOk()->assertDontSee('Top payees')->assertDontSee('Kroger');
    }

    public function test_a_payee_opens_its_ledger_filtered_to_it(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        $account = Account::factory()->for($this->user)->create();
        foreach (['KROGER #123', 'KROGER #456'] as $i => $payee) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => '2026-01-0'.($i + 5), 'amount' => -40, 'payee' => $payee, 'category_id' => $groceries->id,
            ]);
        }

        // Two spellings, one merchant: the search is what both contain.
        $this->get('/reports/budget/2026/category/'.$groceries->id)
            ->assertOk()
            ->assertSee(e(route('ledger.index', [
                'account' => $account->id, 'search' => 'kroger', 'category' => $groceries->id,
                'from' => '2026-01-01', 'to' => '2026-12-31',
            ])), false);
    }

    public function test_a_payee_across_two_accounts_is_not_linked(): void
    {
        // A ledger is one account; a link to one would show part of the total
        // as if it were all of it.
        $groceries = $this->line('Groceries', 1200, [1 => 100]);
        foreach ([1, 2] as $day) {
            $account = Account::factory()->for($this->user)->create();
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => '2026-01-0'.$day, 'amount' => -40, 'payee' => 'Kroger', 'category_id' => $groceries->id,
            ]);
        }

        $this->get('/reports/budget/2026/category/'.$groceries->id)
            ->assertOk()
            ->assertSee('Kroger')
            ->assertDontSee('search=Kroger', false);
    }

    public function test_the_csv_is_the_month_table(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 100, 2 => 400]);

        $response = $this->get(route('reports.budget.export', ['year' => 2026, 'report' => 'category', 'category' => $groceries->id]));
        $response->assertOk();
        $this->assertStringContainsString('finuoso-budget-category-2026.csv', $response->headers->get('content-disposition'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Category Detail, Groceries 2026', $csv);
        $this->assertStringContainsString('Feb,100.00,400.00,300.00,500.00,200.00', $csv);
    }

    public function test_the_summary_opens_category_by_year_on_a_requested_line(): void
    {
        $this->line('Groceries', 7200, [1 => 750]);
        $coffee = $this->line('Coffee', 240, [1 => 40]);
        $theirs = Category::factory()->for(User::factory()->create())->create();

        $this->get('/reports/budget/2026?category='.$coffee->id)
            ->assertOk()
            ->assertSee('id="category-by-year"', false)
            // The payload is JSON inside @js, which escapes its quotes.
            ->assertSee('\\u0022requestedId\\u0022:'.$coffee->id.'}', false)
            ->assertSee('href="'.route('reports.budget.category', ['year' => 2026, 'category' => $coffee->id]).'">Details</a>', false);

        $this->get('/reports/budget/2026?category='.$theirs->id)
            ->assertOk()
            ->assertSee('\\u0022requestedId\\u0022:null', false);
    }

    public function test_where_to_focus_links_each_line_to_its_page(): void
    {
        $groceries = $this->line('Groceries', 1200, [1 => 400]);

        $this->get('/reports/budget/2026/focus')
            ->assertOk()
            ->assertSee('href="'.route('reports.budget.category', ['year' => 2026, 'category' => $groceries->id]).'">Groceries</a>', false);
    }
}
