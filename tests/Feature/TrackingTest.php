<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
    }

    public function test_grid_renders_with_existing_entries_and_budget_notice(): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 3, 'amount' => 412.55,
        ]);

        // A year holding tracking and no budget is an ordinary state — it is what
        // a backfill produces — so the notice describes what is missing (the
        // comparison) rather than telling the user to go elsewhere first. The
        // blunter warning is kept for a year holding nothing at all; see
        // BackfillTest for both halves.
        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('Groceries')
            ->assertSee('412.55')
            ->assertDontSee('Please create a budget for this year')
            ->assertSee('nothing here to compare against');
    }

    public function test_a_budgeted_year_with_nothing_tracked_gets_a_start_hint_that_clears_itself(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);
        Budget::factory()->for($this->user)->create(['category_id' => $this->category->id, 'year' => 2026, 'amount' => 1200]);

        $this->get('/tracking/2026')->assertOk()
            ->assertSee('id="trackingStartHint"', false)
            ->assertSee('Type what each category came to in a month, or')
            ->assertSee('href="'.route('help.show', 'bringing-data-in').'"', false)
            ->assertDontSee('connect a bank')
            ->assertDontSee('has no budget yet');

        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 3, 'amount' => 0,
        ]);
        $this->get('/tracking/2026')->assertOk()->assertDontSee('id="trackingStartHint"', false);
    }

    public function test_the_start_hint_offers_a_bank_only_with_bank_sync_and_accounts_both_on(): void
    {
        Budget::factory()->for($this->user)->create(['category_id' => $this->category->id, 'year' => 2026, 'amount' => 1200]);
        config()->set('finuoso.bank_sync.enabled', true);

        $this->get('/tracking/2026')->assertOk()
            ->assertSee('<a href="'.route('accounts.index').'" class="alert-link">connect a bank</a>', false);

        $this->user->settings->forceFill(['accounts_enabled' => false])->save();
        $this->get('/tracking/2026')->assertOk()
            ->assertSee('id="trackingStartHint"', false)
            ->assertDontSee('connect a bank');
    }

    public function test_a_year_with_no_budget_shows_the_note_and_never_the_start_hint(): void
    {
        $this->get('/tracking/2026')->assertOk()
            ->assertSee('2026 has no budget yet.')
            ->assertDontSee('id="trackingStartHint"', false);
    }

    public function test_cell_upsert_creates_and_updates(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/4", ['amount' => 100.5])
            ->assertOk()->assertJson(['amount' => '100.50']);

        $this->putJson("/tracking/2026/{$this->category->id}/4", ['amount' => 200])
            ->assertOk()->assertJson(['amount' => '200.00']);

        $this->assertSame(1, TrackingEntry::count());
        $this->assertSame('200.00', TrackingEntry::first()->amount);
    }

    /**
     * Filling in last month is the answer to track-last-month, so the save has
     * to drop the cached guidance snapshot. It used to wait out the five-minute
     * TTL, and the dashboard said "Nothing is recorded for November 2026 yet"
     * after November was done.
     */
    public function test_saving_a_cell_clears_the_cached_guidance(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 13));
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $tracked = fn (): bool => app(GuidanceEvaluator::class)->for($this->user)
            ->contains(fn ($nudge) => $nudge->key === 'track-last-month');

        $this->assertTrue($tracked(), 'November is empty, so the nudge is cached');

        foreach ([$this->category, $rent] as $category) {
            // A new request each time: the evaluator's in-request memo must not
            // be what answers, or this would pass without the cache being read.
            $this->app->forgetInstance(GuidanceEvaluator::class);
            $this->putJson("/tracking/2026/{$category->id}/11", ['amount' => 100])->assertOk();
        }

        $this->app->forgetInstance(GuidanceEvaluator::class);
        $this->assertFalse($tracked(), 'the cached snapshot went with the save');
    }

    public function test_zero_persists_instead_of_deleting(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/5", ['amount' => 150])->assertOk();

        // Legacy bug: saving 0 silently deleted the row. Zero is a real value now.
        $this->putJson("/tracking/2026/{$this->category->id}/5", ['amount' => 0])
            ->assertOk()->assertJson(['amount' => '0.00']);

        $this->assertDatabaseHas('tracking_entries', [
            'category_id' => $this->category->id, 'month' => 5, 'amount' => 0,
        ]);
    }

    public function test_empty_amount_deletes_the_cell(): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 6, 'amount' => 75,
        ]);

        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => null])
            ->assertOk()->assertJson(['amount' => null]);

        $this->assertSame(0, TrackingEntry::count());
    }

    public function test_note_can_be_attached_to_a_cell_that_already_holds_an_amount(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => 75])->assertOk();

        $this->putJson("/tracking/2026/{$this->category->id}/6", ['note' => 'Estimated'])
            ->assertOk()->assertJson(['amount' => '75.00', 'note' => 'Estimated']);

        $this->assertDatabaseHas('tracking_entries', [
            'category_id' => $this->category->id, 'month' => 6, 'note' => 'Estimated',
        ]);
    }

    /** A note has nothing to attach to when the cell has never been tracked. */
    public function test_note_only_save_without_an_existing_amount_is_rejected(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['note' => 'Estimated'])
            ->assertStatus(422);

        $this->assertSame(0, TrackingEntry::count());
    }

    /** Clearing the amount deletes the row, note included — the tracking rule stands. */
    public function test_clearing_the_amount_deletes_its_note_too(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => 75])->assertOk();
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['note' => 'Estimated'])->assertOk();

        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => null])
            ->assertOk()->assertJson(['amount' => null, 'note' => null]);

        $this->assertSame(0, TrackingEntry::count());
    }

    /** The autosaving amount field never sends a note, and must not blank one out. */
    public function test_an_amount_only_save_does_not_clear_an_existing_note(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => 75])->assertOk();
        $this->putJson("/tracking/2026/{$this->category->id}/6", ['note' => 'Estimated'])->assertOk();

        $this->putJson("/tracking/2026/{$this->category->id}/6", ['amount' => 80])
            ->assertOk()->assertJson(['amount' => '80.00', 'note' => 'Estimated']);
    }

    public function test_invalid_month_and_foreign_category_rejected(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/13", ['amount' => 10])->assertNotFound();

        $other = Category::factory()->create(); // different user
        $this->putJson("/tracking/2026/{$other->id}/1", ['amount' => 10])->assertNotFound();
    }

    public function test_cells_are_tinted_when_a_month_runs_unfavorably_over_budget(): void
    {
        // 6000/yr = 500/mo: February is on plan, March is 40% over.
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 500]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 700]);

        $response = $this->get('/tracking/2026')->assertOk();

        // Matched on the rendered class attribute, not the bare name — the page's
        // own repaint script mentions both classes as string literals.
        $response->assertSee('currency-input budget-alert', false);
        $response->assertDontSee('currency-input budget-warn', false);
        $response->assertSee('Budget/mo: 500.00 · +40%', false);
        $response->assertSee('YTD: 1,200.00 of 1,500.00', false);
    }

    public function test_no_tint_without_a_budget(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 9999]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertDontSee('currency-input budget-', false);
    }

    public function test_cell_save_returns_the_whole_rows_recomputed_variance(): void
    {
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 500]);

        $response = $this->putJson("/tracking/2026/{$this->category->id}/2", ['amount' => 700])
            ->assertOk()
            ->assertJson(['amount' => '700.00']);

        $variance = $response->json('variance');

        $this->assertNull($variance[1], 'an on-plan month carries no state');
        $this->assertSame('alert', $variance[2]['level']);
        $this->assertStringContainsString('YTD: 1,200.00 of 1,000.00', $variance[2]['hint']);
        $this->assertNull($variance[12]);
    }

    public function test_clearing_a_cell_clears_its_variance(): void
    {
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 700]);

        $this->putJson("/tracking/2026/{$this->category->id}/2", ['amount' => null])
            ->assertOk()
            ->assertJson(['amount' => null, 'variance' => [2 => null]]);
    }

    public function test_worksheet_shows_the_prorated_monthly_target_next_to_category(): void
    {
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('Budget/mo')
            ->assertSee('500.00');
    }

    public function test_worksheet_shows_a_dash_for_categories_without_a_budget(): void
    {
        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSeeInOrder(['Groceries', '&mdash;'], false);
    }

    public function test_section_total_row_sums_stored_entries_only(): void
    {
        $other = Category::factory()->for($this->user)->create(['name' => 'Dining', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 100]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $other->id, 'year' => 2026, 'month' => 3, 'amount' => 50,
        ]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('Total')
            ->assertSee('150.00');
    }

    public function test_over_under_row_flags_an_expense_section_over_budget_in_red(): void
    {
        // 6000/yr = 500/mo target; March tracked at 700 is 200 over.
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 700]);

        $response = $this->get('/tracking/2026')->assertOk();

        $response->assertSee('Over/Under Budget');
        $response->assertSee('text-danger', false);
        $response->assertSee('200.00');
    }

    public function test_over_under_row_shows_a_dash_for_a_month_nobody_has_tracked_yet(): void
    {
        // Budgeted, but only March has an entry — the other eleven months are
        // "not tracked yet", not "zero spent", so they must not read as under budget.
        Budget::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'amount' => 6000]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 500]);

        $response = $this->get('/tracking/2026')->assertOk();

        // February (untracked) must render muted, not colored, despite the section
        // having a budget target.
        $html = $response->getContent();
        $rowStart = strpos($html, 'Over/Under Budget');
        $this->assertNotFalse($rowStart);
        $rowHtml = substr($html, $rowStart, 4000);
        // The January and February cells (before March's tracked entry) must be dashes.
        $this->assertMatchesRegularExpression(
            '/text-muted">\s*&mdash;/',
            $rowHtml,
        );
    }

    public function test_over_under_row_shows_a_dash_when_the_section_has_no_budget(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 700]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('Over/Under Budget')
            ->assertSee('text-muted', false);
    }

    // ----------------------------------------------------------------- group headings

    /**
     * The rows already arrive clustered by group (Category::ordered sorts by
     * group_name before sort_order), so this preference only adds the heading.
     */
    public function test_group_headings_render_when_the_preference_is_on(): void
    {
        Category::factory()->for($this->user)->create([
            'name' => 'Dining Out', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense,
        ]);

        $this->get('/tracking/2026')->assertOk()->assertSee('group-heading-label', false)->assertSee('Food');
    }

    public function test_group_headings_are_absent_when_the_preference_is_off(): void
    {
        Category::factory()->for($this->user)->create([
            'name' => 'Dining Out', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense,
        ]);

        $this->putJson('/settings/view-preference', ['key' => 'tracking.show_groups', 'value' => false])->assertOk();

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertDontSee('group-heading-label', false)
            // The categories themselves are untouched — this is a heading, not a filter.
            ->assertSee('Dining Out');
    }

    // ------------------------------------------------------------- single-month mode

    public function test_month_mode_renders_one_month_and_its_extra_columns(): void
    {
        $this->get('/tracking/2026?month=8')->assertOk()->assertSee('Sep'); // full year still shows every month

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();

        $this->get('/tracking/2026?month=8')
            ->assertOk()
            ->assertSee('August')
            ->assertSee('Aug')
            ->assertDontSee('>Sep<', false)
            ->assertDontSee('>Jan<', false)
            // The two columns the mode earns with the room it frees up.
            ->assertSee('Transactions')
            ->assertSee('vs Budget');
    }

    public function test_month_mode_counts_progress_over_every_category(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 8, 'amount' => 410,
        ]);

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();

        $this->get('/tracking/2026?month=8')->assertOk()->assertSee('1 of 2 entered');
    }

    /** An explicit 0 is an answer, so it counts as entered — the tracking rule. */
    public function test_month_mode_counts_an_explicit_zero_as_entered(): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 8, 'amount' => 0,
        ]);

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();

        $this->get('/tracking/2026?month=8')->assertOk()->assertSee('1 of 1 entered');
    }

    // -------------------------------------------------------------------- summary

    /**
     * Cash Remaining is in - out - transfers. Transfers are subtracted because
     * CashFlow::unfavorableWhenOver() is true for Expense alone, i.e. moving less
     * than planned into savings is the bad direction — a transfer is cash leaving
     * the month exactly as an expense is.
     */
    public function test_summary_totals_each_section_and_what_is_left(): void
    {
        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $transfer = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);

        foreach ([[$income, 5000], [$expense, 3000], [$transfer, 500]] as [$category, $amount]) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => 1, 'amount' => $amount,
            ]);
        }

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('Summary')
            ->assertSee('Cash Remaining')
            ->assertSee('$5,000.00')
            ->assertSee('$3,000.00')
            ->assertSee('$500.00')
            // 5000 - 3000 - 500
            ->assertSee('$1,500.00');
    }

    public function test_cash_remaining_is_red_when_negative(): void
    {
        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);

        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => 2026, 'month' => 1, 'amount' => 100,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $expense->id, 'year' => 2026, 'month' => 1, 'amount' => 900,
        ]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/text-danger[^>]*>\s*-?\$?800\.00|text-danger[^>]*>[^<]*<[^>]*>-\$800\.00/', $html);
        $this->assertStringContainsString('cash-remaining', $html);
    }

    /**
     * Nothing tracked anywhere in the month reads as "not answered yet", not "you
     * ended the month at zero" — the convention the Over/Under rows already follow.
     */
    public function test_cash_remaining_is_a_dash_for_an_untracked_month(): void
    {
        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertStringContainsString('cash-remaining', $html);
        $this->assertStringNotContainsString('$0.00', explode('cash-remaining', $html)[1] ?? '');
    }

    // ------------------------------------------------- client-recompute hooks

    /*
     * resources/js/tracking-totals.js repaints every aggregate row after each
     * autosave, reading which flow a row belongs to, which month a cell holds,
     * each section's target and its unfavorable direction straight off the DOM.
     * There is no JS test harness in this repo, so what these pin is the
     * *contract that module reads* — which is where a regression would come from.
     */

    public function test_aggregate_rows_carry_the_flow_the_client_recompute_reads(): void
    {
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        // The category rows the recompute sums, and the three rows it writes.
        $this->assertStringContainsString('class="tracking-row" data-flow="'.CashFlow::Expense->value.'"', $html);
        $this->assertStringContainsString('section-total" data-flow="'.CashFlow::Expense->value.'"', $html);
        $this->assertStringContainsString('over-under" data-flow="'.CashFlow::Expense->value.'"', $html);

        // One Summary row per flow, whether or not the section has categories.
        foreach ([CashFlow::Income, CashFlow::Expense, CashFlow::Transfer] as $flow) {
            $this->assertStringContainsString('class="summary-row" data-flow="'.$flow->value.'"', $html);
        }
        $this->assertSame(3, substr_count($html, 'class="summary-row"'));
        // Anchored on the row's own class rather than the bare word, which the
        // Cash Remaining Avg/mo cell's marker also contains.
        $this->assertSame(1, substr_count($html, 'class="fw-bold cash-remaining"'));
    }

    /**
     * The one test that fails if somebody hardcodes "Expense is the bad-when-over
     * one" in JS: CashFlow::unfavorableWhenOver() stays the single definition and
     * reaches the browser as an attribute.
     */
    public function test_over_under_row_renders_the_sections_unfavorable_direction(): void
    {
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Transfer]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        foreach ([CashFlow::Income, CashFlow::Expense, CashFlow::Transfer] as $flow) {
            $this->assertMatchesRegularExpression(
                '/over-under" data-flow="'.$flow->value.'"\s+data-monthly-budget="[^"]*"'.
                '\s+data-unfavorable-when-over="'.($flow->unfavorableWhenOver() ? '1' : '0').'"/',
                $html,
                "Over/Under row for {$flow->name} must carry its own unfavorable direction",
            );
        }
    }

    /** The section's summed target, not a per-category one. */
    public function test_over_under_row_carries_the_sections_monthly_budget(): void
    {
        $second = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($this->user)->for($this->category)->create(['year' => 2026, 'amount' => 6000]);
        Budget::factory()->for($this->user)->for($second)->create(['year' => 2026, 'amount' => 1200]);

        // (6000 + 1200) / 12
        $this->get('/tracking/2026')->assertOk()->assertSee('data-monthly-budget="600"', false);
    }

    public function test_aggregate_month_cells_are_addressable_by_month(): void
    {
        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        // Twelve addressable cells per aggregate row, and none on the Budget/mo
        // column, which is static and must never be repainted.
        $this->assertSame(12, substr_count($this->rowHtml($html, 'over-under'), 'data-month='));
        $this->assertSame(12, substr_count($this->rowHtml($html, 'section-total'), 'data-month='));
        $this->assertSame(12, substr_count($this->rowHtml($html, 'summary-row'), 'data-month='));
        $this->assertSame(12, substr_count($this->rowHtml($html, 'cash-remaining'), 'data-month='));

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();
        $html = $this->get('/tracking/2026?month=7')->assertOk()->getContent();

        // The same rows narrowed to one month — the Transactions and vs Budget
        // columns the mode adds carry no data-month either.
        $this->assertSame(1, substr_count($this->rowHtml($html, 'over-under'), 'data-month='));
        $this->assertSame(1, substr_count($this->rowHtml($html, 'cash-remaining'), 'data-month='));
        $this->assertStringNotContainsString('data-month="8"', $html);
    }

    /** The markup of one row, from its class to the closing tag. */
    private function rowHtml(string $html, string $class): string
    {
        $start = strpos($html, $class);
        $this->assertNotFalse($start, "no row with class {$class}");

        return substr($html, $start, strpos($html, '</tr>', $start) - $start);
    }

    /**
     * The Over/Under cells must keep `class` as their last attribute:
     * test_over_under_row_shows_a_dash_for_a_month_nobody_has_tracked_yet above
     * anchors on `text-muted">`, and adding an attribute after the class silently
     * breaks it. Named here so a reorder fails against a test that says why.
     */
    public function test_over_under_cells_keep_class_as_the_last_attribute(): void
    {
        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('<td data-month="2" class="text-end ', false);
    }

    public function test_tracking_delta_cells_carry_their_target_and_direction(): void
    {
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Budget::factory()->for($this->user)->for($this->category)->create(['year' => 2026, 'amount' => 6000]);

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();
        $html = $this->get('/tracking/2026?month=3')->assertOk()->getContent();

        // A budgeted category, its section's Total row and that section's Summary
        // row all carry 6000/12 — the JS reads the target off the cell rather
        // than being told it. Six rather than three because each of those rows
        // has an Avg/mo cell judged against the same target.
        $this->assertSame(6, substr_count($html, 'data-target="500"'));
        // An unbudgeted category, and the two sections with no budget at all,
        // render the same empty target — the component's two no-target cases.
        $this->assertStringContainsString('data-target=""', $html);

        $this->assertStringContainsString('data-unfavorable-when-over="1"', $html);
        $this->assertStringContainsString('data-unfavorable-when-over="0"', $html);
    }

    // ------------------------------------------------------------------- Avg/mo

    /**
     * The first Avg/mo cell on the page, which is the category row's — asserting
     * on one cell's whole markup rather than on substrings of the document keeps
     * the tint and the figure attached to each other.
     */
    private function firstAvgCell(string $html): string
    {
        preg_match('/<td data-tracking-avg.*?<\/td>/s', $html, $matches);

        return $matches[0] ?? '';
    }

    public function test_avg_per_month_divides_by_the_months_actually_tracked(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 100]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 200]);

        $cell = $this->firstAvgCell($this->get('/tracking/2026')->assertOk()->getContent());

        // $300 over the two months tracked, not over twelve — a category two
        // months in has two months of pace to report.
        $this->assertStringContainsString('$150.00', $cell);
    }

    public function test_avg_cells_carry_their_target_and_direction(): void
    {
        Budget::factory()->for($this->user)->for($this->category)->create(['year' => 2026, 'amount' => 1200]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        // One category row, its section's Total, and a Summary row per flow
        // whether or not that section has categories.
        $this->assertSame(5, substr_count($html, 'data-tracking-avg'));
        $this->assertSame(1, substr_count($html, 'data-cash-remaining-avg'));

        $cell = $this->firstAvgCell($html);
        $this->assertStringContainsString('data-target="100"', $cell);
        $this->assertStringContainsString(
            'data-unfavorable-when-over="'.(CashFlow::Expense->unfavorableWhenOver() ? '1' : '0').'"',
            $cell,
        );
    }

    public function test_avg_cell_tints_a_pace_the_unfavorable_side_of_its_budget(): void
    {
        Budget::factory()->for($this->user)->for($this->category)->create(['year' => 2026, 'amount' => 1200]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 150]);

        $cell = $this->firstAvgCell($this->get('/tracking/2026')->assertOk()->getContent());

        // $150 a month against a $100 plan, and over is the bad way for spending.
        $this->assertStringContainsString('$150.00', $cell);
        $this->assertStringContainsString('text-danger', $cell);
    }

    public function test_avg_cell_is_an_untinted_dash_when_nothing_is_tracked(): void
    {
        Budget::factory()->for($this->user)->for($this->category)->create(['year' => 2026, 'amount' => 1200]);

        $cell = $this->firstAvgCell($this->get('/tracking/2026')->assertOk()->getContent());

        // Untinted, unlike Over/Under's muted dash: a row with nothing tracked
        // has nothing to say rather than something neutral to say.
        $this->assertStringContainsString('&mdash;', $cell);
        $this->assertStringNotContainsString('text-danger', $cell);
        $this->assertStringNotContainsString('text-success', $cell);
        $this->assertStringNotContainsString('text-muted', $cell);
    }

    public function test_full_year_mode_ships_no_off_month_data(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 100]);

        // Every month the average covers is already on screen for the JS to read.
        $this->get('/tracking/2026')->assertOk()
            ->assertDontSee('data-off-months', false);
    }

    public function test_month_mode_ships_the_months_the_average_covers_but_hides(): void
    {
        foreach ([1 => 100, 2 => 200, 3 => 300] as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->for($this->category)
                ->create(['year' => 2026, 'month' => $month, 'amount' => $amount]);
        }

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();
        $html = $this->get('/tracking/2026?month=3')->assertOk()->getContent();

        // March is on screen, so it is not shipped; April onward has no entry, so
        // it is absent rather than zero — which is exactly the denominator the
        // average divides by.
        $this->assertStringContainsString('data-off-months="'.e('{"1":"100.00","2":"200.00"}').'"', $html);

        // And the figure itself still covers the whole year, not the month shown.
        $this->assertStringContainsString('$200.00', $this->firstAvgCell($html));
    }

    public function test_cash_remaining_avg_combines_the_three_section_paces(): void
    {
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => 2026, 'month' => 1, 'amount' => 1000,
        ]);
        TrackingEntry::factory()->for($this->user)->for($this->category)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 400]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();
        preg_match('/<td data-cash-remaining-avg.*?<\/td>/s', $html, $matches);

        $this->assertStringContainsString('$600.00', $matches[0]);
        $this->assertStringContainsString('text-success', $matches[0]);
    }

    // ------------------------------------------------------------------ credits

    public function test_a_cell_stores_a_credit(): void
    {
        $this->putJson("/tracking/2026/{$this->category->id}/4", ['amount' => -50])
            ->assertOk()
            ->assertJsonPath('amount', '-50.00');

        $this->assertDatabaseHas('tracking_entries', [
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 4, 'amount' => -50,
        ]);
    }

    public function test_a_cell_below_the_floor_is_rejected(): void
    {
        // The bound is symmetric, so the too-large guard works both ways round.
        $this->putJson("/tracking/2026/{$this->category->id}/4", ['amount' => -1000000000])
            ->assertStatus(422);
    }

    // --- The month actions strip ---

    /**
     * data-month-select is the opt-in the whole of single-month mode's
     * difference hangs on: with it absent the module binds nothing and the CSS
     * draws no pointer cursor, so a heading that could not mean anything is not
     * offered as a control.
     */
    public function test_month_headings_are_selectable_in_the_year_view(): void
    {
        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertStringContainsString('data-month-select', $html);
        $this->assertMatchesRegularExpression('/<th scope="col" data-month="3"[^>]*role="button"/', $html);
    }

    public function test_month_headings_are_inert_in_single_month_mode(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-month-select', $html);
        $this->assertDoesNotMatchRegularExpression('/<th scope="col" data-month="\\d+"[^>]*role="button"/', $html);
        // The strip is still there, and live: one month needs no selecting.
        $this->assertStringContainsString('data-tracking-months', $html);
        $this->assertStringNotContainsString('data-months-all', $html);
    }

    public function test_the_strip_starts_hidden_in_the_year_view(): void
    {
        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-tracking-months[^>]*hidden/', $html);
        $this->assertStringContainsString('data-months-all', $html);
    }

    /**
     * Fill is the backfill hub's ledger adoption scoped to a selection, so it
     * lives behind the same gate — and the modal must go with the button, or the
     * strip would name a dialog that was never rendered.
     */
    public function test_the_fill_action_and_its_modal_are_absent_with_accounts_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        $this->assertStringNotContainsString('fillMonthsModal', $html);
        $this->assertStringContainsString('clearMonthsModal', $html);
        // Fill from budget reads only the budget, so it stays, modal and all.
        $this->assertStringContainsString('data-months-open="#fillBudgetModal"', $html);
        $this->assertStringContainsString('id="fillBudgetModal"', $html);
    }

    /**
     * The server-rendered half of the credit tint. tracking-totals.js repaints
     * this class after every autosave and there is no JS harness in this repo, so
     * the markup contract is what pins the pair together.
     */
    public function test_a_credit_cell_is_tinted_and_a_positive_one_is_not(): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 1, 'amount' => -50,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 2, 'amount' => 125,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 3, 'amount' => 0,
        ]);

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        // Anchored on each input's value rather than on class ordering, so a
        // future reshuffle of the @class array cannot false-fail this.
        $this->assertMatchesRegularExpression('/class="[^"]*\bcredit\b[^"]*"[^>]*value="-50\.00"/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\bcredit\b[^"]*"[^>]*value="125\.00"/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\bcredit\b[^"]*"[^>]*value="0\.00"/', $html);
    }

    // ------------------------------------------------------------- which months count

    /**
     * An empty month, a gap, a month that is only $0, the month in progress and a
     * figure typed ahead, on one page, against the reports' own answer.
     */
    public function test_the_grid_marks_the_months_the_reports_leave_out(): void
    {
        $this->travelTo(Carbon::create(2026, 8, 9));
        foreach ([2 => 40, 5 => 0, 8 => 12, 11 => 99] as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $this->category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
            ]);
        }

        $html = $this->get('/tracking/2026')->assertOk()
            ->assertSee('data-uncounted="1 3 4 6 7 9 10 11 12"', false)
            ->getContent();

        $counted = app(BudgetSummaryService::class)->trackedMonths(2026);
        $this->assertSame([2, 5, 8], $counted);

        foreach (range(1, 12) as $month) {
            preg_match('/<th scope="col" data-month="'.$month.'"[^>]*>/', $html, $heading);
            $this->assertSame(! in_array($month, $counted, true), str_contains($heading[0], 'month-uncounted'), "month {$month}");
            $this->assertSame($month > 8, str_contains($heading[0], 'data-not-started'), "month {$month}");
        }

        $this->assertStringContainsString('title="Nothing entered for March, so the reports leave it out.', $html);
        $this->assertStringContainsString('title="November 2026 has not started, so the reports leave it out."', $html);
        $this->assertStringContainsString('title="August is still in progress and counts as a full month in averages."', $html);
        $this->assertSame(1, substr_count($html, 'month-note-open'), 'only the current month can be in progress');
    }

    public function test_single_month_mode_says_it_beside_the_month_name_and_shades_nothing(): void
    {
        $this->travelTo(Carbon::create(2026, 8, 9));
        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();

        $html = $this->get('/tracking/2026?month=7')->assertOk()
            ->assertDontSee('data-uncounted=', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-month-status'));
        $this->assertStringContainsString('class="month-nav-status month-uncounted"', $html);

        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 7, 'amount' => 0,
        ]);
        $this->get('/tracking/2026?month=7')->assertOk()->assertSee('class="month-nav-status"', false);
    }
}
