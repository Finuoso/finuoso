<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Support\YearParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Clearing whole months of the worksheet, and the confirm that quotes what it
 * would destroy.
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
