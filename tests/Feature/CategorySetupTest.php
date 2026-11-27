<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "start with a sample set" option of the Set up categories modal, offered
 * from the budget planner's and tracking worksheet's empty states.
 */
class CategorySetupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_sample_set_creates_every_configured_category(): void
    {
        $this->from('/budget')->post('/categories/sample')
            ->assertRedirect('/budget')
            ->assertSessionHas('status', 'Sample categories created.');

        $this->assertDatabaseCount('categories', count(config('finuoso.sample_categories')));

        // Spot-check one row end to end, enums included.
        $this->assertDatabaseHas('categories', [
            'user_id' => $this->user->id,
            'name' => 'Groceries',
            'group_name' => 'Food',
            'cash_flow' => CashFlow::Expense->value,
        ]);
    }

    public function test_sample_set_numbers_sort_order_within_each_group(): void
    {
        $this->from('/budget')->post('/categories/sample');

        // The set is curated — Rent/Mortgage belongs above Utilities — so the
        // authored order has to survive as sort_order rather than every row
        // tying at 0 and falling back to alphabetical.
        $housing = Category::forUser()->where('group_name', 'Housing & Utilities')
            ->orderBy('sort_order')->pluck('name')->all();

        $this->assertSame(
            ['Rent/Mortgage', 'Utilities', 'Internet & Phone', 'Home Maintenance'],
            $housing,
        );
        $this->assertSame([0, 1, 2, 3], Category::forUser()->where('group_name', 'Housing & Utilities')
            ->orderBy('sort_order')->pluck('sort_order')->all());

        // Numbering restarts per group, not per set.
        $this->assertSame(0, Category::forUser()->where('name', 'Groceries')->value('sort_order'));
    }

    public function test_sample_set_is_refused_when_any_category_exists(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->from('/budget')->post('/categories/sample')
            ->assertRedirect('/budget')
            ->assertSessionHas('status', 'You already have categories — nothing was added.');

        $this->assertDatabaseCount('categories', 1);
    }

    public function test_sample_set_returns_to_the_page_that_opened_it(): void
    {
        // The modal is shared by both empty states, so the redirect has to follow
        // the user rather than assume the planner.
        $this->get('/tracking')->assertOk();
        $this->post('/categories/sample')->assertRedirect('/tracking');
    }

    public function test_another_users_categories_do_not_block_the_sample_set(): void
    {
        Category::factory()->for(User::factory()->create())->create(['name' => 'Groceries']);

        $this->from('/budget')->post('/categories/sample')->assertRedirect('/budget');

        $this->assertSame(
            count(config('finuoso.sample_categories')),
            Category::forUser()->count(),
        );
    }

    public function test_sample_set_requires_authentication(): void
    {
        auth()->logout();

        $this->post('/categories/sample')->assertRedirect('/login');
        $this->assertDatabaseCount('categories', 0);
    }

    public function test_sample_category_names_are_unique(): void
    {
        // categories is unique on (user_id, name), so a duplicate anywhere in the
        // config list would blow up the install rather than fail validation.
        $names = collect(config('finuoso.sample_categories'))->pluck('name');

        $this->assertSame($names->count(), $names->unique()->count());
    }
}
