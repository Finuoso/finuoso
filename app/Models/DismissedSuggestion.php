<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\MerchantNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Do not suggest this category for this merchant again." Written from the
 * ledger's suggestion review, read by App\Import\ImportCategoryResolver — so a
 * bank sync and a CSV import both honour it — and forgotten from Settings →
 * Import Memory. See the suggestion-review rule in docs/bank-sync-rules.md.
 *
 * It withholds a *suggestion* and nothing else: the user's own payee rules and
 * a source's own category name are decisions, and a dismissal never overrules
 * one.
 */
class DismissedSuggestion extends Model
{
    use BelongsToUser;

    /** The merchant_key column's width; a longer key is cut to it on both sides of the lookup. */
    private const KEY_LENGTH = 191;

    /** Refused as a guess: the resolver will not suggest this category for this payee. */
    public const KIND_SUGGESTION = 'suggestion';

    /** Refused as a rule: the review will not offer to remember this payee under this category. */
    public const KIND_RULE = 'rule';

    protected $fillable = ['category_id', 'merchant_key', 'payee', 'kind'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The merchant a descriptor names, as this table keys it — '' when the
     * normalizer finds nothing recognisable, which no dismissal can be about.
     */
    public static function keyFor(string $payee, ?string $memo = null): string
    {
        return mb_substr(MerchantNormalizer::key($payee, $memo), 0, self::KEY_LENGTH);
    }

    /** The lookup form of one pair, shared by the writer and both readers. */
    public static function pair(string $merchantKey, int $categoryId): string
    {
        return $merchantKey."\n".$categoryId;
    }

    /**
     * Every pair one user has dismissed, as a set — suggestions by default,
     * which is what every reader but the review's rule proposals wants.
     *
     * @return array<string, true>
     */
    public static function pairsFor(int $userId, string $kind = self::KIND_SUGGESTION): array
    {
        $pairs = [];
        foreach (self::query()->where('user_id', $userId)->where('kind', $kind)->get(['merchant_key', 'category_id']) as $row) {
            $pairs[self::pair($row->merchant_key, (int) $row->category_id)] = true;
        }

        return $pairs;
    }
}
