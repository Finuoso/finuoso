<?php

namespace App\Models;

use App\Enums\RuleMatchField;
use App\Models\Concerns\BelongsToUser;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * A user-authored "payee/memo contains this → that category" rule, evaluated
 * by App\Support\CategoryRuleMatcher during ledger CSV import, after any match
 * from the file's own category column and before the fuzzy "Suggested" guess.
 */
class CategoryRule extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['category_id', 'pattern', 'match_field', 'sort_order'];

    protected function casts(): array
    {
        return [
            'match_field' => RuleMatchField::class,
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order');
    }

    /**
     * The validation a posted rule must pass, wherever it was posted from.
     *
     * Lives here rather than in CategoryRuleController because a rule is
     * authored from several screens (the Import Memory settings card, the
     * ledger import preview's per-row button, and the ledger itself: its edit
     * dialog and bulk Categorize), and they must not drift.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function validationRules(): array
    {
        return [
            'pattern' => ['required', 'string', 'max:100'],
            'match_field' => ['required', new Enum(RuleMatchField::class)],
            'category_id' => ['required', Rule::exists('categories', 'id')->where('user_id', CurrentUser::id())],
        ];
    }

    /**
     * Creates a rule at the end of the user's list, which is the back of the
     * precedence queue — a new rule never displaces one already deciding rows.
     */
    public static function createAppended(array $attributes): self
    {
        $nextOrder = 1 + (int) (self::forUser()->max('sort_order') ?? -1);

        return self::create($attributes + ['sort_order' => $nextOrder]);
    }
}
