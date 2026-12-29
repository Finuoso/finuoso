<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The budget report's Export modal has two halves and only one of them is a
 * request. PDF is the browser's own print pipeline — the page's five charts are
 * drawn client-side, so nothing the server renders could contain them — which
 * leaves this file covering the CSV.
 *
 * The file is a sequence of blocks rather than one grid, so the assertions are
 * about block order, each block's own column row, and the two places where the
 * page's units survive the trip: the reader's `report.amount_display` scales
 * category figures, and the monthly over/under block ignores it.
 */
class BudgetReportExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 8, 9));
        $this->user = $this->signIn();
    }

    private function track(Category $category, int $year, int $month, float $amount): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
        ]);
    }

    /** A year with income, expense and a budget, tracked in 2025 and 2026. */
    private function seedTwoYears(): Category
    {
        $income = Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck', 'group_name' => 'Work']);
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food']);

        $this->track($income, 2025, 1, 60000);
        $this->track($groceries, 2025, 1, 24000);
        $this->track($income, 2026, 1, 5000);
        $this->track($groceries, 2026, 1, 1200);
        $this->track($groceries, 2026, 2, 800);

        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => 2026, 'amount' => 24000]);

        return $groceries;
    }

    public function test_export_streams_the_report_as_csv(): void
    {
        $this->seedTwoYears();

        $response = $this->get('/reports/budget/2026/export')->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'finuoso-budget-report-2026.csv',
            $response->headers->get('Content-Disposition'),
        );
    }

    public function test_every_block_is_present_and_in_page_order(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // The blocks read down the file in the order the page reads down the screen.
        $offsets = array_map(
            fn (string $heading) => strpos($body, $heading),
            [
                'Finuoso — Budget Report 2026',
                'Summary',
                'Monthly Over / Under',
                'Totals by Year',
                'Year-by-year detail',
                'Biggest Movers',
                'Savings Rate by Year',
            ],
        );

        $this->assertNotContains(false, $offsets, 'A block heading is missing from the export.');
        $sorted = $offsets;
        sort($sorted);
        $this->assertSame($sorted, $offsets, 'Blocks are not in page order.');
    }

    public function test_the_file_names_the_unit_its_amounts_are_in(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // The same category legitimately reads 24000.00 or 2000.00 depending on a
        // preference that appears nowhere else in the file, so the file says which.
        $this->assertStringContainsString('"Category amounts","Per year"', $body);
    }

    public function test_category_amounts_follow_the_readers_display_preference(): void
    {
        $this->seedTwoYears();

        $annual = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Groceries,24000.00,24000.00', $annual);

        $this->putJson('/settings/view-preference', [
            'key' => 'report.amount_display',
            'value' => 'monthly',
        ])->assertOk();

        $monthly = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Category amounts","Per month"', $monthly);
        // The budget is ÷ 12; each year's actuals are ÷ its own tracked months,
        // one in 2025 and two in 2026, and the headings say so.
        $this->assertStringContainsString('Groceries,24000.00,2000.00,1000.00', $monthly);
        $this->assertStringContainsString('Category,"2025 (1 tracked month)","2026 Budget","2026 YTD (2 tracked months)"', $monthly);
        $this->assertStringContainsString('Section,Group,"2025 (1 tracked month)","2026 (2 tracked months)"', $monthly);
        // August holds nothing, so there is no month in progress to name.
        $this->assertStringNotContainsString('Month in progress', $monthly);

        $this->track(Category::query()->firstWhere('name', 'Groceries'), 2026, 8, 40);
        $this->assertStringContainsString(
            '"Month in progress","August 2026 (counts as a full month)"',
            $this->get('/reports/budget/2026/export')->assertOk()->streamedContent(),
        );
    }

    public function test_biggest_movers_names_the_months_both_years_tracked(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // January is the only month in both years, so February's 800 is left out.
        $this->assertStringContainsString('"Biggest Movers — 2026 vs. 2025 (1 month tracked in both)"', $body);
        $this->assertStringContainsString('Groceries,24000.00,1200.00,-22800.00', $body);
    }

    public function test_the_monthly_block_stays_per_month_whatever_the_unit_says(): void
    {
        $this->seedTwoYears();

        $this->putJson('/settings/view-preference', [
            'key' => 'report.amount_display',
            'value' => 'monthly',
        ])->assertOk();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // A monthly delta ×12 would be a claim about a year no month made, so
        // this block is untouched by the unit: 24000 ÷ 12 = 2000 a month either way.
        $this->assertStringContainsString('Jan,1200.00,2000.00,-800.00', $body);
    }

    public function test_an_untracked_month_is_blank_rather_than_zero(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // March onwards carries no entries — not tracked, not "spent nothing".
        $this->assertStringContainsString("Mar,,,\n", $body);
        $this->assertStringContainsString('Feb,800.00,2000.00,-1200.00', $body);
    }

    public function test_both_gauges_export_every_view_they_carry(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        // The cards ship all their views and take the choice from a select, so
        // exporting only the selected one would drop half of what the page holds.
        // March to July are finished and untracked, so the annual row covers two
        // months of budget and names them.
        $this->assertStringContainsString('"Cash Out vs. Budget","Annual total (2 tracked months)",2000.00,4000.00', $body);
        $this->assertStringContainsString('"Cash Out vs. Budget","Monthly average",1000.00,2000.00', $body);
        // 5,000 in and 2,000 out over two tracked months, against two twelfths
        // of a plan that is all spending: the card's own figures and wording.
        $this->assertStringContainsString('"Net Cash Flow before transfers","Year to Date (2 tracked months)",3000.00,-4000.00', $body);
        $this->assertStringContainsString('"Net Cash Flow before transfers","Monthly Average (2 tracked months)",1500.00,-2000.00', $body);
    }

    /** The page moved to the tracked months' plan first, and the file still said twelve months of it. */
    public function test_net_cash_flow_exports_the_figures_the_page_draws(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 20));

        $income = Category::factory()->for($this->user)->income()->create();
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 46800]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 40632]);
        foreach ([9, 10, 11] as $month) {
            $this->track($income, 2026, $month, 4200);
            $this->track($expense, 2026, $month, 3426);
        }

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();
        $drawn = $this->get('/reports/budget/2026')->assertOk()->viewData('chartPayload')['summary']['cashGauge']['trackedViews'];

        $this->assertStringContainsString('"Net Cash Flow before transfers","Year to Date (3 tracked months)",2322.00,1542.00', $body);
        $this->assertStringContainsString('"Net Cash Flow before transfers","Monthly Average (3 tracked months)",774.00,514.00', $body);
        $this->assertEquals(['value' => 2322, 'reference' => 1542], $drawn['year_to_date']);
        $this->assertEquals(['value' => 774, 'reference' => 514], $drawn['monthly_average']);
    }

    public function test_the_detail_block_carries_headings_subtotals_and_net(): void
    {
        $this->seedTwoYears();

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('Category,2025,"2026 Budget","2026 YTD"', $body);
        $this->assertStringContainsString('"Cash In"', $body);
        $this->assertStringContainsString('"Cash Out"', $body);
        $this->assertStringContainsString('"Food subtotal"', $body);
        $this->assertStringContainsString('Net,36000.00,-24000.00,3000.00', $body);
    }

    public function test_the_export_only_contains_the_signed_in_users_data(): void
    {
        $this->seedTwoYears();

        $other = User::factory()->create();
        $theirs = Category::factory()->for($other)->create(['name' => 'Someone Elses Category']);
        TrackingEntry::factory()->for($other)->create([
            'category_id' => $theirs->id, 'year' => 2026, 'month' => 1, 'amount' => 99999,
        ]);

        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        $this->assertStringNotContainsString('Someone Elses Category', $body);
        $this->assertStringNotContainsString('99999', $body);
    }

    public function test_an_empty_year_exports_the_blocks_empty_rather_than_erroring(): void
    {
        $body = $this->get('/reports/budget/2026/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('"Nothing tracked yet"', $body);
        $this->assertStringContainsString('"Needs some tracked months"', $body);
        $this->assertStringContainsString('"Appears once a year has tracked income"', $body);
    }

    public function test_an_out_of_range_year_clamps_to_the_current_one(): void
    {
        $this->get('/reports/budget/1000/export')
            ->assertOk()
            ->assertDownload('finuoso-budget-report-2026.csv');
    }

    public function test_the_export_requires_a_signed_in_user(): void
    {
        $this->post('/logout');

        $this->get('/reports/budget/2026/export')->assertRedirect('/login');
    }

    public function test_the_report_offers_the_export_modal(): void
    {
        $this->seedTwoYears();

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('exportReportModal')
            ->assertSee('Export 2026 Report')
            // Labeled Export, not "Export CSV" — the modal is where the format
            // is chosen, and the app labels these buttons the same way everywhere.
            ->assertSee('>Export</button>', false);
    }

    public function test_the_export_button_sits_between_the_view_menu_and_the_report_selector(): void
    {
        $this->seedTwoYears();

        // Asked for explicitly rather than arrived at: the row's two buttons sit
        // together, and the report selector keeps the top-right slot it inherited
        // from the old Amounts select — the one control on this row with a fixed
        // home. See the report's card-select rule.
        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSeeInOrder([
                'id="reportViewOptions"',
                'data-bs-target="#exportReportModal"',
                'id="reportSelect"',
            ], false);
    }

    public function test_the_export_modal_is_not_a_modal_form(): void
    {
        $this->seedTwoYears();

        $html = $this->get('/reports/budget/2026')->assertOk()->getContent();

        // From the modal's own id to the last element inside it — the footer
        // button. Bounded on both ends because the app layout carries modals of
        // its own further down the document, and a loose window would read one of
        // those instead of this one.
        $open = strpos($html, 'id="exportReportModal"');
        $close = strpos($html, 'id="exportReportBtn"');
        $this->assertIsInt($open);
        $this->assertIsInt($close);
        $modal = substr($html, $open, $close - $open);

        // Pinning a deliberate exception rather than an oversight. The modal-form
        // contract posts with Accept: application/json and expects a redirect that
        // RedirectAsJson rewrites to {redirect: url}; a file download is neither,
        // and the PDF branch is window.print() over the page already on screen —
        // no request at all. If someone "fixes" this by adding data-modal-form,
        // both branches break silently.
        $this->assertStringNotContainsString('data-modal-form', $modal);
        $this->assertStringNotContainsString('<form', $modal);
    }

    public function test_a_year_with_no_budget_offers_no_export(): void
    {
        // Nothing to export, and the page is a single "set one up" alert. The
        // assertion names the markup rather than the id alone: the page's script
        // block is pushed from outside the empty-state branch, so it mentions the
        // modal by id whether or not the modal itself was rendered.
        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertDontSee('id="exportReportModal"', false)
            ->assertSee('No budget data for 2026');
    }
}
