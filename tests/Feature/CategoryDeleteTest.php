<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\DashboardWidget;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransactionSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deleting a category from the planner's Edit Category modal: what it costs
 * (the impact endpoint) and what it does (destroy, with an optional replacement
 * that takes over the ledger transactions).
 */
class CategoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function categoryWithEverything(): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food']);

        foreach ([2025, 2026] as $year) {
            $budget = Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => $year, 'amount' => 1200,
            ]);
            BudgetItem::factory()->create(['budget_id' => $budget->id]);
        }

        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => 100,
            ]);
        }

        $account = Account::factory()->for($this->user)->create();
        Transaction::factory()->count(4)->for($this->user)->create([
            'account_id' => $account->id, 'category_id' => $category->id,
        ]);

        CategoryAlias::remember('SAFEWAY #123', $category->id, $this->user->id);

        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id],
        ]);

        Bill::factory()->for($this->user)->create(['category_id' => $category->id]);

        return $category;
    }

    public function test_deletion_impact_reports_every_count(): void
    {
        $category = $this->categoryWithEverything();

        $this->getJson("/categories/{$category->id}/deletion-impact")
            ->assertOk()
            ->assertJson([
                'category' => ['id' => $category->id, 'name' => 'Groceries'],
                'budget_years' => 2,
                'tracked_months' => 3,
                'transactions' => 4,
                'aliases' => 1,
                'widgets' => 1,
                'bills' => 1,
            ]);
    }

    public function test_deletion_impact_offers_only_same_cash_flow_replacements(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $sameFlow = Category::factory()->for($this->user)->create(['name' => 'Dining Out']);
        Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);
        Category::factory()->for(User::factory()->create())->create(['name' => 'Someone Elses']);

        $response = $this->getJson("/categories/{$category->id}/deletion-impact")->assertOk();

        $ids = array_column($response->json('replacements'), 'id');

        // Same cash flow only, never the subject itself, never another user's.
        $this->assertSame([$sameFlow->id], $ids);
    }

    public function test_deletion_impact_404s_for_another_users_category(): void
    {
        $theirs = Category::factory()->for(User::factory()->create())->create();

        $this->getJson("/categories/{$theirs->id}/deletion-impact")->assertNotFound();
    }

    public function test_delete_removes_budgets_items_and_tracking_entries(): void
    {
        $category = $this->categoryWithEverything();
        $itemId = BudgetItem::query()->value('id');

        $this->deleteJson("/categories/{$category->id}")->assertOk()->assertJson(['deleted' => true]);

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
        $this->assertDatabaseMissing('budgets', ['category_id' => $category->id]);
        // budget_items go through a second cascade, budgets -> items.
        $this->assertDatabaseMissing('budget_items', ['id' => $itemId]);
        $this->assertDatabaseMissing('tracking_entries', ['category_id' => $category->id]);
    }

    public function test_delete_without_a_replacement_uncategorizes_transactions_and_drops_aliases(): void
    {
        $category = $this->categoryWithEverything();

        $this->deleteJson("/categories/{$category->id}")
            ->assertOk()
            ->assertJson(['reassigned_transactions' => 0, 'replacement_category_id' => null]);

        $this->assertSame(4, Transaction::forUser()->whereNull('category_id')->count());
        $this->assertSame(0, CategoryAlias::forUser()->count());
        // The spotlight keeps its row and renders its "no longer exists" card.
        $this->assertSame(1, DashboardWidget::forUser()->where('type', 'category-spotlight')->count());
    }

    public function test_delete_with_a_replacement_moves_transactions_aliases_and_widget(): void
    {
        $category = $this->categoryWithEverything();
        $replacement = Category::factory()->for($this->user)->create(['name' => 'Dining Out']);

        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $replacement->id])
            ->assertOk()
            ->assertJson([
                'reassigned_transactions' => 4,
                'replacement_category_id' => $replacement->id,
            ]);

        $this->assertSame(4, Transaction::forUser()->where('category_id', $replacement->id)->count());
        $this->assertSame(1, CategoryAlias::forUser()->where('category_id', $replacement->id)->count());
        $this->assertSame(
            $replacement->id,
            DashboardWidget::forUser()->where('type', 'category-spotlight')->first()->setting('category_id'),
        );
        $this->assertSame($replacement->id, Bill::forUser()->sole()->category_id);
    }

    public function test_a_bill_outlives_its_category(): void
    {
        $category = $this->categoryWithEverything();

        $this->deleteJson("/categories/{$category->id}")->assertOk();

        $this->assertNull(Bill::forUser()->sole()->category_id);
    }

    /** A split's own lines hold its categories, so they move and are counted as the plain rows are. */
    public function test_a_replacement_takes_over_split_lines_too(): void
    {
        $category = $this->categoryWithEverything();
        $other = Category::factory()->for($this->user)->create(['name' => 'Household']);
        $replacement = Category::factory()->for($this->user)->create(['name' => 'Dining Out']);
        $parent = Transaction::factory()->for($this->user)->for(Account::factory()->for($this->user))
            ->create(['date' => '2026-03-10', 'amount' => -100, 'category_id' => null]);
        // Two lines on the one transaction, which is still one transaction.
        $moved = TransactionSplit::factory()->count(2)->for($parent)->create(['category_id' => $category->id, 'amount' => 30]);
        $kept = TransactionSplit::factory()->for($parent)->create(['category_id' => $other->id, 'amount' => 40]);

        $this->getJson("/categories/{$category->id}/deletion-impact")->assertOk()->assertJson(['transactions' => 5]);
        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $replacement->id])
            ->assertOk()->assertJson(['reassigned_transactions' => 5]);

        $this->assertSame([$replacement->id, $replacement->id], $moved->map(fn ($line) => $line->fresh()->category_id)->all());
        $this->assertSame($other->id, $kept->fresh()->category_id);
        $this->assertSame('60.00', app(TransactionSummaryService::class)->cellBreakdown($replacement, 2026, 3)['total']);
    }

    public function test_delete_rejects_a_replacement_from_a_different_cash_flow(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $income = Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);

        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $income->id])
            ->assertJsonValidationErrors('replacement_category_id');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_delete_rejects_the_category_itself_as_a_replacement(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $category->id])
            ->assertJsonValidationErrors('replacement_category_id');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_delete_rejects_another_users_category_as_a_replacement(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $theirs = Category::factory()->for(User::factory()->create())->create();

        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $theirs->id])
            ->assertJsonValidationErrors('replacement_category_id');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('categories', ['id' => $theirs->id]);
    }

    public function test_delete_404s_for_another_users_category(): void
    {
        $theirs = Category::factory()->for(User::factory()->create())->create();

        $this->deleteJson("/categories/{$theirs->id}")->assertNotFound();

        $this->assertDatabaseHas('categories', ['id' => $theirs->id]);
    }

    public function test_delete_reports_categories_remaining_zero_for_the_last_category(): void
    {
        $category = Category::factory()->for($this->user)->create();

        // The value the planner reloads on: with none left, its empty state and
        // setup modal were never rendered.
        $this->deleteJson("/categories/{$category->id}")
            ->assertOk()
            ->assertJson(['categories_remaining' => 0]);
    }

    public function test_a_failed_delete_leaves_every_attached_record_alone(): void
    {
        $category = $this->categoryWithEverything();
        $income = Category::factory()->for($this->user)->income()->create();

        $this->deleteJson("/categories/{$category->id}", ['replacement_category_id' => $income->id])
            ->assertJsonValidationErrors('replacement_category_id');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertSame(2, Budget::forUser()->where('category_id', $category->id)->count());
        $this->assertSame(3, TrackingEntry::forUser()->where('category_id', $category->id)->count());
        $this->assertSame(4, Transaction::forUser()->where('category_id', $category->id)->count());
        $this->assertSame(1, CategoryAlias::forUser()->where('category_id', $category->id)->count());
    }
}
