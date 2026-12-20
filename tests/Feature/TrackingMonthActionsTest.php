<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Support\YearParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Clearing whole months of the worksheet, and the confirm that quotes what it
 * would destroy; filling them from the budget; and copying one month onto
 * others.
 *
 * Its companion — filling a selection of months from the ledger — is the
 * backfill hub's own adoption scoped to those months, and is pinned in
 * BackfillTest beside the unscoped call it must not have changed.
 */
class TrackingMonthActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $category;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->year = (int) now()->year;
        $this->category = Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'cash_flow' => CashFlow::Expense,
        ]);
    }

    // --- The write ---

    public function test_clearing_removes_only_the_months_named(): void
    {
        foreach ([2, 3, 4] as $month) {
            $this->entry($month, 100 * $month);
        }

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3, 4]])
            ->assertRedirect(route('tracking.index', ['year' => $this->year]));

        $this->assertSame([2], TrackingEntry::forUser()->where('year', $this->year)
            ->pluck('month')->sort()->values()->all());
    }

    public function test_clearing_leaves_other_years_alone(): void
    {
        $this->entry(3, 100);
        $this->entry(3, 250, $this->year - 1);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]]);

        $this->assertSame(1, TrackingEntry::forUser()->count());
        $this->assertSame($this->year - 1, TrackingEntry::forUser()->first()->year);
    }

    public function test_clearing_leaves_another_users_figures_alone(): void
    {
        $other = User::factory()->create();
        $theirCategory = Category::factory()->for($other)->create(['cash_flow' => CashFlow::Expense]);
        TrackingEntry::query()->forceCreate([
            'user_id' => $other->id, 'category_id' => $theirCategory->id,
            'year' => $this->year, 'month' => 3, 'amount' => 500,
        ]);
        $this->entry(3, 100);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]]);

        $this->assertSame(1, TrackingEntry::query()->count());
        $this->assertSame($other->id, TrackingEntry::query()->first()->user_id);
    }

    /**
     * A note lives *on* the entry, so it goes with it — which is what clearing a
     * single cell's amount has always done. The confirm counts them separately
     * for that reason; see TrackingClearImpact.
     */
    public function test_a_note_goes_with_the_row_it_is_written_on(): void
    {
        $this->entry(3, 100)->update(['note' => 'Estimated — waiting on the statement']);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]]);

        $this->assertSame(0, TrackingEntry::forUser()->count());
    }

    /**
     * It deletes rather than storing zeros, and the difference is the whole
     * point of the action: no row means "not tracked yet", which is what makes
     * the ledger offer its ghost again. A zero would mean "nothing happened" and
     * suppress it.
     */
    public function test_clearing_restores_the_ledger_ghost(): void
    {
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($this->category)
            ->create(['date' => $this->year.'-03-10', 'amount' => -123.45]);
        $this->entry(3, 999);

        $this->get('/tracking/'.$this->year)->assertOk()->assertDontSee('class="ghost-accept"', false);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]]);

        $this->get('/tracking/'.$this->year)->assertOk()
            ->assertSee('class="ghost-accept"', false)
            ->assertSee('placeholder="123.45"', false);
    }

    public function test_the_flash_names_the_months(): void
    {
        $this->entry(3, 100);
        $this->entry(4, 200);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [4, 3]])
            ->assertSessionHas('status', 'Cleared 2 entries from March and April '.$this->year.'.');
    }

    public function test_clearing_a_month_that_holds_nothing_says_so(): void
    {
        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]])
            ->assertSessionHas('status', 'Nothing to clear — March held no figures.');
    }

    // --- The impact preview ---

    public function test_the_impact_counts_what_it_would_remove(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $this->entry(3, 100)->update(['note' => 'checked']);
        $this->entry(4, 200);
        TrackingEntry::query()->forceCreate([
            'user_id' => $this->user->id, 'category_id' => $other->id,
            'year' => $this->year, 'month' => 3, 'amount' => 50,
        ]);
        $this->entry(7, 999);

        $this->getJson(route('tracking.clear.impact', $this->year).'?months[]=3&months[]=4')
            ->assertOk()
            ->assertJson([
                'year' => $this->year,
                'months' => [3, 4],
                'entries' => 3,
                'categories' => 2,
                'notes' => 1,
                'ledger_cells' => 0,
            ]);
    }

    public function test_the_impact_counts_the_ghosts_that_would_come_back(): void
    {
        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->for($this->user)->for($account)->for($this->category)
            ->create(['date' => $this->year.'-03-10', 'amount' => -123.45]);
        Transaction::factory()->for($this->user)->for($account)->for($this->category)
            ->create(['date' => $this->year.'-09-10', 'amount' => -50]);
        $this->entry(3, 999);

        $this->getJson(route('tracking.clear.impact', $this->year).'?months[]=3')
            ->assertOk()
            ->assertJson(['entries' => 1, 'ledger_cells' => 1]);
    }

    /**
     * Withheld rather than zeroed with Accounts off: we did not measure it, so
     * the copy stays silent instead of claiming there is nothing to come back.
     */
    public function test_the_ghost_count_is_withheld_with_accounts_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->entry(3, 100);

        $this->getJson(route('tracking.clear.impact', $this->year).'?months[]=3')
            ->assertOk()
            ->assertJson(['entries' => 1, 'ledger_cells' => null]);
    }

    /** Clearing your own figures has nothing to do with the ledger. */
    public function test_clearing_still_works_with_accounts_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->entry(3, 100);

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]])
            ->assertRedirect(route('tracking.index', ['year' => $this->year]));

        $this->assertSame(0, TrackingEntry::forUser()->count());
    }

    // --- Fill from budget ---

    public function test_fill_from_budget_writes_each_months_share_into_empty_cells_only(): void
    {
        $this->budget($this->category, 1000);
        $this->entry(4, 250);

        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [3, 4, 12]])
            ->assertRedirect(route('tracking.index', ['year' => $this->year]))
            ->assertSessionHas('status', "Filled in 2 cells for March, April and December {$this->year} from your budget.");

        $cells = TrackingEntry::forUser()->where('year', $this->year)->orderBy('month')->get()->keyBy('month');
        $this->assertSame([3, 4, 12], $cells->keys()->all(), 'only the months named');
        // $1,000 spread flat with December carrying the remainder, as the
        // backfill wizard spreads an estimate, so twelve months sum to the budget.
        $this->assertSame('83.33', $cells[3]->amount);
        $this->assertSame('83.37', $cells[12]->amount);
        $this->assertSame(TrackingSource::Estimate, $cells[3]->source);
        // The cell the user filled in is left exactly as it was.
        $this->assertSame('250.00', $cells[4]->amount);
    }

    public function test_typing_over_a_budget_figure_makes_it_the_users_own(): void
    {
        $this->budget($this->category, 1200);
        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [3]]);

        $this->putJson(route('tracking.cell', [$this->year, $this->category->id, 3]), ['amount' => '140'])->assertOk();

        $entry = TrackingEntry::forUser()->where('month', 3)->sole();
        $this->assertSame('140.00', $entry->amount);
        $this->assertSame(TrackingSource::Manual, $entry->source);
    }

    public function test_the_budget_impact_is_the_write_counted_beforehand(): void
    {
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $unbudgeted = Category::factory()->for($this->user)->create(['name' => 'Gifts']);
        $this->budget($this->category, 1200);
        $this->budget($dining, 600);
        $this->budget($unbudgeted, 0);
        $this->entry(3, 90);

        $this->getJson(route('tracking.budget.impact', $this->year).'?months[]=2&months[]=3')
            ->assertOk()
            ->assertExactJson([
                'year' => $this->year, 'months' => [2, 3], 'cells' => 3, 'categories' => 2, 'occupied' => 1,
            ]);

        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [2, 3]]);

        // Three written beside the one already there; a $0 budget writes nothing.
        $this->assertSame(4, TrackingEntry::forUser()->count());
        $this->assertSame(0, TrackingEntry::forUser()->where('category_id', $unbudgeted->id)->count());
    }

    public function test_fill_from_budget_reads_only_this_users_budget_for_this_year(): void
    {
        $this->budget($this->category, 1200, $this->year - 1);
        $other = User::factory()->create();
        Budget::query()->forceCreate([
            'user_id' => $other->id, 'year' => $this->year, 'amount' => 1200,
            'category_id' => Category::factory()->for($other)->create()->id,
        ]);

        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [3]])
            ->assertSessionHas('status', "Nothing to fill — every March {$this->year} cell with a budget already has a figure.");

        $this->assertSame(0, TrackingEntry::query()->count());
    }

    /**
     * Filling last month from the budget answers track-last-month as surely as
     * typing it in does, so it drops the cached guidance snapshot the same way
     * upsertCell() does (the guidance cache rule's fifth exception).
     */
    public function test_filling_from_the_budget_clears_the_cached_guidance(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 13));
        $this->budget($this->category, 1200, 2026);
        $tracked = fn (): bool => app(GuidanceEvaluator::class)->for($this->user)
            ->contains(fn ($nudge) => $nudge->key === 'track-last-month');

        $this->assertTrue($tracked(), 'November is empty, so the nudge is cached');

        // A new request: the evaluator's in-request memo must not be what answers.
        $this->app->forgetInstance(GuidanceEvaluator::class);
        $this->post(route('tracking.months.fill-budget', 2026), ['months' => [11]])->assertRedirect();

        $this->app->forgetInstance(GuidanceEvaluator::class);
        $this->assertFalse($tracked(), 'the cached snapshot went with the fill');
    }

    /** It reads only the budget, so it has nothing to do with the ledger either. */
    public function test_fill_from_budget_works_with_accounts_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->budget($this->category, 1200);

        $this->getJson(route('tracking.budget.impact', $this->year).'?months[]=3')->assertOk()->assertJson(['cells' => 1]);
        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [3]]);

        $this->assertSame('100.00', TrackingEntry::forUser()->sole()->amount);
    }

    public function test_fill_from_budget_takes_the_month_actions_guards(): void
    {
        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => []])
            ->assertSessionHasErrors('months');
        $this->post(route('tracking.months.fill-budget', $this->year), ['months' => [13]])
            ->assertSessionHasErrors('months.0');
        $this->post('/tracking/'.(YearParam::max() + 1).'/months/fill-from-budget', ['months' => [3]])
            ->assertNotFound();
        $this->getJson('/tracking/'.(YearParam::MIN - 1).'/budget-impact?months[]=3')
            ->assertNotFound();
    }

    // --- Copy a month ---

    public function test_copying_a_month_fills_empty_cells_and_replaces_figures_as_estimates(): void
    {
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $this->entry(2, 400);
        $this->cell($dining, 2, 0);
        $this->entry(3, 380)->update(['note' => 'Costco run']);
        $this->entry(4, 400);

        $this->post(route('tracking.months.copy', $this->year), ['from' => 2, 'months' => [3, 4, 5]])
            ->assertRedirect(route('tracking.index', ['year' => $this->year]))
            ->assertSessionHas('status', "Copied February onto March, April and May {$this->year}: "
                .'4 cells filled in, 1 figure replaced, marked as estimates.');

        $groceries = TrackingEntry::forUser()->where('category_id', $this->category->id)->get()->keyBy('month');
        $this->assertSame('400.00', $groceries[3]->amount);
        $this->assertSame(TrackingSource::Estimate, $groceries[3]->source);
        $this->assertSame('Costco run', $groceries[3]->note, 'a replaced cell keeps its note');
        // Already equal: neither replaced nor re-marked.
        $this->assertNotSame(TrackingSource::Estimate, $groceries[4]->source);
        $this->assertSame('400.00', $groceries[5]->amount);
        // An explicit 0 is a stored figure, so it copies.
        $this->assertSame(['0.00', '0.00', '0.00'], TrackingEntry::forUser()->where('category_id', $dining->id)
            ->where('month', '>', 2)->orderBy('month')->pluck('amount')->all());
    }

    public function test_the_copy_impact_is_the_write_counted_beforehand(): void
    {
        $empty = Category::factory()->for($this->user)->create(['name' => 'Gifts']);
        $this->entry(1, 100);
        $this->cell($empty, 3, 25);
        $this->entry(3, 90);

        $this->getJson(route('tracking.copy.impact', $this->year).'?from=1&months[]=2&months[]=3')
            ->assertOk()
            ->assertExactJson([
                'year' => $this->year, 'from' => 1, 'months' => [2, 3],
                'source' => 1, 'cells' => 1, 'replaced' => 1, 'categories' => 1,
            ]);

        $this->post(route('tracking.months.copy', $this->year), ['from' => 1, 'months' => [2, 3]]);

        // A line with nothing in the source month is left alone, never cleared.
        $this->assertSame('25.00', TrackingEntry::forUser()->where('category_id', $empty->id)->sole()->amount);
    }

    public function test_the_source_month_is_never_its_own_target(): void
    {
        $this->entry(2, 400);

        $this->post(route('tracking.months.copy', $this->year), ['from' => 2, 'months' => [2]])
            ->assertSessionHasErrors('months');
        $this->getJson(route('tracking.copy.impact', $this->year).'?from=2&months[]=2&months[]=3')
            ->assertOk()->assertJson(['months' => [3], 'cells' => 1]);
    }

    public function test_copying_reads_only_this_users_month_in_this_year(): void
    {
        $this->entry(2, 400, $this->year - 1);
        $other = User::factory()->create();
        TrackingEntry::query()->forceCreate([
            'user_id' => $other->id, 'year' => $this->year, 'month' => 2, 'amount' => 50,
            'category_id' => Category::factory()->for($other)->create()->id,
        ]);

        $this->post(route('tracking.months.copy', $this->year), ['from' => 2, 'months' => [3]])
            ->assertSessionHas('status', "Nothing to copy — March {$this->year} already matches February.");

        $this->assertSame(0, TrackingEntry::forUser()->where('year', $this->year)->count());
    }

    /** The same reason as filling from the budget: guidance reads these figures. */
    public function test_copying_clears_the_cached_guidance(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 13));
        $this->entry(10, 400, 2026);
        $tracked = fn (): bool => app(GuidanceEvaluator::class)->for($this->user)
            ->contains(fn ($nudge) => $nudge->key === 'track-last-month');

        $this->assertTrue($tracked(), 'November is empty, so the nudge is cached');

        $this->app->forgetInstance(GuidanceEvaluator::class);
        $this->post(route('tracking.months.copy', 2026), ['from' => 10, 'months' => [11]])->assertRedirect();

        $this->app->forgetInstance(GuidanceEvaluator::class);
        $this->assertFalse($tracked(), 'the cached snapshot went with the copy');
    }

    public function test_copy_takes_the_month_actions_guards(): void
    {
        $this->post(route('tracking.months.copy', $this->year), ['months' => [3]])
            ->assertSessionHasErrors('from');
        $this->post(route('tracking.months.copy', $this->year), ['from' => 13, 'months' => [3]])
            ->assertSessionHasErrors('from');
        $this->post('/tracking/'.(YearParam::max() + 1).'/months/copy', ['from' => 1, 'months' => [3]])
            ->assertNotFound();
    }

    public function test_the_copy_button_waits_for_a_month_with_figures(): void
    {
        $this->get(route('tracking.index', $this->year))->assertOk()->assertDontSee('copyMonthModal');

        $this->entry(2, 400);

        $this->get(route('tracking.index', $this->year))->assertOk()
            ->assertSee('data-months-open="#copyMonthModal"', false)
            ->assertSee('<option value="2">February '.$this->year.'</option>', false);
    }

    // --- Guards ---

    public function test_a_month_outside_the_calendar_is_rejected(): void
    {
        $this->delete(route('tracking.months.clear', $this->year), ['months' => [0]])
            ->assertSessionHasErrors('months.0');
        $this->delete(route('tracking.months.clear', $this->year), ['months' => [13]])
            ->assertSessionHasErrors('months.0');
    }

    public function test_an_empty_selection_is_rejected(): void
    {
        $this->delete(route('tracking.months.clear', $this->year), ['months' => []])
            ->assertSessionHasErrors('months');
        $this->delete(route('tracking.months.clear', $this->year))
            ->assertSessionHasErrors('months');
    }

    /**
     * Neither clamped nor resolved, exactly as upsertCell is not: a write made
     * from the worksheet must not move the year every page opens on.
     */
    public function test_a_year_outside_the_range_404s(): void
    {
        $this->delete('/tracking/'.(YearParam::MIN - 1).'/months', ['months' => [3]])
            ->assertNotFound();
        $this->getJson('/tracking/'.(YearParam::max() + 1).'/clear-impact?months[]=3')
            ->assertNotFound();
    }

    public function test_clearing_does_not_move_the_remembered_year(): void
    {
        $this->get('/tracking/'.($this->year - 2))->assertOk();

        $this->delete(route('tracking.months.clear', $this->year), ['months' => [3]]);

        $this->get('/tracking')->assertOk()->assertViewHas('year', $this->year - 2);
    }

    // --- Helpers ---

    private function budget(Category $category, float $amount, ?int $year = null): Budget
    {
        return Budget::query()->forceCreate([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'year' => $year ?? $this->year,
            'amount' => $amount,
        ]);
    }

    private function cell(Category $category, int $month, float $amount): TrackingEntry
    {
        return TrackingEntry::query()->forceCreate([
            'user_id' => $this->user->id, 'category_id' => $category->id,
            'year' => $this->year, 'month' => $month, 'amount' => $amount,
        ]);
    }

    private function entry(int $month, float $amount, ?int $year = null): TrackingEntry
    {
        return TrackingEntry::query()->forceCreate([
            'user_id' => $this->user->id,
            'category_id' => $this->category->id,
            'year' => $year ?? $this->year,
            'month' => $month,
            'amount' => $amount,
        ]);
    }
}
