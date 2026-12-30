<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\CashFlowTerms;
use App\Enums\TrackingSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BackfillTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->year = (int) now()->year - 1;
    }

    // --- The hub ---

    public function test_the_hub_lists_the_configured_horizon_of_years(): void
    {
        config(['finuoso.backfill.horizon' => 3]);
        $this->category('Groceries');

        $response = $this->get(route('backfill.index'));

        $response->assertOk();
        foreach (range(1, 3) as $back) {
            $response->assertSee((string) (now()->year - $back));
        }
        $response->assertDontSee((string) (now()->year - 4));
    }

    public function test_an_untracked_year_says_nothing_recorded_not_no_categories(): void
    {
        // byYear() omits a year holding nothing, and the fallback has to carry the
        // real denominator — "No categories yet" against four categories is both
        // wrong and much more alarming than the truth.
        $this->category('Groceries');

        $response = $this->get(route('backfill.index'));

        $response->assertSee('Nothing recorded for '.$this->year);
        $response->assertDontSee('No categories yet');
    }

    public function test_the_hub_sends_a_user_with_no_categories_to_the_planner(): void
    {
        $response = $this->get(route('backfill.index'));

        $response->assertOk();
        $response->assertSee('Set up your categories first');
        $response->assertDontSee('Estimate</a>', false);
    }

    public function test_the_hub_offers_the_ledger_door_only_where_there_are_transactions(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -120]);

        $response = $this->get(route('backfill.index'));

        $response->assertSee('data-year="'.$this->year.'"', false);
        $response->assertDontSee('data-year="'.($this->year - 1).'"', false);
    }

    public function test_the_ledger_door_is_absent_with_accounts_turned_off(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -120]);
        $this->user->settings()->create(['accounts_enabled' => false]);

        // The button's markup, not its class — the class also appears in the
        // page's own script, which renders either way.
        $this->get(route('backfill.index'))->assertDontSee('data-year="'.$this->year.'"', false);
    }

    public function test_the_hub_omits_a_year_thats_already_sufficiently_tracked(): void
    {
        $food = $this->category('Groceries');
        $this->category('Rent');
        // One of two categories (50%) is fully entered for $this->year — right
        // at the sufficient_ratio threshold, which is inclusive.
        foreach (range(1, 12) as $month) {
            $this->entry($food, $this->year, $month, 100);
        }

        $response = $this->get(route('backfill.index'));

        $response->assertDontSee(route('backfill.estimate', $this->year), false);
        // The rest of the horizon, still untracked, stays offered.
        $response->assertSee(route('backfill.estimate', $this->year - 1), false);
    }

    public function test_the_hub_keeps_a_year_below_the_sufficient_ratio(): void
    {
        $food = $this->category('Groceries');
        $this->category('Rent');
        $this->category('Utilities');
        // 1 of 3 categories (33%) fully entered — below the 50% threshold.
        foreach (range(1, 12) as $month) {
            $this->entry($food, $this->year, $month, 100);
        }

        $this->get(route('backfill.index'))
            ->assertSee(route('backfill.estimate', $this->year), false);
    }

    // --- The estimate grid ---

    public function test_the_grid_seeds_a_row_from_a_tracked_year(): void
    {
        $category = $this->category('Groceries');
        foreach (range(1, 12) as $month) {
            $this->entry($category, $this->year + 1, $month, $month === 1 ? 500 : 0);
        }

        $response = $this->get(route('backfill.estimate', $this->year));

        $response->assertOk();
        $response->assertSee('value="500"', false);
        // What lets the browser convert the figure when the row's grain changes.
        $response->assertSee('data-estimate-seed="500"', false);
        $response->assertSee('came to');
    }

    public function test_a_single_december_is_not_an_annual_estimate_or_a_benchmark(): void
    {
        $pay = $this->category('Paycheck', CashFlow::Income);
        $target = $this->year - 2;
        $this->entry($pay, $target + 1, 12, 7451.50);
        $this->get(route('backfill.estimate', $target))->assertOk()
            ->assertDontSee('data-estimate-seed="7451.5"', false);
        $this->post(route('backfill.review', $target), [
            'rows' => [$pay->id => ['mode' => 'annual', 'amount' => '89418']],
        ])->assertOk()->assertDontSee('Higher than usual');

        foreach (range(1, 12) as $month) {
            $this->entry($pay, $target + 2, $month, 7451.50);
        }
        $this->get(route('backfill.estimate', $target))->assertOk()
            ->assertSee('data-estimate-seed="89418"', false);
    }

    public function test_a_fully_entered_row_defaults_to_skip_and_is_tagged(): void
    {
        $category = $this->category('Groceries');
        foreach (range(1, 12) as $month) {
            $this->entry($category, $this->year, $month, 100);
        }

        $response = $this->get(route('backfill.estimate', $this->year));

        $response->assertOk();
        $response->assertSee('Already recorded');
        $response->assertSee('Fully entered');
        $response->assertDontSee('Partially entered');
        // The mode select defaults to skip rather than re-estimating real data.
        $response->assertSee('<option value="skip" selected>Skip</option>', false);
        // The amount is now in the text above, not pre-filled into the box.
        $this->assertMatchesRegularExpression(
            '/name="rows\['.$category->id.'\]\[amount\]"\s+aria-label="Groceries amount"\s+value="">/',
            $response->getContent(),
        );
    }

    public function test_a_partially_entered_row_is_tagged_and_still_defaults_to_annual(): void
    {
        $category = $this->category('Groceries');
        $this->entry($category, $this->year, 3, 300);

        $response = $this->get(route('backfill.estimate', $this->year));

        $response->assertOk();
        $response->assertSee('Partially entered');
        $response->assertDontSee('Fully entered');
    }

    public function test_the_grid_404s_with_no_categories(): void
    {
        $this->get(route('backfill.estimate', $this->year))->assertNotFound();
    }

    public function test_going_back_from_the_review_returns_what_was_typed(): void
    {
        $category = $this->category('Groceries');

        $response = $this->post(route('backfill.edit', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '77']],
        ]);

        // The posted figure wins over the seed — Back must not re-derive the grid
        // and quietly discard the edits.
        $response->assertOk();
        $response->assertSee('value="77"', false);
    }

    // --- The review ---

    public function test_the_review_writes_nothing(): void
    {
        $category = $this->category('Groceries');

        $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ])->assertOk();

        $this->assertDatabaseCount('tracking_entries', 0);
    }

    public function test_the_review_flags_a_figure_far_from_the_other_years(): void
    {
        $category = $this->category('Dining Out');
        // Every other year runs $1,200; the user types $200.
        foreach (range(1, 12) as $month) {
            $this->entry($category, $this->year + 1, $month, 100);
        }

        $response = $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '200']],
        ]);

        $response->assertOk();
        $response->assertSee('Lower than usual');
        // Advisory only: the save is still there to press.
        $response->assertSee('Save '.$this->year);
    }

    public function test_the_review_names_the_coverage_shortfall(): void
    {
        $this->category('Groceries');
        $rent = $this->category('Rent');

        $response = $this->post(route('backfill.review', $this->year), [
            'rows' => [$rent->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        $response->assertSee('1 of 2');
        $response->assertSeeText('lower than the year really was');
    }

    public function test_skipping_only_expenses_says_the_savings_rate_will_be_too_high(): void
    {
        $this->category('Groceries');

        $this->reviewSkippingTheRest($this->category('Paycheck', CashFlow::Income))
            ->assertSeeText('With Cash Out categories missing, its savings rate will come out too high.')
            ->assertDontSeeText('too low');
    }

    public function test_skipping_only_income_says_the_savings_rate_will_be_too_low(): void
    {
        $this->category('Paycheck', CashFlow::Income);

        $this->reviewSkippingTheRest($this->category('Groceries'))
            ->assertSeeText('With Cash In categories missing, its savings rate will come out too low, or blank if no Cash In is recorded at all.')
            ->assertDontSeeText('too high');
    }

    public function test_skipping_both_says_the_savings_rate_could_go_either_way(): void
    {
        $this->category('Paycheck', CashFlow::Income);
        $this->category('Groceries');

        $this->reviewSkippingTheRest($this->category('Rent'))
            ->assertSeeText('With both Cash In and Cash Out categories missing, its savings rate could come out too high or too low.');
    }

    public function test_skipping_only_transfers_says_nothing_about_the_savings_rate(): void
    {
        $this->category('To savings', CashFlow::Transfer);

        $this->reviewSkippingTheRest($this->category('Groceries'))
            ->assertSeeText('lower than the year really was')
            ->assertDontSeeText('savings rate');
    }

    public function test_the_savings_rate_note_uses_the_readers_cash_flow_wording(): void
    {
        $this->user->settings()->updateOrCreate([], ['cash_flow_terms' => CashFlowTerms::IncomeExpense]);
        $this->category('Groceries');

        $this->reviewSkippingTheRest($this->category('Paycheck', CashFlow::Income))
            ->assertSeeText('With Expense categories missing, its savings rate will come out too high.');
    }

    public function test_the_review_prompts_before_overwriting_existing_figures(): void
    {
        $category = $this->category('Groceries');
        $this->entry($category, $this->year, 3, 999);

        $response = $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '100']],
        ]);

        $response->assertOk();
        $response->assertSee('name="overwrite_existing"', false);
        $response->assertSee('1 category');
    }

    public function test_the_review_has_no_overwrite_prompt_with_nothing_to_conflict(): void
    {
        $category = $this->category('Groceries');

        $response = $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        $response->assertOk();
        $response->assertDontSee('name="overwrite_existing"', false);
    }

    public function test_the_review_accepts_a_credit_year(): void
    {
        $category = $this->category('Groceries');

        // A seed is read off stored tracking, so a year holding a credit has to
        // be able to round-trip through the wizard rather than jamming on a floor.
        $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '-600']],
        ])->assertOk()->assertSessionHasNoErrors();
    }

    public function test_the_review_rejects_an_amount_below_the_floor(): void
    {
        $category = $this->category('Groceries');

        $this->post(route('backfill.review', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '-1000000000']],
        ])->assertSessionHasErrors('rows.'.$category->id.'.amount');
    }

    // --- The commit ---

    public function test_committing_writes_twelve_months_marked_as_estimated(): void
    {
        $category = $this->category('Groceries');

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ])->assertRedirect(route('tracking.index', ['year' => $this->year]));

        $entries = TrackingEntry::where('category_id', $category->id)->where('year', $this->year)->get();

        $this->assertCount(12, $entries);
        $this->assertSame(1200.0, round($entries->sum(fn ($e) => (float) $e->amount), 2));
        $this->assertTrue($entries->every(fn ($e) => $e->source === TrackingSource::Estimate));
    }

    public function test_a_skipped_row_leaves_a_stored_figure_alone(): void
    {
        $category = $this->category('Groceries');
        $this->entry($category, $this->year, 3, 999);

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'skip', 'amount' => '1200']],
        ]);

        // The merge, matching the tracking CSV rule: running the wizard can never
        // wipe a year.
        $this->assertDatabaseCount('tracking_entries', 1);
        $this->assertSame('999.00', TrackingEntry::first()->amount);
    }

    public function test_committing_without_confirming_leaves_an_existing_figure_alone(): void
    {
        $category = $this->category('Groceries');
        $this->entry($category, $this->year, 3, 999);

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '100']],
        ]);

        // March already had a figure and stays untouched by default.
        $march = TrackingEntry::where('category_id', $category->id)
            ->where('year', $this->year)->where('month', 3)->first();
        $this->assertSame('999.00', $march->amount);
        $this->assertSame(TrackingSource::Manual, $march->source);

        // The other, previously blank months are still filled in from the
        // estimate — only cells that already held something are protected.
        $april = TrackingEntry::where('category_id', $category->id)
            ->where('year', $this->year)->where('month', 4)->first();
        $this->assertSame('100.00', $april->amount);
        $this->assertSame(TrackingSource::Estimate, $april->source);
    }

    public function test_confirming_overwrite_replaces_an_existing_figure(): void
    {
        $category = $this->category('Groceries');
        $this->entry($category, $this->year, 3, 999);

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '100']],
            'overwrite_existing' => '1',
        ]);

        $march = TrackingEntry::where('category_id', $category->id)
            ->where('year', $this->year)->where('month', 3)->first();

        $this->assertSame('100.00', $march->amount);
        $this->assertSame(TrackingSource::Estimate, $march->source);
    }

    public function test_the_saved_message_counts_entries_and_months(): void
    {
        $rows = collect(range(1, 11))->mapWithKeys(
            fn (int $n) => [$this->category("Category {$n}")->id => ['mode' => 'monthly', 'amount' => '100']],
        )->all();

        $this->post(route('backfill.commit', $this->year), ['rows' => $rows])
            ->assertSessionHas('status', "Estimated 11 categories across {$this->year} (132 entries across 12 months filled in).");
    }

    public function test_the_saved_message_is_singular_for_one_entry_in_one_month(): void
    {
        $category = $this->category('Groceries');
        foreach (range(1, 11) as $month) {
            $this->entry($category, $this->year, $month, 100);
        }

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '100']],
        ])->assertSessionHas('status', "Estimated 1 category across {$this->year} (1 entry across 1 month filled in, 11 left as already recorded).");
    }

    public function test_the_saved_message_counts_several_entries_in_one_month(): void
    {
        $rows = [];
        foreach (['Groceries', 'Rent'] as $name) {
            $category = $this->category($name);
            foreach (range(1, 11) as $month) {
                $this->entry($category, $this->year, $month, 100);
            }
            $rows[$category->id] = ['mode' => 'monthly', 'amount' => '100'];
        }

        $this->post(route('backfill.commit', $this->year), ['rows' => $rows])
            ->assertSessionHas('status', "Estimated 2 categories across {$this->year} (2 entries across 1 month filled in, 22 left as already recorded).");
    }

    public function test_the_saved_message_names_no_months_when_nothing_was_filled_in(): void
    {
        $category = $this->category('Groceries');
        foreach (range(1, 12) as $month) {
            $this->entry($category, $this->year, $month, 100);
        }

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'monthly', 'amount' => '100']],
        ])->assertSessionHas('status', "Estimated 1 category across {$this->year} (0 entries filled in, 12 left as already recorded).");
    }

    public function test_a_category_belonging_to_someone_else_is_ignored(): void
    {
        $theirs = Category::factory()->for(User::factory())->create();

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$theirs->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        $this->assertDatabaseCount('tracking_entries', 0);
    }

    public function test_a_backfilled_year_joins_the_year_picker(): void
    {
        $category = $this->category('Groceries');

        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        // The year holds tracking and no budget. Left budget-derived, the picker
        // would never offer it and the backfill would be unreachable.
        $this->get(route('tracking.index'))->assertSee('>'.$this->year.'</a>', false);
    }

    public function test_a_backfilled_year_is_not_told_to_go_and_make_a_budget(): void
    {
        $category = $this->category('Groceries');
        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        $response = $this->get(route('tracking.index', $this->year));

        // A tracked year with no budget is an ordinary state now, so the "create a
        // budget first" warning must not greet someone who has just filled one in.
        $response->assertDontSee('Please create a budget for this year');
        $response->assertSee('nothing here to compare against');
    }

    public function test_an_empty_year_with_no_budget_still_says_so_plainly(): void
    {
        $this->category('Groceries');

        $this->get(route('tracking.index', $this->year))
            ->assertSee($this->year.' has no budget yet.');
    }

    public function test_typing_over_an_estimated_cell_promotes_it_to_manual(): void
    {
        $category = $this->category('Groceries');
        $this->post(route('backfill.commit', $this->year), [
            'rows' => [$category->id => ['mode' => 'annual', 'amount' => '1200']],
        ]);

        $this->putJson(route('tracking.cell', [$this->year, $category->id, 3]), ['amount' => 250])
            ->assertOk();

        $march = TrackingEntry::where('category_id', $category->id)
            ->where('year', $this->year)->where('month', 3)->first();

        $this->assertSame(TrackingSource::Manual, $march->source);
    }

    // --- Adopting the ledger ---

    public function test_adopting_fills_only_empty_cells(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -120]);
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-05-11', 'amount' => -80]);
        $this->entry($category, $this->year, 4, 999);

        $this->post(route('backfill.adopt', $this->year))
            ->assertRedirect(route('tracking.index', ['year' => $this->year]));

        $byMonth = TrackingEntry::where('year', $this->year)->get()->keyBy('month');

        // April was already answered and stays; May is filled from the ledger.
        $this->assertSame('999.00', $byMonth[4]->amount);
        $this->assertSame(TrackingSource::Manual, $byMonth[4]->source);
        $this->assertSame('80.00', $byMonth[5]->amount);
        $this->assertSame(TrackingSource::Ledger, $byMonth[5]->source);
    }

    public function test_the_impact_endpoint_separates_fillable_from_occupied(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -120]);
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-05-11', 'amount' => -80]);
        $this->entry($category, $this->year, 4, 999);

        $this->getJson(route('backfill.ledger.impact', $this->year))
            ->assertOk()
            ->assertJson(['year' => $this->year, 'cells' => 1, 'categories' => 1, 'occupied' => 1]);
    }

    /**
     * The month-scoped half, which is how the tracking worksheet's month actions
     * reach this endpoint. The scoping is applied before the only-empty-cells
     * filter and on the same line in both methods, so the preview and the write
     * cannot disagree about what a selection covers.
     */
    public function test_adopting_can_be_scoped_to_a_selection_of_months(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        foreach ([3, 4, 5] as $month) {
            Transaction::factory()->for($this->user)->for($account)->for($category)
                ->create(['date' => $this->year.'-0'.$month.'-11', 'amount' => -100 * $month]);
        }

        $this->post(route('backfill.adopt', $this->year), ['months' => [4, 5]])
            ->assertRedirect(route('tracking.index', ['year' => $this->year]));

        $months = TrackingEntry::where('year', $this->year)->pluck('amount', 'month');

        $this->assertSame([4, 5], $months->keys()->sort()->values()->all());
        $this->assertSame('400.00', $months[4]);
        $this->assertSame('500.00', $months[5]);
    }

    public function test_the_impact_endpoint_can_be_scoped_to_a_selection_of_months(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        foreach ([3, 4, 5] as $month) {
            Transaction::factory()->for($this->user)->for($account)->for($category)
                ->create(['date' => $this->year.'-0'.$month.'-11', 'amount' => -100 * $month]);
        }
        $this->entry($category, $this->year, 4, 999);

        // March is outside the selection and so is neither fillable nor
        // "occupied" — a scoped count that leaked it would let the confirm quote
        // eleven months nobody asked about.
        $this->getJson(route('backfill.ledger.impact', $this->year).'?months[]=4&months[]=5')
            ->assertOk()
            ->assertJson(['year' => $this->year, 'months' => [4, 5], 'cells' => 1, 'occupied' => 1]);
    }

    public function test_the_scoped_flash_names_the_months_rather_than_the_year(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -120]);

        $this->post(route('backfill.adopt', $this->year), ['months' => [4]])
            ->assertSessionHas('status', "Filled in 1 cell for April {$this->year} from your ledger.");
    }

    /**
     * Bank data for a month is better than a guess at it and fresher than an
     * earlier sum of itself, so Fill from ledger replaces an estimate and
     * refreshes its own stale figure. A figure the user typed is never touched.
     */
    public function test_filling_from_the_ledger_replaces_estimates_and_refreshes_its_own_figures(): void
    {
        $groceries = $this->category('Groceries');
        $dining = $this->category('Dining');
        $fuel = $this->category('Fuel');
        $account = Account::factory()->for($this->user)->create();

        foreach ([$groceries, $dining, $fuel] as $category) {
            Transaction::factory()->for($this->user)->for($account)->for($category)
                ->create(['date' => $this->year.'-04-11', 'amount' => -250]);
        }

        $estimate = $this->entry($groceries, $this->year, 4, 600);
        $estimate->update(['source' => TrackingSource::Estimate, 'note' => 'guessed in May']);
        // Summed from the ledger before a second $50 posted.
        $this->entry($dining, $this->year, 4, 200)->update(['source' => TrackingSource::Ledger]);
        $this->entry($fuel, $this->year, 4, 300);

        $this->getJson(route('backfill.ledger.impact', $this->year).'?months[]=4')
            ->assertOk()
            ->assertJson(['cells' => 0, 'estimates' => 1, 'refreshed' => 1, 'categories' => 2, 'occupied' => 1]);

        $this->post(route('backfill.adopt', $this->year), ['months' => [4]])
            ->assertSessionHas('status', "Updated 2 cells for April {$this->year} from your ledger, replacing 1 estimate and 1 earlier ledger figure.");

        $cells = TrackingEntry::where('year', $this->year)->where('month', 4)->get()->keyBy('category_id');

        $this->assertSame('250.00', $cells[$groceries->id]->amount);
        $this->assertSame(TrackingSource::Ledger, $cells[$groceries->id]->source);
        $this->assertSame('guessed in May', $cells[$groceries->id]->note);
        $this->assertSame('250.00', $cells[$dining->id]->amount);
        // Typed by the user: the worksheet stays the source of truth.
        $this->assertSame('300.00', $cells[$fuel->id]->amount);
        $this->assertSame(TrackingSource::Manual, $cells[$fuel->id]->source);
    }

    /**
     * A charge moved to another line leaves its old line with no ledger total.
     * Filling only the line it moved to would count the money on both.
     */
    public function test_a_ledger_figure_whose_transactions_moved_away_is_cleared(): void
    {
        $misc = $this->category('Misc');
        $gym = $this->category('Gym');
        $fuel = $this->category('Fuel');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($gym)
            ->create(['date' => $this->year.'-04-11', 'amount' => -50]);

        $this->entry($misc, $this->year, 4, 50)->update(['source' => TrackingSource::Ledger, 'note' => 'gym?']);
        $this->entry($misc, $this->year, 5, 50)->update(['source' => TrackingSource::Ledger]);
        $this->entry($fuel, $this->year, 4, 300);

        $this->getJson(route('backfill.ledger.impact', $this->year))
            ->assertOk()
            ->assertJson(['cells' => 1, 'cleared' => 1, 'notes' => 1, 'changes' => 2, 'categories' => 2, 'occupied' => 0]);

        $this->post(route('backfill.adopt', $this->year))->assertSessionHas('status',
            "Filled in 1 cell for {$this->year} from your ledger. Cleared 1 earlier ledger figure for {$this->year} that your ledger no longer has a total for.");

        $cells = TrackingEntry::where('year', $this->year)->get()
            ->mapWithKeys(fn (TrackingEntry $entry) => [$entry->category->name.' '.$entry->month => $entry->amount])->all();

        // May has no ledger total at all, which says nothing about its figure,
        // and Fuel was typed by the user.
        $this->assertEquals(['Gym 4' => '50.00', 'Misc 5' => '50.00', 'Fuel 4' => '300.00'], $cells);
    }

    public function test_clearing_a_moved_figure_stays_inside_the_chosen_months(): void
    {
        $misc = $this->category('Misc');
        $gym = $this->category('Gym');
        $account = Account::factory()->for($this->user)->create();
        foreach ([4, 5] as $month) {
            Transaction::factory()->for($this->user)->for($account)->for($gym)
                ->create(['date' => "{$this->year}-0{$month}-11", 'amount' => -50]);
            $this->entry($misc, $this->year, $month, 50)->update(['source' => TrackingSource::Ledger]);
        }

        $this->post(route('backfill.adopt', $this->year), ['months' => [4]]);

        $this->assertSame([5], TrackingEntry::where('category_id', $misc->id)->pluck('month')->all());
    }

    public function test_a_ledger_figure_that_still_matches_is_left_alone(): void
    {
        $category = $this->category('Groceries');
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($category)
            ->create(['date' => $this->year.'-04-11', 'amount' => -250]);
        $this->entry($category, $this->year, 4, 250)->update(['source' => TrackingSource::Ledger]);

        $this->getJson(route('backfill.ledger.impact', $this->year).'?months[]=4')
            ->assertOk()
            ->assertJson(['cells' => 0, 'estimates' => 0, 'refreshed' => 0, 'occupied' => 1]);
    }

    public function test_a_month_outside_the_calendar_is_rejected(): void
    {
        $this->post(route('backfill.adopt', $this->year), ['months' => [13]])
            ->assertSessionHasErrors('months.0');
    }

    public function test_adopting_404s_with_accounts_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);

        $this->post(route('backfill.adopt', $this->year))->assertNotFound();
        $this->getJson(route('backfill.ledger.impact', $this->year))->assertNotFound();
    }

    // --- Helpers ---

    /** The review page with only $answered given a figure and every other category on Skip. */
    private function reviewSkippingTheRest(Category $answered): TestResponse
    {
        return $this->post(route('backfill.review', $this->year), [
            'rows' => [$answered->id => ['mode' => 'annual', 'amount' => '1200']],
        ])->assertOk();
    }

    private function category(string $name, CashFlow $flow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create([
            'name' => $name,
            'cash_flow' => $flow,
            'group_name' => 'Everyday',
        ]);
    }

    private function entry(Category $category, int $year, int $month, float $amount): TrackingEntry
    {
        return TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => $year,
            'month' => $month,
            'amount' => $amount,
            'source' => TrackingSource::Manual,
        ]);
    }
}
