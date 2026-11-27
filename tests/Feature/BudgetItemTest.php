<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetItemTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->category = Category::factory()->for($this->user)->create(['group_name' => 'Utilities']);
    }

    public function test_adding_items_creates_budget_and_rolls_up(): void
    {
        $this->postJson("/budget/2026/categories/{$this->category->id}/items", [
            'name' => 'Electric', 'amount' => 150,
        ])->assertCreated()->assertJsonPath('amount_raw', '150.00')->assertJsonPath('itemized', true);

        $this->postJson("/budget/2026/categories/{$this->category->id}/items", [
            'name' => 'Water', 'amount' => 60.50,
        ])->assertCreated()->assertJsonPath('amount_raw', '210.50');

        $budget = Budget::where('category_id', $this->category->id)->where('year', 2026)->firstOrFail();
        $this->assertSame('210.50', $budget->amount);
        $this->assertSame(2, $budget->items()->count());
    }

    public function test_updating_item_resyncs_parent_amount(): void
    {
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'amount' => 0,
        ]);
        $item = BudgetItem::factory()->create(['budget_id' => $budget->id, 'amount' => 100]);
        $budget->syncAmountFromItems();

        $this->putJson("/budget-items/{$item->id}", ['name' => $item->name, 'amount' => 250])
            ->assertOk()->assertJsonPath('amount_raw', '250.00');

        $this->assertSame('250.00', $budget->refresh()->amount);
    }

    public function test_deleting_last_item_keeps_rollup_value_and_unlocks(): void
    {
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'amount' => 0,
        ]);
        $item = BudgetItem::factory()->create(['budget_id' => $budget->id, 'amount' => 300]);
        $budget->syncAmountFromItems();

        $this->deleteJson("/budget-items/{$item->id}")
            ->assertOk()
            ->assertJsonPath('itemized', false)
            ->assertJsonPath('amount_raw', '300.00');

        // Direct editing works again once no items remain
        $this->putJson("/budget/2026/categories/{$this->category->id}", ['amount' => 400])->assertOk();
        $this->assertSame('400.00', $budget->refresh()->amount);
    }

    /**
     * The itemize popup's draft row commits on the name alone, so the amount has
     * to be optional — the user types it into a row that already exists.
     */
    public function test_item_can_be_created_without_an_amount(): void
    {
        $this->postJson("/budget/2026/categories/{$this->category->id}/items", ['name' => 'Electric'])
            ->assertCreated()
            ->assertJsonPath('itemized', true)
            ->assertJsonPath('amount_raw', '0.00')
            ->assertJsonPath('items.0.amount', '0.00');

        $item = BudgetItem::firstOrFail();
        $this->putJson("/budget-items/{$item->id}", ['name' => 'Electric', 'amount' => 150])
            ->assertOk()->assertJsonPath('amount_raw', '150.00');
    }

    public function test_remove_itemization_drops_every_item_and_keeps_the_rollup(): void
    {
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'amount' => 0,
        ]);
        BudgetItem::factory()->create(['budget_id' => $budget->id, 'amount' => 120]);
        BudgetItem::factory()->create(['budget_id' => $budget->id, 'amount' => 45]);
        $budget->syncAmountFromItems();

        $this->deleteJson("/budget/2026/categories/{$this->category->id}/items")
            ->assertOk()
            ->assertJsonPath('itemized', false)
            ->assertJsonPath('items', [])
            ->assertJsonPath('amount_raw', '165.00');

        $this->assertSame(0, BudgetItem::count());
        $this->assertSame('165.00', $budget->refresh()->amount);

        // The entry is directly editable again
        $this->putJson("/budget/2026/categories/{$this->category->id}", ['amount' => 400])->assertOk();
    }

    public function test_remove_itemization_is_scoped_to_the_owner_and_a_valid_year(): void
    {
        $foreign = Category::factory()->create();

        $this->deleteJson("/budget/2026/categories/{$foreign->id}/items")->assertNotFound();
        $this->deleteJson("/budget/1800/categories/{$this->category->id}/items")->assertNotFound();
        // Nothing to un-itemize: the category has no budget entry for the year
        $this->deleteJson("/budget/2026/categories/{$this->category->id}/items")->assertNotFound();
    }

    public function test_direct_amount_edit_blocked_while_itemized(): void
    {
        $this->postJson("/budget/2026/categories/{$this->category->id}/items", [
            'name' => 'Electric', 'amount' => 150,
        ])->assertCreated();

        $this->putJson("/budget/2026/categories/{$this->category->id}", ['amount' => 999])
            ->assertStatus(422);

        $this->assertSame('150.00', Budget::where('category_id', $this->category->id)->value('amount'));
    }

    public function test_year_copy_includes_items(): void
    {
        $budget = Budget::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2024, 'amount' => 0,
        ]);
        BudgetItem::factory()->create(['budget_id' => $budget->id, 'name' => 'Electric', 'amount' => 120]);
        BudgetItem::factory()->create(['budget_id' => $budget->id, 'name' => 'Water', 'amount' => 45]);
        $budget->syncAmountFromItems();

        $this->postJson('/budget/2026', ['option' => 'copy_latest'])->assertOk();

        $copy = Budget::where('year', 2026)->where('category_id', $this->category->id)->firstOrFail();
        $this->assertSame('165.00', $copy->amount);
        $this->assertSame(['Electric', 'Water'], $copy->items->pluck('name')->all());
    }

    public function test_foreign_users_items_are_not_accessible(): void
    {
        $foreign = BudgetItem::factory()->create();

        $this->putJson("/budget-items/{$foreign->id}", ['name' => 'x', 'amount' => 1])->assertNotFound();
        $this->deleteJson("/budget-items/{$foreign->id}")->assertNotFound();
    }
}
