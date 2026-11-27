<?php

namespace Tests\Unit;

use App\Enums\RuleMatchField;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\User;
use App\Support\CategoryRuleMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryRuleMatcherTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    private function matcherFor(CategoryRule ...$rules): CategoryRuleMatcher
    {
        return new CategoryRuleMatcher(collect($rules));
    }

    public function test_matches_a_pattern_in_the_payee(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'AMAZON', 'match_field' => RuleMatchField::Payee,
        ]);

        $result = $this->matcherFor($rule)->resolve('AMAZON.COM*A1B2C3', null);

        $this->assertSame($category->id, $result?->id);
    }

    public function test_a_payee_only_rule_ignores_the_memo(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'AMAZON', 'match_field' => RuleMatchField::Payee,
        ]);

        $result = $this->matcherFor($rule)->resolve('Some Store', 'ordered from AMAZON');

        $this->assertNull($result);
    }

    public function test_matches_a_pattern_in_the_memo(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'invoice', 'match_field' => RuleMatchField::Memo,
        ]);

        $result = $this->matcherFor($rule)->resolve('Vendor Co', 'Invoice #4821');

        $this->assertSame($category->id, $result?->id);
    }

    public function test_either_checks_both_fields(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'gym', 'match_field' => RuleMatchField::Either,
        ]);

        $this->assertNotNull($this->matcherFor($rule)->resolve('Downtown Gym', null));
        $this->assertNotNull($this->matcherFor($rule)->resolve('Fitness Co', 'monthly gym dues'));
    }

    public function test_matching_is_case_insensitive_substring(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'coffee', 'match_field' => RuleMatchField::Payee,
        ]);

        $this->assertNotNull($this->matcherFor($rule)->resolve('BLUE BOTTLE COFFEE CO', null));
    }

    public function test_the_first_matching_rule_in_order_wins(): void
    {
        $first = Category::factory()->for($this->user)->create();
        $second = Category::factory()->for($this->user)->create();
        $ruleOne = CategoryRule::factory()->for($this->user)->for($first)->create([
            'pattern' => 'STORE', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $ruleTwo = CategoryRule::factory()->for($this->user)->for($second)->create([
            'pattern' => 'GENERAL STORE', 'match_field' => RuleMatchField::Payee, 'sort_order' => 1,
        ]);

        $result = $this->matcherFor($ruleOne, $ruleTwo)->resolve('GENERAL STORE #12', null);

        $this->assertSame($first->id, $result?->id);
    }

    /**
     * The import preview's fan-out asks which *rule* claimed a row, not which
     * category — two rules may name one category, so the category cannot
     * answer "did the rule I just wrote take this row".
     */
    public function test_match_returns_the_rule_itself_not_just_its_category(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $first = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'SHELL OIL 5721', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $second = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'SHELL OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 1,
        ]);

        $matcher = $this->matcherFor($first, $second);

        $this->assertSame($first->id, $matcher->match('SHELL OIL 5721', null)?->id);
        $this->assertSame($second->id, $matcher->match('SHELL OIL 1180', null)?->id);
    }

    public function test_match_returns_null_when_nothing_matches(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'AMAZON', 'match_field' => RuleMatchField::Either,
        ]);

        $this->assertNull($this->matcherFor($rule)->match('WHOLE FOODS', null));
    }

    public function test_no_matching_rule_returns_null(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'AMAZON', 'match_field' => RuleMatchField::Either,
        ]);

        $this->assertNull($this->matcherFor($rule)->resolve('Local Diner', 'lunch'));
    }

    public function test_a_null_memo_never_crashes_a_memo_or_either_rule(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $memoRule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'invoice', 'match_field' => RuleMatchField::Memo,
        ]);
        $eitherRule = CategoryRule::factory()->for($this->user)->for($category)->create([
            'pattern' => 'invoice', 'match_field' => RuleMatchField::Either,
        ]);

        $this->assertNull($this->matcherFor($memoRule)->resolve('Vendor Co', null));
        $this->assertNull($this->matcherFor($eitherRule)->resolve('Vendor Co', null));
    }
}
