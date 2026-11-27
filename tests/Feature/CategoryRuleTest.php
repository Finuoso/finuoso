<?php

namespace Tests\Feature;

use App\Enums\RuleMatchField;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_creates_a_rule_appended_to_the_end(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        CategoryRule::factory()->for($user)->for($category)->create(['sort_order' => 0]);

        $response = $this->post(route('category-rules.store'), [
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee->value,
            'category_id' => $category->id,
        ]);

        $response->assertRedirect(route('settings.import-mappings'));
        $this->assertDatabaseHas('category_rules', [
            'user_id' => $user->id,
            'pattern' => 'AMAZON',
            'match_field' => 'payee',
            'sort_order' => 1,
        ]);
    }

    public function test_update_edits_the_pattern_in_place(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        $rule = CategoryRule::factory()->for($user)->for($category)->create(['pattern' => 'AMAZN']);

        $response = $this->put(route('category-rules.update', $rule), [
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Either->value,
            'category_id' => $category->id,
        ]);

        $response->assertRedirect(route('settings.import-mappings'));
        $this->assertSame('AMAZON', $rule->fresh()->pattern);
        $this->assertSame(RuleMatchField::Either, $rule->fresh()->match_field);
    }

    public function test_update_is_scoped_to_the_owning_user(): void
    {
        $owner = User::factory()->create();
        $category = Category::factory()->for($owner)->create();
        $rule = CategoryRule::factory()->for($owner)->for($category)->create(['pattern' => 'AMAZN']);

        $this->signIn();

        $response = $this->put(route('category-rules.update', $rule), [
            'pattern' => 'HACKED',
            'match_field' => RuleMatchField::Payee->value,
            'category_id' => $category->id,
        ]);

        $response->assertNotFound();
        $this->assertSame('AMAZN', $rule->fresh()->pattern);
    }

    public function test_destroy_removes_the_rule(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        $rule = CategoryRule::factory()->for($user)->for($category)->create();

        $response = $this->delete(route('category-rules.destroy', $rule));

        $response->assertRedirect(route('settings.import-mappings'));
        $this->assertModelMissing($rule);
    }

    public function test_destroy_is_scoped_to_the_owning_user(): void
    {
        $owner = User::factory()->create();
        $category = Category::factory()->for($owner)->create();
        $rule = CategoryRule::factory()->for($owner)->for($category)->create();

        $this->signIn();

        $response = $this->delete(route('category-rules.destroy', $rule));

        $response->assertNotFound();
        $this->assertModelExists($rule);
    }

    public function test_order_reassigns_sort_order_to_match_the_posted_sequence(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        $first = CategoryRule::factory()->for($user)->for($category)->create(['sort_order' => 0]);
        $second = CategoryRule::factory()->for($user)->for($category)->create(['sort_order' => 1]);

        $response = $this->putJson(route('category-rules.order'), [
            'ids' => [$second->id, $first->id],
        ]);

        $response->assertOk();
        $this->assertSame(0, $second->fresh()->sort_order);
        $this->assertSame(1, $first->fresh()->sort_order);
    }

    public function test_order_rejects_a_stale_id_list(): void
    {
        $user = $this->signIn();
        $category = Category::factory()->for($user)->create();
        $first = CategoryRule::factory()->for($user)->for($category)->create(['sort_order' => 0]);
        CategoryRule::factory()->for($user)->for($category)->create(['sort_order' => 1]);

        $response = $this->putJson(route('category-rules.order'), [
            'ids' => [$first->id],
        ]);

        $response->assertUnprocessable();
    }
}
