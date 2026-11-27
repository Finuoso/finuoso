<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryGroupRenameTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function category(string $name, string $group, CashFlow $cashFlow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create([
            'name' => $name,
            'group_name' => $group,
            'cash_flow' => $cashFlow,
        ]);
    }

    public function test_rename_updates_every_category_in_that_group_and_cash_flow(): void
    {
        $groceries = $this->category('Groceries', 'Food');
        $dining = $this->category('Dining', 'Food');
        $rent = $this->category('Rent', 'Housing');
        $sideFood = $this->category('Farmers Market Sales', 'Food', CashFlow::Income);

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'Groceries & Dining',
        ])->assertOk()->assertJson(['success' => true, 'group_name' => 'Groceries & Dining']);

        $this->assertDatabaseHas('categories', ['id' => $groceries->id, 'group_name' => 'Groceries & Dining']);
        $this->assertDatabaseHas('categories', ['id' => $dining->id, 'group_name' => 'Groceries & Dining']);
        $this->assertDatabaseHas('categories', ['id' => $rent->id, 'group_name' => 'Housing']);
        // Same group name, different section: untouched.
        $this->assertDatabaseHas('categories', ['id' => $sideFood->id, 'group_name' => 'Food']);
    }

    public function test_rename_keeps_sort_order(): void
    {
        $first = $this->category('Groceries', 'Food');
        $second = $this->category('Dining', 'Food');
        $first->update(['sort_order' => 0]);
        $second->update(['sort_order' => 1]);

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'Meals',
        ])->assertOk();

        $this->assertDatabaseHas('categories', ['id' => $first->id, 'group_name' => 'Meals', 'sort_order' => 0]);
        $this->assertDatabaseHas('categories', ['id' => $second->id, 'group_name' => 'Meals', 'sort_order' => 1]);
    }

    public function test_rename_is_rejected_when_the_section_already_has_that_group(): void
    {
        $groceries = $this->category('Groceries', 'Food');
        $this->category('Rent', 'Housing');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'Housing',
        ])->assertStatus(422)->assertJsonValidationErrors('new_name');

        $this->assertDatabaseHas('categories', ['id' => $groceries->id, 'group_name' => 'Food']);
    }

    public function test_a_same_named_group_in_another_section_is_not_a_collision(): void
    {
        $groceries = $this->category('Groceries', 'Food');
        $this->category('Salary', 'Housing', CashFlow::Income);

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'Housing',
        ])->assertOk();

        $this->assertDatabaseHas('categories', ['id' => $groceries->id, 'group_name' => 'Housing']);
    }

    // Guards the strcasecmp() short-circuit: MySQL's case-insensitive collation
    // would otherwise match the group against itself and reject this outright.
    public function test_a_case_only_rename_is_allowed(): void
    {
        $groceries = $this->category('Groceries', 'Food');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'food',
        ])->assertOk()->assertJson(['group_name' => 'food']);

        $this->assertDatabaseHas('categories', ['id' => $groceries->id, 'group_name' => 'food']);
    }

    public function test_renaming_an_unknown_group_is_rejected(): void
    {
        $this->category('Groceries', 'Food');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Nonexistent',
            'new_name' => 'Whatever',
        ])->assertStatus(422)->assertJsonValidationErrors('group_name');
    }

    public function test_the_new_name_is_validated(): void
    {
        $this->category('Groceries', 'Food');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
        ])->assertStatus(422)->assertJsonValidationErrors('new_name');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => str_repeat('a', 41),
        ])->assertStatus(422)->assertJsonValidationErrors('new_name');

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => '   ',
        ])->assertStatus(422)->assertJsonValidationErrors('new_name');
    }

    public function test_another_users_group_is_not_renamed(): void
    {
        $mine = $this->category('Groceries', 'Food');
        $theirs = Category::factory()->for(User::factory())->create([
            'name' => 'Their Groceries',
            'group_name' => 'Food',
            'cash_flow' => CashFlow::Expense,
        ]);

        $this->putJson('/categories/group', [
            'cash_flow' => CashFlow::Expense->value,
            'group_name' => 'Food',
            'new_name' => 'Meals',
        ])->assertOk();

        $this->assertDatabaseHas('categories', ['id' => $mine->id, 'group_name' => 'Meals']);
        $this->assertDatabaseHas('categories', ['id' => $theirs->id, 'group_name' => 'Food']);
    }
}
