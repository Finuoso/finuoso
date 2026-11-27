<?php

namespace App\Models;

use App\Enums\AliasSource;
use App\Models\Concerns\BelongsToUser;
use App\Support\CategoryMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One remembered "foreign name → my category" decision, shared by both CSV
 * importers. See the migration for why it is not scoped per importer.
 */
class CategoryAlias extends Model
{
    use BelongsToUser;

    protected $fillable = ['category_id', 'alias', 'alias_key', 'source'];

    protected function casts(): array
    {
        return [
            'source' => AliasSource::class,
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfSource(Builder $query, AliasSource $source): Builder
    {
        return $query->where('source', $source);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Record a decision, replacing any earlier one for the same foreign name.
     * The alias_key is derived rather than passed so a caller can never store a
     * key the matcher would not look up.
     *
     * Returns null without storing anything when the alias would be redundant —
     * a name the matcher already resolves on its own needs no alias, and one
     * would only clutter the user's remembered list. This happens naturally
     * when a category is created inline *from* the unmatched name.
     */
    public static function remember(
        string $alias,
        int $categoryId,
        int $userId,
        AliasSource $source = AliasSource::File,
    ): ?self {
        $key = CategoryMatcher::normalize($alias);
        $category = Category::query()->whereKey($categoryId)->first();

        if ($category === null || CategoryMatcher::normalize($category->name) === $key) {
            return null;
        }

        // forceFill for the owner: `user_id` is out of $fillable (see
        // BelongsToUser), and this takes the owner as an argument precisely
        // because both importers call it for an account rather than a session.
        $remembered = static::query()->firstOrNew(['user_id' => $userId, 'alias_key' => $key]);

        $remembered->forceFill([
            'user_id' => $userId,
            'category_id' => $categoryId,
            'alias' => mb_substr($alias, 0, 100),
            'source' => $source,
        ])->save();

        return $remembered;
    }

    /**
     * Drop a mapping the user cleared, without disturbing the other kind.
     */
    public static function forget(string $alias, int $userId, AliasSource $source): void
    {
        static::query()
            ->where('user_id', $userId)
            ->where('alias_key', CategoryMatcher::normalize($alias))
            ->ofSource($source)
            ->delete();
    }

    /**
     * @return array<string, int> normalized alias => category id
     */
    public static function lookupForUser(): array
    {
        return static::forUser()->pluck('category_id', 'alias_key')->all();
    }
}
