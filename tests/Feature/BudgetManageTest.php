<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * /budget/manage — the only place a budget year is created or deleted.
 * See the Manage Budgets rule in docs/budget-planner-rules.md.
 */
class BudgetManageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function budget(int $year, int $amount, string $flow = 'expense'): Budget
    {
        $factory = Category::factory()->for($this->user);
        $category = match ($flow) {
            'income' => $factory->income()->create(),
            'transfer' => $factory->transfer()->create(),
            default => $factory->create(),
        };

        return Budget::factory()->for($this->user)->create([
            'category_id' => $category->id,
            'year' => $year,
            'amount' => $amount,
        ]);
    }

    public function test_it_lists_every_budget_year_with_its_headline_figures(): void
    {
        $this->budget(2026, 60000, 'income');
        $this->budget(2026, 45000);
        $this->budget(2026, 4000, 'transfer');
        $this->budget(2024, 100);

        $this->get('/budget/manage')
            ->assertOk()
            ->assertSeeInOrder(['2026', '2024'])   // newest first
            ->assertSee('$60,000.00')
            ->assertSee('$45,000.00')
            ->assertSee('$4,000.00')
            // 60000 − 45000 − 4000: transfers leave the budget as an expense does.
            ->assertSee('$11,000.00')
            ->assertSee('Budget Remaining');
    }

    /**
     * "Tracking worksheet entries", not "tracked months" — these are
     * category-months and the count runs past twelve, which against an annual
     * budget reads as a bug.
     */
    public function test_a_year_names_the_tracking_it_carries(): void
    {
        $budget = $this->budget(2026, 1200);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $budget->category_id, 'year' => 2026, 'month' => 3,
        ]);

        $this->get('/budget/manage')
            ->assertOk()
            ->assertSee('1 tracking worksheet entry')
            ->assertDontSee('tracked month');
    }

    /** No card should be able to claim a color for a year holding nothing. */
    public function test_a_year_budgeted_at_zero_reads_as_an_em_dash(): void
    {
        $this->budget(2026, 0);

        $this->get('/budget/manage')
            ->assertOk()
            ->assertSee('text-muted', false)
            ->assertDontSee('text-warning-emphasis', false);
    }

    /**
     * The other half of that year: a $0 row is not a budgeted category, so the
     * card must not count it. "Nothing budgeted yet" rather than a bare "0
     * categories budgeted", the convention the em dash above already follows.
     */
    public function test_a_year_of_zero_rows_counts_no_budgeted_categories(): void
    {
        $this->budget(2026, 0);
        $this->budget(2026, 0, 'income');

        $this->get('/budget/manage')
            ->assertOk()
            ->assertSee('2026')                     // still a budget year, still listed
            ->assertSee('Nothing budgeted yet')
            ->assertDontSee('0 categories budgeted');
    }

    /** Only the funded ones are counted; the $0 row is still in the year. */
    public function test_the_budgeted_count_ignores_zero_rows(): void
    {
        $this->budget(2026, 1200);
        $this->budget(2026, 2400, 'income');
        $this->budget(2026, 0, 'transfer');

        $this->get('/budget/manage')
            ->assertOk()
            ->assertSee('2 categories budgeted')
            ->assertDontSee('3 categories budgeted');
    }

    /**
     * The delete confirmation counts *rows*, deliberately unlike the card above
     * it: a $0 placeholder and any note on it are destroyed too, so the figure
     * that speaks for a delete has to name what actually goes.
     */
    public function test_the_deletion_impact_counts_zero_rows_the_card_does_not(): void
    {
        $this->budget(2026, 1200);
        $this->budget(2026, 0, 'income');

        $this->getJson('/budget/2026/deletion-impact')
            ->assertOk()
            ->assertJson(['budget_entries' => 2]);

        $this->get('/budget/manage')->assertOk()->assertSee('1 category budgeted');
    }

    public function test_it_offers_a_starting_point_with_no_budgets_at_all(): void
    {
        $this->get('/budget/manage')
            ->assertOk()
            ->assertSee('No budgets yet')
            ->assertSee('Add Budget');
    }

    /** The manage screen is reachable from all three pages that share the nav. */
    public function test_the_year_picker_links_to_the_manage_screen(): void
    {
        Category::factory()->for($this->user)->create();

        foreach (['/budget', '/tracking', '/reports/budget'] as $page) {
            $this->get($page)->assertOk()->assertSee('Manage Budgets');
        }
    }

    // --- Add ---

    public function test_it_creates_a_blank_year(): void
    {
        Category::factory()->for($this->user)->count(3)->create();

        $this->postJson('/budget/2027', ['option' => 'blank'])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame(3, Budget::where('year', 2027)->count());
    }

    public function test_it_copies_a_chosen_year(): void
    {
        $budget = $this->budget(2025, 1234);

        $this->postJson('/budget/2027', ['option' => 'copy_year', 'source_year' => 2025])
            ->assertOk();

        $this->assertSame(
            '1234.00',
            Budget::where('year', 2027)->where('category_id', $budget->category_id)->value('amount'),
        );
    }

    public function test_it_refuses_a_year_that_already_has_a_budget(): void
    {
        $this->budget(2026, 500);

        $this->postJson('/budget/2026', ['option' => 'blank'])
            ->assertStatus(422)
            ->assertJson(['error' => 'Budget already exists for 2026']);
    }

    public function test_it_refuses_a_year_outside_the_allowed_range(): void
    {
        $this->postJson('/budget/'.(now()->year + 5), ['option' => 'blank'])->assertNotFound();
    }

    // --- Delete ---

    /**
     * The load-bearing assertion. purgeYear() removes budgets and, by the DB
     * cascade, their items; tracking_entries has no foreign key to either and
     * survives — the same scope Reset Budget has always had.
     */
    public function test_delete_removes_budgets_and_items_but_leaves_tracking(): void
    {
        $budget = $this->budget(2024, 900);
        BudgetItem::factory()->for($budget)->count(2)->create();
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $budget->category_id, 'year' => 2024, 'month' => 5,
        ]);
        $keep = $this->budget(2026, 100);

        $this->deleteJson('/budget/2024')->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseMissing('budgets', ['id' => $budget->id]);
        $this->assertSame(0, BudgetItem::where('budget_id', $budget->id)->count());
        $this->assertSame(1, TrackingEntry::where('year', 2024)->count());
        $this->assertDatabaseHas('budgets', ['id' => $keep->id]);
    }

    public function test_delete_404s_on_a_year_with_no_budget(): void
    {
        $this->deleteJson('/budget/2024')->assertNotFound();
    }

    public function test_delete_does_not_reach_another_users_year(): void
    {
        $other = User::factory()->create();
        $category = Category::factory()->for($other)->create();
        Budget::factory()->for($other)->create(['category_id' => $category->id, 'year' => 2024]);

        $this->deleteJson('/budget/2024')->assertNotFound();
        $this->assertSame(1, Budget::where('year', 2024)->count());
    }

    // --- Deletion impact ---

    public function test_the_impact_endpoint_counts_what_goes_and_what_stays(): void
    {
        $budget = $this->budget(2024, 900);
        BudgetItem::factory()->for($budget)->count(3)->create();
        $this->budget(2024, 100);
        TrackingEntry::factory()->for($this->user)->count(2)->sequence(
            ['month' => 1], ['month' => 2],
        )->create(['category_id' => $budget->category_id, 'year' => 2024]);

        $this->getJson('/budget/2024/deletion-impact')
            ->assertOk()
            ->assertJson([
                'year' => 2024,
                'budget_entries' => 2,
                'itemized' => 1,
                'items' => 3,
                'tracked_months' => 2,
            ]);
    }

    public function test_the_impact_endpoint_ignores_another_users_rows(): void
    {
        $other = User::factory()->create();
        $category = Category::factory()->for($other)->create();
        Budget::factory()->for($other)->create(['category_id' => $category->id, 'year' => 2024]);

        $this->getJson('/budget/2024/deletion-impact')
            ->assertOk()
            ->assertJson(['budget_entries' => 0, 'tracked_months' => 0]);
    }
}
