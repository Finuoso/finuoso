<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_reorder_and_regroup_within_one_cash_flow_persists(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent', 'group_name' => 'Housing', 'cash_flow' => CashFlow::Expense]);

        $this->putJson('/categories/order', [
            'cash_flow' => CashFlow::Expense->value,
            'groups' => [
                ['group_name' => 'Housing', 'category_ids' => [$rent->id, $dining->id]],
                ['group_name' => 'Food', 'category_ids' => [$groceries->id]],
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('categories', ['id' => $dining->id, 'group_name' => 'Housing', 'sort_order' => 1]);
        $this->assertDatabaseHas('categories', ['id' => $rent->id, 'group_name' => 'Housing', 'sort_order' => 0]);
        $this->assertDatabaseHas('categories', ['id' => $groceries->id, 'group_name' => 'Food', 'sort_order' => 0]);
    }

    public function test_rejects_incomplete_id_set(): void
    {
        $a = Category::factory()->for($this->user)->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        Category::factory()->for($this->user)->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);

        $this->putJson('/categories/order', [
            'cash_flow' => CashFlow::Expense->value,
            'groups' => [['group_name' => 'Food', 'category_ids' => [$a->id]]],
        ])->assertUnprocessable();
    }

    public function test_rejects_id_from_a_different_cash_flow(): void
    {
        $expense = Category::factory()->for($this->user)->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $income = Category::factory()->for($this->user)->income()->create();

        $this->putJson('/categories/order', [
            'cash_flow' => CashFlow::Expense->value,
            'groups' => [['group_name' => 'Food', 'category_ids' => [$expense->id, $income->id]]],
        ])->assertUnprocessable();
    }

    public function test_rejects_another_users_category(): void
    {
        $mine = Category::factory()->for($this->user)->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $theirs = Category::factory()->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);

        $this->putJson('/categories/order', [
            'cash_flow' => CashFlow::Expense->value,
            'groups' => [['group_name' => 'Food', 'category_ids' => [$mine->id, $theirs->id]]],
        ])->assertUnprocessable();
    }

    public function test_rejects_duplicate_ids_across_groups(): void
    {
        $a = Category::factory()->for($this->user)->create(['group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);

        $this->putJson('/categories/order', [
            'cash_flow' => CashFlow::Expense->value,
            'groups' => [
                ['group_name' => 'Food', 'category_ids' => [$a->id]],
                ['group_name' => 'Housing', 'category_ids' => [$a->id]],
            ],
        ])->assertUnprocessable();
    }
}
