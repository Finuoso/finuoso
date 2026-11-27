<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryAliasTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_repoints_an_alias_to_a_different_category(): void
    {
        $user = $this->signIn();
        $original = Category::factory()->for($user)->create();
        $target = Category::factory()->for($user)->create();
        $alias = CategoryAlias::remember('Some Grocery Store', $original->id, $user->id);

        $response = $this->put(route('category-aliases.update', $alias), [
            'category_id' => $target->id,
        ]);

        $response->assertRedirect(route('settings.import-mappings'));
        $response->assertSessionHas('status', 'Updated the category for "Some Grocery Store".');
        $this->assertSame($target->id, $alias->fresh()->category_id);
    }

    public function test_update_is_scoped_to_the_owning_user(): void
    {
        $owner = User::factory()->create();
        $category = Category::factory()->for($owner)->create();
        $alias = CategoryAlias::remember('Some Grocery Store', $category->id, $owner->id);

        $other = $this->signIn();
        $otherCategory = Category::factory()->for($other)->create();

        $response = $this->put(route('category-aliases.update', $alias), [
            'category_id' => $otherCategory->id,
        ]);

        $response->assertNotFound();
        $this->assertSame($category->id, $alias->fresh()->category_id);
    }

    public function test_update_rejects_a_category_belonging_to_another_user(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        $alias = CategoryAlias::remember('Some Grocery Store', $category->id, $user->id);

        $other = User::factory()->create();
        $foreignCategory = Category::factory()->for($other)->create();

        $response = $this->put(route('category-aliases.update', $alias), [
            'category_id' => $foreignCategory->id,
        ]);

        $response->assertSessionHasErrors('category_id');
        $this->assertSame($category->id, $alias->fresh()->category_id);
    }
}
