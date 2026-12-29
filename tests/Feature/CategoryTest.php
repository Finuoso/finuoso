<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_index_lists_categories_with_labels(): void
    {
        Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense, 'show_as' => 1,
        ]);

        $this->get('/categories')
            ->assertOk()
            ->assertSee('Groceries')
            ->assertSee('Food')
            // The cash-flow cell speaks the user's chosen vocabulary; this is the default.
            ->assertSee('Cash Out')
            ->assertSee('Variable');
    }

    public function test_store_creates_category(): void
    {
        $response = $this->postJson('/categories', [
            'name' => 'Paycheck', 'group_name' => 'Income', 'cash_flow' => 0, 'show_as' => 0,
        ])->assertCreated()->assertJson(['success' => true])
            ->assertJsonStructure(['id', 'cash_flow', 'group_name', 'category_row_html', 'group_header_html']);

        // The planner inserts this markup live, so it has to carry the inline
        // amount cell the rest of the grid is wired up with.
        $this->assertStringContainsString(
            'currency-input budget-amount', $response->json('category_row_html'),
        );

        $this->assertDatabaseHas('categories', [
            'name' => 'Paycheck', 'user_id' => $this->user->id, 'cash_flow' => 0, 'sort_order' => 0,
        ]);
    }

    public function test_store_assigns_sequential_sort_order_within_a_group(): void
    {
        $this->postJson('/categories', [
            'name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => 1, 'show_as' => 1,
        ])->assertCreated();
        $this->postJson('/categories', [
            'name' => 'Dining Out', 'group_name' => 'Food', 'cash_flow' => 1, 'show_as' => 1,
        ])->assertCreated();

        $this->assertDatabaseHas('categories', ['name' => 'Groceries', 'sort_order' => 0]);
        $this->assertDatabaseHas('categories', ['name' => 'Dining Out', 'sort_order' => 1]);
    }

    /**
     * The message matters as much as the rejection: apiFetch now carries the
     * validation bag back and applyFormErrors paints it onto the field, so this
     * text is what the user actually reads inside the still-open modal.
     */
    public function test_store_rejects_duplicate_name(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->postJson('/categories', [
            'name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => 1, 'show_as' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'This name already exists.']);
    }

    public function test_update_rejects_a_name_another_category_already_uses(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $other = Category::factory()->for($this->user)->create(['name' => 'Dining Out']);

        $this->putJson("/categories/{$other->id}", [
            'name' => 'Groceries', 'group_name' => 'Food', 'show_as' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'This name already exists.']);
    }

    public function test_update_edits_by_id_and_cannot_change_cash_flow(): void
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'cash_flow' => CashFlow::Expense, 'show_as' => 1,
        ]);

        $this->putJson("/categories/{$category->id}", [
            'name' => 'Food Shopping', 'group_name' => 'Food', 'show_as' => 2, 'cash_flow' => 0,
        ])->assertOk()->assertJsonStructure(['group_name', 'group_header_html']);

        $category->refresh();
        $this->assertSame('Food Shopping', $category->name);
        $this->assertSame(2, $category->show_as->value);
        $this->assertSame(CashFlow::Expense, $category->cash_flow, 'cash_flow must be immutable');
    }

    /**
     * The planner's edit modal sends the box as "0" or "1" (a hidden 0 ahead
     * of the box); any other form leaves it out, and leaving it out changes
     * nothing.
     */
    public function test_update_marks_a_line_irregular_and_back(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Home Insurance', 'show_as' => 0]);
        $fields = ['name' => 'Home Insurance', 'group_name' => 'Home', 'show_as' => 0];

        $this->putJson("/categories/{$category->id}", $fields + ['irregular' => '1'])->assertOk();
        $this->assertTrue($category->refresh()->irregular);

        $this->putJson("/categories/{$category->id}", $fields)->assertOk();
        $this->assertTrue($category->refresh()->irregular);

        $this->putJson("/categories/{$category->id}", $fields + ['irregular' => '0'])->assertOk();
        $this->assertFalse($category->refresh()->irregular);

        $this->putJson("/categories/{$category->id}", $fields + ['irregular' => 'sometimes'])
            ->assertJsonValidationErrors('irregular');
    }

    public function test_update_allows_keeping_own_name(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'show_as' => 1]);

        $this->putJson("/categories/{$category->id}", [
            'name' => 'Groceries', 'group_name' => 'Food', 'show_as' => 1,
        ])->assertOk();
    }
}
