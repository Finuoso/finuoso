<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BudgetPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_page_groups_categories_and_shows_totals(): void
    {
        $income = Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);
        $expense = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food']);

        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 60000]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 4800]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSeeInOrder(['Budget year', '2026'])
            ->assertSee('Cash In')
            ->assertSee('Cash Out')
            ->assertSee('Paycheck')
            ->assertSee('Groceries')
            // Group/cash-flow subtotals still render as formatted currency...
            ->assertSee('$60,000.00')
            ->assertSee('$4,800.00')
            // ...while the per-category amount is an inline, autosaving input.
            ->assertSee('value="60000.00"', false)
            ->assertSee('value="4800.00"', false)
            ->assertSee('data-catid="'.$expense->id.'"', false);
    }

    /**
     * The year is a picker, not just a label. Its list is budget years plus the
     * year on screen and the current one, so it always contains where you are.
     */
    public function test_the_year_is_a_dropdown_over_every_navigable_year(): void
    {
        $category = Category::factory()->for($this->user)->create();
        foreach ([2023, 2026] as $year) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => $year]);
        }

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('year-picker', false)
            ->assertSee('href="'.route('budget.index', 2023).'"', false)
            ->assertSee('href="'.route('budget.index', 2026).'"', false)
            // The current year is offered even with no budget of its own.
            ->assertSee('href="'.route('budget.index', now()->year).'"', false)
            // Glyph arrows, not "« Previous (2023)" — the labels are what wrapped.
            // The word survives only as the accessible name, which is the point.
            ->assertSee('year-nav-arrow', false)
            ->assertSee('aria-label="Previous year (2023)"', false)
            ->assertDontSee('&laquo; Previous', false);
    }

    public function test_all_three_cash_flow_sections_render_with_no_categories(): void
    {
        // Edit Categories mode builds a user's first category into this markup,
        // so every section — heading, "+ Group" button and above all the
        // .cash-flow-total row every insertion anchors on — has to be there
        // before there is anything to put in it.
        $response = $this->get('/budget/2026')->assertOk();

        foreach (CashFlow::cases() as $flow) {
            $response->assertSee('data-cash-flow="'.$flow->value.'"', false)
                ->assertSee('id="cashFlowTotal_'.$flow->value.'"', false);
        }

        $response->assertSee('new-group-btn', false)
            ->assertSee('cash-flow-total', false)
            // Hidden while empty, but present.
            ->assertSee('table table-hover d-none', false)
            ->assertSee('id="categoryTable"', false);
    }

    public function test_empty_state_offers_the_setup_modal_instead_of_the_deprecated_page(): void
    {
        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('Set up categories')
            // The banner keeps its one button, which opens the modal (whose
            // first card is the step-by-step setup).
            ->assertSee('data-bs-toggle="modal" data-bs-target="#categorySetupModal">Set up categories</button>', false)
            ->assertSee('id="categorySetupModal"', false)
            // Edit Categories is the way into building from scratch, so it stays;
            // resetting a budget with no categories does nothing, so it goes.
            ->assertSee('id="editCategoriesBtn"', false)
            ->assertDontSee('id="resetBudgetBtn"', false)
            // The old alert sent people to the deprecated categories page.
            // (Its URL can't be asserted on — categories.store shares the path.)
            ->assertDontSee('Create your categories');
    }

    public function test_the_setup_modal_offers_three_ways_in_with_step_by_step_recommended_first(): void
    {
        $html = $this->get('/budget/2026')->assertOk()->getContent();
        $modal = Str::betweenFirst($html, 'id="categorySetupModal"', 'modal-footer');

        $this->assertSame(3, preg_match_all('/class="list-group-item[ "]/', $modal));
        $this->assertMatchesRegularExpression('/Set up step by step\s*<span class="badge[^"]*">Recommended<\/span>/', $modal);
        $this->assertStringContainsString('Choose from a common set of '.count(config('finuoso.sample_categories')).',', $modal);
        $this->assertTrue(
            strpos($modal, 'Set up step by step') < strpos($modal, 'Start with a sample set')
            && strpos($modal, 'Start with a sample set') < strpos($modal, 'Build from scratch'),
        );
        $this->assertStringNotContainsString('Planned', $modal);
        $this->assertStringNotContainsString('Import from a data file', $modal);

        // One text colour on all three: the two link cards once took the muted
        // action colour beside the sample set's text-body button, leaving the
        // recommended card the faintest.
        $this->assertSame(2, preg_match_all('/<a [^>]*class="list-group-item list-group-item-action p-3 text-body"/', $modal));
        $this->assertStringContainsString('<button type="submit" class="btn btn-link text-start text-decoration-none w-100 h-100 p-3 text-body">', $modal);
    }

    public function test_the_setup_modal_links_to_getting_started_as_a_plain_link(): void
    {
        $html = $this->get('/budget/2026')->assertOk()->getContent();
        $modal = Str::betweenFirst($html, 'id="categorySetupModal"', 'modal-footer');

        $this->assertStringContainsString('New here? <a href="'.route('help.show', 'getting-started').'">Getting started</a>', $modal);
        // Not the help-link component, whose modal would stack on this one.
        $this->assertStringNotContainsString('data-help=', $modal);
    }

    public function test_reset_budget_returns_once_categories_exist(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('id="resetBudgetBtn"', false)
            // The modal markup is gone; the script's references to it by id and
            // by name stay, which is why neither is what this asserts on.
            ->assertDontSee('id="categorySetupModal"', false)
            ->assertDontSee('No categories exist yet');
    }

    public function test_edit_category_modal_offers_delete(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('id="deleteCategoryBtn"', false)
            ->assertSee('id="deleteCategoryModal"', false)
            ->assertSee('Delete permanently');
    }

    /**
     * budgets.amount is always annual; the "Per month" preference only changes
     * what the planner shows/accepts. The default (annual) renders unchanged.
     */
    public function test_amounts_render_in_the_users_chosen_unit(): void
    {
        $category = Category::factory()->for($this->user)->create(['group_name' => 'Food']);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 1200]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('value="1200.00"', false)
            ->assertSee('$1,200.00');

        $this->putJson('/settings/view-preference', [
            'key' => 'budget.amount_display', 'value' => 'monthly',
        ])->assertOk();

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('value="100.00"', false)
            ->assertSee('$100.00')
            ->assertDontSee('value="1200.00"', false);
    }

    /**
     * The income-wording rule: one hint, under the income heading, asking for
     * the period the amounts are typed in.
     */
    public function test_the_income_section_says_what_to_enter_in_the_users_chosen_unit(): void
    {
        Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);

        $hint = fn (string $period) => 'Enter your pay as it lands in your bank account, counting every paycheck in the '
            .$period.'. If you pay your own income tax (self-employed or a side business), enter the full amount '
            .'you receive and record the tax you set aside under Taxes. You can also plan your pay before tax and deductions.';
        $text = fn () => Str::squish(strip_tags($this->get('/budget/2026')->assertOk()->getContent()));

        $page = $text();
        $this->assertSame(1, substr_count($page, $hint('year')));
        // The one mention is the Summary's own row, hidden until a line is marked.
        $this->assertSame(1, substr_count(strtolower($page), 'take-home'));

        $this->putJson('/settings/view-preference', [
            'key' => 'budget.amount_display', 'value' => 'monthly',
        ])->assertOk();

        $this->assertStringContainsString($hint('month'), $text());
    }

    // -------------------------------------------------------------- view preferences

    /**
     * The optional column is always rendered and CSS decides whether it shows, so
     * a toggle costs no round trip — only the table's class list changes.
     */
    public function test_the_detail_column_renders_whatever_the_preferences_say(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $category->id, 'year' => 2025, 'amount' => 900]);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 1200, 'note' => 'Costco run every 3 weeks']);

        $this->get('/budget/2026')
            ->assertOk()
            // Last year's figure, and its annual truth for the Amounts toggle.
            ->assertSee('data-prev-amount="900.00"', false)
            ->assertSee('$900.00')
            ->assertSee('Costco run every 3 weeks')
            // Row-level has-note is what tells CSS the note may take the icon's place.
            ->assertSee('class="collapse category-row has-note"', false);
    }

    /**
     * The note icon opens a popover that shows the note and hands off to the
     * modal, so the note has to reach the browser as data rather than as a
     * `title` — Bootstrap turns a trigger's title into the popover's header, and
     * the popover is what shows the note now. The opt-in attribute is
     * unconditional: with no note the module falls through and the click still
     * opens the modal, which is what keeps adding a note one click.
     */
    public function test_the_note_button_opts_into_the_popover_and_keeps_the_note_out_of_its_title(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 1200,
            'note' => 'Costco run every 3 weeks',
        ]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('data-note-popover', false)
            ->assertSee('data-note="Costco run every 3 weeks"', false)
            ->assertSee('aria-label="Show note for Groceries"', false)
            ->assertDontSee('title="Costco run every 3 weeks"', false);

        $bare = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $bare->id, 'year' => 2026, 'amount' => 100]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('aria-label="Add a note to Fuel"', false);
    }

    public function test_a_category_with_no_prior_year_renders_an_empty_detail_cell(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 1200]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('data-prev-amount=""', false)
            ->assertDontSee('class="collapse category-row has-note"', false);
    }

    /**
     * The Previous Year column's second figure: what was actually tracked
     * against that budget, colored the way BudgetVarianceService already
     * colors a tracking cell — unfavorable direction only, warn/alert
     * thresholds from config.
     */
    public function test_previous_years_actual_renders_next_to_its_budget_and_colors_when_unfavorable(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);
        $category = Category::factory()->for($this->user)
            ->create(['name' => 'Groceries', 'cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $category->id, 'year' => 2025, 'amount' => 6000]);
        // 7,500 tracked against a 6,000 budget: 25% over, the alert threshold.
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2025, 'month' => 6, 'amount' => 7500,
        ]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('data-prev-amount="6000.00"', false)
            ->assertSee('data-prev-actual="7500.00"', false)
            ->assertSee('class="prev-year-actual text-danger"', false)
            ->assertSee('$7,500.00')
            // Static label, never a restated figure — see the tooltip comment
            // in _category-row.blade.php.
            ->assertSee('title="2025 Budget → Actual"', false);
    }

    public function test_a_category_tracked_but_never_budgeted_last_year_still_shows_its_actual(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2025, 'month' => 3, 'amount' => 450,
        ]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('data-prev-amount=""', false)
            ->assertSee('data-prev-actual="450.00"', false)
            // No budget to judge it against, so no color and no arrow.
            ->assertDontSee('prev-year-sep', false);
    }

    public function test_no_prior_tracking_renders_the_budget_alone_with_no_actual(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)
            ->create(['category_id' => $category->id, 'year' => 2025, 'amount' => 900]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('data-prev-amount="900.00"', false)
            // Not "prev-year-actual" bare: the reconversion script's own selector
            // string mentions the class regardless of whether any span carries it.
            ->assertDontSee('class="prev-year-actual', false)
            ->assertSee('title="2025 Budget"', false);
    }

    /**
     * The table has no header row, so the View dropdown's Previous Year toggle
     * is what names the column instead — a hint in the same slot the narrow
     * note uses, since the table can't show both at once.
     */
    public function test_the_previous_year_toggle_carries_a_hint_naming_the_column(): void
    {
        Category::factory()->for($this->user)->create();

        $html = $this->get('/budget/2026')->assertOk()->getContent();

        $this->assertStringContainsString('Budget → Actual', $html);
        // Not a bare count of "data-narrow-hint": the narrow-gate script's own
        // selector string contains it too, regardless of how many toggles
        // render the markup. "data-narrow-hint>" only matches the rendered
        // attribute. Display notes is self-explanatory and gets no hint of its
        // own, so only one toggle should carry it.
        $this->assertSame(1, substr_count($html, 'data-narrow-hint>'));
    }

    /**
     * Previous Year and Notes only take visible effect at lg and up; below that
     * the switch would save a preference doing nothing on screen, so it's
     * grayed out and says why rather than silently lying about being in effect.
     * That note lives in the same slot as the hint above — the markup carries
     * both, and JS (untested here) is what picks one per viewport width.
     */
    public function test_the_narrow_gated_view_options_carry_their_opt_out_markup(): void
    {
        Category::factory()->for($this->user)->create();

        $response = $this->get('/budget/2026')->assertOk();

        $response->assertSee('id="viewPref_show-prev-year"', false)
            ->assertSee('data-view-pref="budget.show_prev_year"', false)
            ->assertSee('data-narrow-gated', false)
            ->assertSee('data-narrow-note', false)
            ->assertSee('View is too narrow');

        // Group headings isn't gated by the detail column's breakpoint.
        $response->assertSeeInOrder(['id="viewPref_show-groups"', 'id="viewPref_show-prev-year"'], false);
    }

    /** Defaults: groups and notes on, previous year off. */
    public function test_the_table_carries_the_default_view_preference_classes(): void
    {
        Category::factory()->for($this->user)->create();

        $classes = $this->plannerTableClasses();

        $this->assertContains('show-groups', $classes);
        $this->assertContains('show-notes', $classes);
        $this->assertNotContains('show-prev-year', $classes);
    }

    public function test_turning_a_view_preference_on_changes_only_the_class_list(): void
    {
        Category::factory()->for($this->user)->create(['group_name' => 'Food']);

        $this->putJson('/settings/view-preference', [
            'key' => 'budget.show_prev_year', 'value' => true,
        ])->assertOk();
        $this->putJson('/settings/view-preference', [
            'key' => 'budget.show_groups', 'value' => false,
        ])->assertOk();

        $classes = $this->plannerTableClasses();

        $this->assertContains('show-prev-year', $classes);
        $this->assertNotContains('show-groups', $classes);

        // Groups-off is a CSS concern only: the headers are still in the markup,
        // which is what lets turning it back on restore each group's open state.
        $this->get('/budget/2026')->assertSee('group-header', false);
    }

    /**
     * The class list on #categoryTable itself. Not a substring search over the
     * page: every class here also appears as a data-view-pref-class on the
     * switch that toggles it, so "is it off" needs the table, not the document.
     *
     * @return list<string>
     */
    private function plannerTableClasses(): array
    {
        $html = $this->get('/budget/2026')->assertOk()->getContent();

        preg_match('/<table class="([^"]*)"[^>]*id="categoryTable"/', $html, $matches);
        $this->assertNotEmpty($matches, 'Could not find #categoryTable in the rendered page.');

        return preg_split('/\s+/', trim($matches[1]));
    }

    /** The three switches that drive them all live in one dropdown on the toolbar. */
    public function test_the_view_dropdown_offers_every_planner_preference(): void
    {
        Category::factory()->for($this->user)->create();

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('id="viewOptions"', false)
            ->assertSee('data-view-pref="budget.show_groups"', false)
            ->assertSee('data-view-pref="budget.show_prev_year"', false)
            ->assertSee('data-view-pref="budget.show_notes"', false)
            ->assertSee('data-view-pref-target="#categoryTable"', false);
    }

    /** Every row in the grid has to agree on width, or the columns shear. */
    public function test_the_heading_and_total_rows_span_the_optional_column(): void
    {
        Category::factory()->for($this->user)->create(['group_name' => 'Food']);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('colspan="3"', false)
            ->assertSee('<th class="detail-col"></th>', false);
    }

    /**
     * Zero is an empty box over a "0.00" placeholder — see the blank-amount half
     * of the tracking rule. Funding a category should be typing, not overwriting.
     */
    public function test_unbudgeted_category_renders_an_empty_amount_input(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('class="form-control currency-input budget-amount"', false)
            ->assertSee('value=""', false)
            ->assertSee('placeholder="0.00"', false)
            ->assertDontSee('value="0.00"', false)
            ->assertDontSee('budget-amount derived', false)
            ->assertDontSee('itemize-btn locked', false);
    }

    /**
     * A stored $0 and no row at all are the same figure everywhere money is
     * added up, so they have to look the same too. The row still carries the
     * annual truth in data-amount, which is what every total on the page sums.
     */
    public function test_a_zero_budget_renders_the_same_empty_box_as_no_budget(): void
    {
        $zero = Category::factory()->for($this->user)->create(['name' => 'Parking']);
        $funded = Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        Budget::factory()->for($this->user)->create([
            'category_id' => $zero->id, 'year' => 2026, 'amount' => 0,
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $funded->id, 'year' => 2026, 'amount' => 1200,
        ]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('value=""', false)
            ->assertSee('value="1200.00"', false)
            ->assertDontSee('value="0.00"', false)
            ->assertSee('data-amount="0.00"', false);
    }

    public function test_itemized_category_renders_a_locked_amount_input(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 0,
        ]);
        $budget->items()->create(['name' => 'Electric', 'amount' => 150, 'sort_order' => 0]);
        $budget->syncAmountFromItems();

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('currency-input budget-amount derived', false)
            ->assertSee('readonly', false)
            ->assertSee('itemize-btn locked', false);
    }

    public function test_page_renders_categories_in_sort_order_within_a_group(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Zucchini', 'group_name' => 'Food', 'sort_order' => 0]);
        Category::factory()->for($this->user)->create(['name' => 'Apples', 'group_name' => 'Food', 'sort_order' => 1]);

        $this->get('/budget/2026')->assertOk()->assertSeeInOrder(['Zucchini', 'Apples']);
    }

    public function test_year_defaults_to_current_and_clamps_out_of_range(): void
    {
        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', (string) now()->year]);
        $this->get('/budget/'.(now()->year + 5))->assertOk()->assertSeeInOrder(['Budget year', (string) now()->year]);
    }

    public function test_entry_update_upserts_and_returns_totals(): void
    {
        $category = Category::factory()->for($this->user)->create(['group_name' => 'Food']);

        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 350.50])
            ->assertOk()
            ->assertJson([
                'amount' => '$350.50',
                'group' => 'Food',
                'group_total' => '$350.50',
                'cash_flow' => CashFlow::Expense->value,
                'cash_flow_total' => '$350.50',
            ]);

        $this->assertDatabaseHas('budgets', ['category_id' => $category->id, 'year' => 2026]);

        // Second write updates the same row instead of duplicating it
        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 400])->assertOk();
        $this->assertSame(1, Budget::where('category_id', $category->id)->where('year', 2026)->count());
        $this->assertSame('400.00', Budget::where('category_id', $category->id)->value('amount'));
    }

    /**
     * Clearing a planner cell posts 0 (money-cell's blank: 'null' path, mapped
     * to zero by the page). It is a value, not a deletion: the row survives with
     * its note, and Reset Budget stays the only thing that removes rows. An
     * itemized row cannot reach here at all — its field is readonly and the
     * endpoint 422s, which the itemized test below pins.
     */
    public function test_clearing_an_amount_stores_zero_and_keeps_the_row_and_its_note(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 1200, 'note' => 'Raised for inflation',
        ]);

        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 0])
            ->assertOk()
            ->assertJson(['amount_raw' => '0.00', 'note' => 'Raised for inflation']);

        $this->assertDatabaseHas('budgets', [
            'id' => $budget->id, 'amount' => '0.00', 'note' => 'Raised for inflation',
        ]);
        $this->assertSame(1, Budget::where('category_id', $category->id)->where('year', 2026)->count());
    }

    public function test_entry_update_rejects_bad_amounts(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => -5])
            ->assertUnprocessable();
        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 'abc'])
            ->assertUnprocessable();
    }

    public function test_entry_update_returns_the_keys_the_planner_repaints_from(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 350.5])
            ->assertOk()
            ->assertJson([
                'amount_raw' => '350.50',
                'itemized' => false,
                'note' => null,
                'category_id' => $category->id,
                'items' => [],
            ]);
    }

    /**
     * group_total speaks for the edited category's own section. Keyed by group
     * name alone it answered with whichever cash flow the summary query happened
     * to return last, so saving a Cash Out amount repainted the Cash In header.
     */
    public function test_entry_update_scopes_group_total_to_the_categorys_cash_flow(): void
    {
        $income = Category::factory()->for($this->user)->income()->create(['group_name' => 'Other']);
        $expense = Category::factory()->for($this->user)->create(['group_name' => 'Other']);
        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 1200]);

        $this->putJson('/budget/2026/categories/'.$expense->id, ['amount' => 340])
            ->assertOk()
            ->assertJson([
                'group' => 'Other',
                'group_total' => '$340.00',
                'cash_flow' => CashFlow::Expense->value,
                'cash_flow_total' => '$340.00',
            ]);

        // ...and the other section's identically named group is untouched.
        $this->putJson('/budget/2026/categories/'.$income->id, ['amount' => 1200])
            ->assertOk()
            ->assertJson(['group' => 'Other', 'group_total' => '$1,200.00']);
    }

    /**
     * Both sections' "Other" headers must carry their own subtotal. The two
     * figures are distinct, so seeing both proves neither overwrote the other.
     */
    public function test_page_renders_a_separate_subtotal_for_each_sections_same_named_group(): void
    {
        $income = Category::factory()->for($this->user)->income()->create(['group_name' => 'Other']);
        $expense = Category::factory()->for($this->user)->create(['group_name' => 'Other']);

        Budget::factory()->for($this->user)->create(['category_id' => $income->id, 'year' => 2026, 'amount' => 1200]);
        Budget::factory()->for($this->user)->create(['category_id' => $expense->id, 'year' => 2026, 'amount' => 340]);

        $html = $this->get('/budget/2026')->assertOk()->getContent();

        // Counted, not assertSee'd: each figure is also its section's total, so a
        // page that printed one group's subtotal into both headers would still
        // "see" both. Three occurrences each — group subtotal, section total, and
        // the Summary section's restatement of that total — is what says the
        // group row carries its own number.
        $this->assertSame(3, substr_count($html, '$1,200.00'));
        $this->assertSame(3, substr_count($html, '$340.00'));
    }

    public function test_note_can_be_written_without_an_amount(): void
    {
        $category = Category::factory()->for($this->user)->create();

        // Creates the row at $0 for a category that has no budget entry yet
        $this->putJson('/budget/2026/categories/'.$category->id, ['note' => 'Raised for inflation'])
            ->assertOk()
            ->assertJson(['note' => 'Raised for inflation', 'amount_raw' => '0.00']);

        $this->assertDatabaseHas('budgets', [
            'category_id' => $category->id, 'year' => 2026, 'note' => 'Raised for inflation',
        ]);

        // A later amount edit leaves the note alone, and vice versa
        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 500])
            ->assertOk()->assertJson(['note' => 'Raised for inflation', 'amount_raw' => '500.00']);

        $this->putJson('/budget/2026/categories/'.$category->id, ['note' => null])
            ->assertOk()->assertJson(['note' => null, 'amount_raw' => '500.00']);
    }

    public function test_itemized_entry_rejects_an_amount_but_still_accepts_a_note(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => 0,
        ]);
        $budget->items()->create(['name' => 'Electric', 'amount' => 150, 'sort_order' => 0]);
        $budget->syncAmountFromItems();

        $this->putJson('/budget/2026/categories/'.$category->id, ['amount' => 99])
            ->assertStatus(422);

        $this->putJson('/budget/2026/categories/'.$category->id, ['note' => 'Two meters'])
            ->assertOk()
            ->assertJson(['note' => 'Two meters', 'itemized' => true, 'amount_raw' => '150.00']);
    }

    public function test_year_creation_copy_latest_and_blank(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2024, 'amount' => 1200]);

        // copy latest into 2026
        $this->postJson('/budget/2026', ['option' => 'copy_latest'])
            ->assertOk()->assertJson(['success' => true]);
        $this->assertSame('1200.00', Budget::where('year', 2026)->value('amount'));

        // already exists now
        $this->postJson('/budget/2026', ['option' => 'blank'])->assertUnprocessable();

        // blank year for 2025
        $this->postJson('/budget/2025', ['option' => 'blank'])->assertOk();
        $this->assertSame('0.00', Budget::where('year', 2025)->value('amount'));
    }

    public function test_year_creation_copy_specific_year(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2023, 'amount' => 900]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2024, 'amount' => 1100]);

        $this->postJson('/budget/2026', ['option' => 'copy_year', 'source_year' => 2023])
            ->assertOk();
        $this->assertSame('900.00', Budget::where('year', 2026)->value('amount'));
    }

    public function test_reset_with_purge_and_blank_wipes_existing_entries_and_items(): void
    {
        $keep = Category::factory()->for($this->user)->create();
        $other = Category::factory()->for($this->user)->create();
        $budget = Budget::factory()->for($this->user)->create(['category_id' => $keep->id, 'year' => 2026, 'amount' => 500]);
        $item = $budget->items()->create(['name' => 'Rent', 'amount' => 500, 'sort_order' => 0]);

        $this->postJson('/budget/2026', ['option' => 'blank', 'reset' => true, 'purge' => true])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame('0.00', Budget::where('category_id', $keep->id)->where('year', 2026)->value('amount'));
        $this->assertSame('0.00', Budget::where('category_id', $other->id)->where('year', 2026)->value('amount'));
        $this->assertDatabaseMissing('budget_items', ['id' => $item->id]);
    }

    public function test_reset_with_purge_and_copy_year_replaces_existing_entries(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2023, 'amount' => 900]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 10000]);

        $this->postJson('/budget/2026', ['option' => 'copy_year', 'source_year' => 2023, 'reset' => true, 'purge' => true])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame('900.00', Budget::where('category_id', $category->id)->where('year', 2026)->value('amount'));
    }

    public function test_reset_without_purge_backfills_missing_categories_and_preserves_existing(): void
    {
        $edited = Category::factory()->for($this->user)->create();
        $missing = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $edited->id, 'year' => 2026, 'amount' => 10000]);
        Budget::factory()->for($this->user)->create(['category_id' => $edited->id, 'year' => 2025, 'amount' => 20000]);
        Budget::factory()->for($this->user)->create(['category_id' => $missing->id, 'year' => 2025, 'amount' => 30000]);

        $this->postJson('/budget/2026', ['option' => 'copy_year', 'source_year' => 2025, 'reset' => true, 'purge' => false])
            ->assertOk()->assertJson(['success' => true]);

        // Existing 2026 entry untouched...
        $this->assertSame('10000.00', Budget::where('category_id', $edited->id)->where('year', 2026)->value('amount'));
        // ...missing category backfilled from the source year
        $this->assertSame('30000.00', Budget::where('category_id', $missing->id)->where('year', 2026)->value('amount'));
    }

    public function test_reset_without_purge_treats_zero_entries_as_replaceable(): void
    {
        $nonZero = Category::factory()->for($this->user)->create();
        $zeroed = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $nonZero->id, 'year' => 2026, 'amount' => 10000]);
        Budget::factory()->for($this->user)->create(['category_id' => $zeroed->id, 'year' => 2026, 'amount' => 0]);
        Budget::factory()->for($this->user)->create(['category_id' => $nonZero->id, 'year' => 2025, 'amount' => 99999]);
        Budget::factory()->for($this->user)->create(['category_id' => $zeroed->id, 'year' => 2025, 'amount' => 1200]);

        $this->postJson('/budget/2026', ['option' => 'copy_year', 'source_year' => 2025, 'reset' => true, 'purge' => false])
            ->assertOk()->assertJson(['success' => true]);

        // Non-zero entry is a real user value — left untouched.
        $this->assertSame('10000.00', Budget::where('category_id', $nonZero->id)->where('year', 2026)->value('amount'));
        // $0 placeholder is treated the same as missing — replaced from the source year.
        $this->assertSame('1200.00', Budget::where('category_id', $zeroed->id)->where('year', 2026)->value('amount'));
        // Still exactly one row per category (updated in place, not duplicated).
        $this->assertSame(1, Budget::where('category_id', $zeroed->id)->where('year', 2026)->count());
    }

    public function test_store_still_rejects_when_year_already_exists_and_reset_is_not_set(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => 100]);

        $this->postJson('/budget/2026', ['option' => 'blank'])->assertUnprocessable();
    }

    public function test_years_endpoint_lists_years_newest_first(): void
    {
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2023]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2025]);

        $this->getJson('/api/budget-years')
            ->assertOk()
            ->assertJson(['years' => [2025, 2023], 'latest' => 2025]);
    }

    /**
     * The reset confirmation quotes what it is about to destroy, so the count has
     * to be real — see YearNavigationService::budgetCountsByYear.
     */
    public function test_years_endpoint_counts_entries_per_year(): void
    {
        $first = Category::factory()->for($this->user)->create();
        $second = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $first->id, 'year' => 2026]);
        Budget::factory()->for($this->user)->create(['category_id' => $second->id, 'year' => 2026]);
        Budget::factory()->for($this->user)->create(['category_id' => $first->id, 'year' => 2025]);

        $this->getJson('/api/budget-years')
            ->assertOk()
            ->assertJson(['counts' => [2026 => 2, 2025 => 1]]);
    }

    public function test_years_endpoint_counts_only_the_signed_in_users_entries(): void
    {
        $stranger = User::factory()->create();
        $theirs = Category::factory()->for($stranger)->create();
        Budget::factory()->for($stranger)->create(['category_id' => $theirs->id, 'year' => 2026]);

        $mine = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create(['category_id' => $mine->id, 'year' => 2026]);

        $this->getJson('/api/budget-years')
            ->assertOk()
            ->assertJson(['counts' => [2026 => 1]]);
    }

    // --- Budget Remaining ---
    //
    // There is no JS test harness in this repo, so what these pin is the contract
    // between the server-rendered figure and the browser's repaint of it: the
    // arithmetic, the four tints, and the data-warn-within attribute the JS reads
    // the threshold from rather than restating it. See the Budget Remaining rule.

    /** @param  array<string, int>  $amounts  cash flow => annual amount */
    private function budgetYear(array $amounts, int $year = 2026): void
    {
        foreach ($amounts as $flow => $amount) {
            $factory = Category::factory()->for($this->user);
            $category = match ($flow) {
                'income' => $factory->income()->create(),
                'transfer' => $factory->transfer()->create(),
                default => $factory->create(),
            };
            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => $year, 'amount' => $amount,
            ]);
        }
    }

    public function test_the_summary_restates_the_section_totals_and_what_is_left(): void
    {
        $this->budgetYear(['income' => 60000, 'expense' => 45000, 'transfer' => 4000]);

        $this->get('/budget/2026')
            ->assertOk()
            ->assertSee('Summary')
            ->assertSee('Budget Remaining')
            // in − out − transfers: a transfer is cash leaving the budget.
            ->assertSee('$11,000.00')
            ->assertSee('id="budgetRemainingTotal"', false)
            ->assertSee('id="budgetRemainingChip"', false)
            ->assertSee('data-warn-within="'.config('finuoso.budget_remaining.warn_within').'"', false);
    }

    public function test_a_comfortable_surplus_reads_green(): void
    {
        $this->budgetYear(['income' => 60000, 'expense' => 45000]);

        $this->get('/budget/2026')->assertOk()
            ->assertSee('class="text-end text-success"', false);
    }

    /** Within the warning band of zero, but not yet over it. */
    public function test_a_surplus_inside_the_warning_band_reads_amber(): void
    {
        $this->budgetYear(['income' => 45100, 'expense' => 45000]);

        $this->get('/budget/2026')->assertOk()
            ->assertSee('class="text-end text-warning-emphasis"', false);
    }

    public function test_spending_past_the_income_reads_red(): void
    {
        $this->budgetYear(['income' => 45000, 'expense' => 46000]);

        $this->get('/budget/2026')->assertOk()
            ->assertSee('class="text-end text-danger"', false);
    }

    /**
     * A year with nothing budgeted totals zero everywhere, which would otherwise
     * be an amber $0.00 — a confident statement about nothing.
     */
    public function test_a_year_with_nothing_budgeted_reads_as_an_em_dash(): void
    {
        Category::factory()->for($this->user)->create();

        // Not assertDontSee on the amber class: it also appears in the page's own
        // script, which holds the browser's copy of these three tints.
        $this->get('/budget/2026')->assertOk()
            ->assertSee('class="text-end text-muted"', false)
            ->assertDontSee('class="text-end text-warning-emphasis"', false);
    }

    /** The Amounts unit rescales the figure; it must not repaint the color. */
    public function test_the_monthly_unit_rescales_the_figure_but_not_its_tint(): void
    {
        $this->budgetYear(['income' => 60000, 'expense' => 45000]);
        $this->user->settings()->create([
            'view_preferences' => ['budget.amount_display' => 'monthly'],
        ]);

        $this->get('/budget/2026')->assertOk()
            ->assertSee('$1,250.00')                                  // 15000 / 12
            ->assertSee('class="text-end text-success"', false);      // still green
    }

    /** With no categories the table is hidden, so the chip has nothing to say. */
    public function test_the_chip_is_absent_with_no_categories(): void
    {
        $this->get('/budget/2026')->assertOk()
            ->assertDontSee('id="budgetRemainingChip"', false);
    }
}
