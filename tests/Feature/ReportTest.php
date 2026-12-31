<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The budget report is a multi-year page read from the selected year's vantage
 * point: the summary, the per-year table (one column per tracked year *below*
 * the selected one, then its Budget + actual pair, then a next-year Budget
 * column when a future budget exists), the category chart and the movers all
 * follow the selector. The stacked Totals by Year chart and the savings-rate
 * trend list every tracked year instead of comparing two, so they stay on the
 * calendar.
 */
class ReportTest extends TestCase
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

    public function test_report_shows_per_year_columns_and_net_excluding_transfers(): void
    {
        $income = Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food']);
        $transfer = Category::factory()->for($this->user)->transfer()->create(['name' => 'To Savings']);

        $this->track($income, 2024, 1, 50000);
        $this->track($expense, 2024, 1, 30000);
        $this->track($transfer, 2024, 1, 2400);
        $this->track($expense, 2026, 1, 700);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2027, 'amount' => 7200]);

        $this->get('/reports/budget/2026')
            ->assertOk()
            // Head: one column per tracked past year, then the current pair, then next year's budget
            ->assertSeeInOrder(['Category', '2024', '2026 Budget', '2026 YTD', '2027 Budget'])
            ->assertSee('Paycheck')
            ->assertSee('Groceries')
            ->assertSee('Food subtotal')
            // 2024 net = 50,000 − 30,000; the 2,400 transfer stays out
            ->assertSee('$20,000.00')
            // The 2027 budget renders in the future column
            ->assertSee('$7,200.00')
            // The charts get their payload
            ->assertSee('initBudgetReport', false);
    }

    public function test_the_over_under_chart_opens_months_of_the_year_on_the_page(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        foreach ([2025, 2026] as $year) {
            $this->track($expense, $year, 3, 700);
            Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => $year, 'amount' => 6000]);

            $this->get("/reports/budget/{$year}")
                ->assertOk()
                ->assertSee('data-month-url="'.route('reports.budget.month', $year).'"', false);
        }
    }

    /**
     * Selecting a past year moves every comparison back with it: the columns
     * stop below it, the pair names it, and its actuals column reads "Actual"
     * rather than "YTD" — a finished year has no to-date about it.
     */
    public function test_a_past_year_scopes_the_columns_and_the_movers(): void
    {
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($expense, 2023, 1, 1000);
        $this->track($expense, 2024, 1, 1500);
        $this->track($expense, 2026, 1, 700);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2024, 'amount' => 1800]);

        $this->get('/reports/budget/2024')
            ->assertOk()
            ->assertSeeInOrder(['Category', '2023', '2024 Budget', '2024 Actual'])
            ->assertDontSee('2024 YTD')
            ->assertDontSee('2026 Budget')
            ->assertSee('Biggest Movers — 2024 vs. 2023')
            // The whole of 2024, not a to-date slice of it.
            ->assertSee('$1,500.00');
    }

    /** The way back to today: shown only while the report is on some other year. */
    public function test_the_return_to_current_year_button_appears_only_off_the_current_year(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $this->get('/reports/budget/2024')
            ->assertOk()
            ->assertSee('Return to current year (2026)')
            // A plain link, so the explicit year param writes the session memory
            // the planner and worksheet read back. A subtle small link rather than
            // a button: it rides in the sticky year band on every scrolled page of
            // the report, where a button's padding is height spent repeatedly, and
            // its variable height (present/absent) is what sticky-head.js's
            // parkedTop() has to account for when parking the grid header clone.
            // d-print-none joins the list because a way back to today is navigation,
            // and navigation means nothing on paper — see the report export rule.
            ->assertSee('href="'.route('reports.budget', 2026).'" class="small text-decoration-none mt-1 d-inline-block d-print-none"', false);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertDontSee('Return to current year');
    }

    /** Even with nothing to report, the year is still navigable back out of. */
    public function test_the_return_button_survives_the_empty_state(): void
    {
        $this->get('/reports/budget/2024')
            ->assertOk()
            ->assertSee('No budget data for 2024')
            ->assertSee('Return to current year (2026)');
    }

    /** A year that has not happened has no actuals to claim — the em-dash convention. */
    public function test_a_future_year_renders_its_actuals_column_as_an_em_dash(): void
    {
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->track($expense, 2026, 1, 700);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2028, 'amount' => 1200]);

        $html = $this->get('/reports/budget/2028')->assertOk()->getContent();

        $this->assertStringContainsString('2028 Budget', $html);
        $this->assertStringContainsString('2028 Actual', $html);
        $this->assertStringContainsString('2026 YTD', $html, 'the in-progress calendar year says so as a past column');
        $this->assertStringNotContainsString('$0.00', $html, 'a year with no actuals must not claim zero');
    }

    public function test_the_next_year_column_is_absent_without_a_future_budget(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('2026 Budget')
            ->assertDontSee('2027 Budget');
    }

    /** The Amounts unit rescales the table server-side: budgets ÷ 12, actuals ÷ tracked months. */
    public function test_the_monthly_preference_divides_rendered_figures(): void
    {
        $this->travelTo(Carbon::create(2026, 4, 15)); // 4 elapsed months, 2 tracked

        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['report.amount_display' => 'monthly'],
        ]);

        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);
        $this->track($expense, 2025, 1, 2400);
        $this->track($expense, 2026, 1, 100);
        $this->track($expense, 2026, 2, 300);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('$500.00')  // 6,000 budget ÷ 12
            ->assertSee('$2,400.00')  // 2025's one tracked month
            ->assertSee('$200.00'); // 400 YTD ÷ 2 tracked months, not ÷ 4 elapsed
    }

    /**
     * The spend gauge's view is its own preference and its own control: the card
     * renders the stored choice as the selected option, and the page-wide Amounts
     * preference does not reach into it.
     */
    public function test_the_spend_gauge_carries_its_own_view_select(): void
    {
        $this->travelTo(Carbon::create(2026, 4, 15));

        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['report.gauge_view' => 'monthly_average'],
        ]);

        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);
        $this->track($expense, 2026, 1, 400);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('data-view-pref="report.gauge_view"', false)
            ->assertSee('value="monthly_average" selected', false)
            ->assertSee('>Annual total</option>', false)
            ->assertDontSee('value="annual_total" selected', false);
    }

    /**
     * The page's own control is now a View menu holding the category-amount unit,
     * beside a report selector that will grow options as more reports land. The
     * unit is a radio pair rather than a select, so each option states its own
     * value and view-prefs.js sends it as-is.
     */
    public function test_the_page_carries_a_view_menu_and_a_report_selector(): void
    {
        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['report.amount_display' => 'monthly'],
        ]);

        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('Category amounts are:')
            ->assertSee('id="reportAmountDisplay_monthly"', false)
            ->assertSee('data-view-pref="report.amount_display"', false)
            ->assertSee('data-view-pref-reload', false)
            ->assertSee('id="reportSelect"', false)
            ->assertSee('>Summary</option>', false);
    }

    /**
     * The Net Cash Flow card owns its unit the same way the spend gauge does, with
     * its own wording — Year to Date, not "Per year".
     */
    public function test_the_cash_gauge_carries_its_own_view_select(): void
    {
        $this->travelTo(Carbon::create(2026, 4, 15));

        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['report.cash_gauge_view' => 'monthly_average'],
        ]);

        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);
        $this->track($expense, 2026, 1, 400);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('data-view-pref="report.cash_gauge_view"', false)
            ->assertSee('>Year to Date</option>', false)
            ->assertSee('value="monthly_average" selected', false);
    }

    /** The Year-End Forecast's figure is after transfers, so this one says it is before them. */
    public function test_the_net_cash_flow_card_says_it_is_before_transfers(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $transfer = Category::factory()->for($this->user)->transfer()->create();
        $this->track($income, 2026, 1, 5000);
        $this->track($transfer, 2026, 1, 400);

        $response = $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSeeText('Net Cash Flow before transfers');

        $this->assertEquals(
            5000,
            $response->viewData('chartPayload')['summary']['cashGauge']['trackedViews']['year_to_date']['value'],
            'the transfer is not taken off',
        );
    }

    /** Three tracked months in December: the intro and the card both speak for three, never twelve. */
    public function test_the_intro_and_net_cash_flow_cover_the_tracked_months(): void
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

        $response = $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSeeText('Year-to-date figures cover 3 tracked months, and Net Cash Flow is measured against the plan for those same months.')
            ->assertDontSeeText('elapsed months');

        $gauge = $response->viewData('chartPayload')['summary']['cashGauge'];
        $this->assertSame(3, $gauge['monthsTracked']);
        $this->assertEquals(['value' => 2322, 'reference' => 1542], $gauge['trackedViews']['year_to_date']);
    }

    public function test_the_intro_claims_no_months_when_nothing_is_tracked(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertDontSeeText('Year-to-date figures cover');
    }

    /** Per month divides each year by its tracked months, so a year short of twelve says how many. */
    public function test_the_per_month_view_names_the_months_each_short_year_tracked(): void
    {
        UserSetting::query()->forceCreate([
            'user_id' => $this->user->id,
            'view_preferences' => ['report.amount_display' => 'monthly'],
        ]);

        $expense = Category::factory()->for($this->user)->create();
        foreach (range(1, 12) as $month) {
            $this->track($expense, 2024, $month, 700);
        }
        $this->track($expense, 2025, 1, 750);
        $this->track($expense, 2025, 2, 750);
        $this->track($expense, 2026, 1, 800);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSeeText('monthly averages over the months each year has tracked: 2 in 2025 and 1 in 2026.')
            ->assertSeeTextInOrder(['2025 (2 mo.)', '2026 Budget', '2026 YTD (1 mo.)'])
            ->assertDontSeeText('(12 mo.)')
            ->assertDontSeeText('still in progress');
    }

    public function test_an_entry_in_the_current_month_brings_the_in_progress_note(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        $this->track($expense, 2026, 7, 800);

        $this->get('/reports/budget/2026')->assertOk()->assertDontSeeText('still in progress');

        $this->track($expense, 2026, 8, 90);

        $this->get('/reports/budget/2026')->assertOk()
            ->assertSeeText('August 2026 is still in progress and counts as a full month.')
            // Per year divides nothing, so its headings carry no count.
            ->assertDontSeeText('mo.)');
    }

    public function test_biggest_movers_says_how_many_months_both_years_tracked(): void
    {
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        foreach ([1, 2, 3, 4] as $month) {
            $this->track($expense, 2025, $month, 500);
        }
        $this->track($expense, 2026, 1, 540);
        $this->track($expense, 2026, 2, 540);

        $this->get('/reports/budget/2026')->assertOk()
            ->assertSeeTextInOrder(['Biggest Movers — 2026 vs. 2025', '2 months tracked in both', '$1,000.00', '$1,080.00', '+$80.00']);
    }

    /** The summary block is the one thing the year selector scopes. */
    public function test_summary_cards_show_empty_copy_for_an_untracked_year(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('Summary — 2026')
            ->assertSee('Nothing tracked against a budget for 2026 yet.')
            ->assertSee('Nothing tracked for 2026 yet.')
            ->assertSee('Needs a 2026 budget and some tracked months.');
    }

    public function test_report_empty_state_links_to_budget(): void
    {
        $this->get('/reports/budget/2024')
            ->assertOk()
            ->assertSee('No budget data for 2024');
    }

    public function test_with_no_categories_the_empty_report_sends_to_the_setup(): void
    {
        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('A budget starts with categories')
            ->assertSee('href="'.route('budget.setup.start').'"', false)
            ->assertDontSee('Budget Planning page');
    }

    public function test_with_categories_but_no_budget_the_report_does_not_offer_the_setup(): void
    {
        Category::factory()->for($this->user)->create();

        // Every category is a row, budgeted or not, so this is the report's
        // own empty states rather than the no-categories one.
        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSee('Needs a 2026 budget and some tracked months.')
            ->assertDontSee('A budget starts with categories')
            ->assertDontSee('href="'.route('budget.setup.start').'"', false);
    }

    /**
     * The per-year table is detail you open on purpose. The trigger has to precede
     * the region it controls and carry `.collapsed` from the server, because the
     * Show/Hide label is a CSS switch on that class — without it both labels paint
     * at once until the first toggle.
     */
    public function test_the_per_year_table_is_collapsed_behind_a_toggle(): void
    {
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);
        $this->track($expense, 2026, 1, 700);

        $this->get('/reports/budget/2026')
            ->assertOk()
            ->assertSeeInOrder([
                'collapse-toggle collapsed',
                'aria-expanded="false"',
                'aria-controls="yearDetail"',
                '<span class="when-collapsed">Show year-by-year detail</span>',
                '<span class="when-expanded">Hide year-by-year detail</span>',
                '<div class="collapse" id="yearDetail">',
                // The table itself, still inside that region.
                'report-table',
                'Groceries',
            ], false);
    }

    /**
     * The spend gauge and the monthly over/under read one budget between them, so
     * they hold the two col-md-6 slots and stay adjacent on the 2-up tier; net cash
     * flow takes the slot that goes full width at md. Pinned because a later edit
     * reshuffling these cards would silently split the pair again.
     */
    public function test_the_budget_pair_sits_together_with_net_cash_flow_last(): void
    {
        $expense = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 6000]);

        $html = $this->get('/reports/budget/2026')->assertOk()->getContent();

        $this->assertLessThan(
            strpos($html, 'Monthly Over / Under'),
            strpos($html, 'vs. Budget'),
            'The spend gauge must come first.'
        );
        $this->assertLessThan(
            strpos($html, 'Net Cash Flow'),
            strpos($html, 'Monthly Over / Under'),
            'Net cash flow must come last, or the budget pair is split at md.'
        );
        // The pair takes the half-width slots; net cash flow takes the wide one.
        $this->assertStringContainsString('<div class="col-xl-4">', $html);
    }

    /**
     * Category by Year is 1 + n cards the browser adds and removes, so the
     * server renders the first card on the busiest expense category, both
     * templates the script clones, and the ranking each added card opens on.
     */
    public function test_category_by_year_renders_one_card_its_templates_and_the_ranking(): void
    {
        $quiet = Category::factory()->for($this->user)->create(['name' => 'Stamps']);
        $busy = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $middle = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        $this->track($quiet, 2026, 1, 5);
        $this->track($busy, 2026, 1, 900);
        $this->track($middle, 2026, 1, 300);

        $response = $this->get('/reports/budget/2026')->assertOk();

        $response->assertSeeInOrder([
            'id="addCategoryChart"',
            'id="categoryCharts"',
            'category-chart-select',
            'id="categoryChartTemplate"',
            'id="categoryPickerTemplate"',
        ], false);
        $this->assertSame(1, substr_count(
            $response->getContent(),
            '<option value="'.$busy->id.'" selected>',
        ));

        $payload = $response->viewData('chartPayload')['category'];
        $this->assertSame($busy->id, $payload['defaultId']);
        $this->assertSame([$busy->id, $middle->id, $quiet->id], $payload['rankedIds']);
    }
}
