<?php

namespace Database\Factories;

use App\Enums\RuleMatchField;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CategoryRule>
 */
class CategoryRuleFactory extends Factory
{
    protected $model = CategoryRule::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => Category::factory(),
            'pattern' => $this->faker->word(),
            'match_field' => RuleMatchField::Either,
            'sort_order' => 0,
        ];
    }
}
