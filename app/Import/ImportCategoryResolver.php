<?php

namespace App\Import;

use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Support\CategoryMatcher;
use App\Support\CategoryRuleMatcher;
use App\Support\MerchantNormalizer;
use App\Support\TransactionClassifier;

/**
 * Which of the user's categories an incoming ledger row belongs to, asked of
 * every tier in the order the category-resolution rule sets out — whatever the
 * row came from. The CSV importer and bank sync both feed it; neither may
 * reorder the tiers. See docs/csv-import-rules.md.
 *
 * Two answers, never confused: a **resolution** (the source's own category
 * name, or one of the user's payee rules) is applied, and a **suggestion** (a
 * close spelling, the user's history, the merchant table) is only offered.
 */
final class ImportCategoryResolver
{
    /**
     * @param  CategoryMatcher|null  $names  null when the source carries no category name to match
     * @param  array<string, true>  $dismissed  DismissedSuggestion::pairsFor() — guesses the user has refused
     * @param  bool  $feedNames  the names are a bank feed's fixed vocabulary, not a person's: suggested by meaning only
     */
    public function __construct(
        private readonly ?CategoryMatcher $names,
        private readonly CategoryRuleMatcher $rules,
        private readonly TransactionClassifier $classifier,
        private readonly array $dismissed = [],
        private readonly bool $feedNames = false,
    ) {}

    /**
     * $hasCategoryNames is whether the source supplies a category name at all —
     * a mapped category column, a provider's category hint. Without one the
     * name tiers are skipped entirely rather than asked about blanks. $feedNames
     * says those names are a bank feed's category hints (bank sync), which are
     * never matched by spelling.
     */
    public static function forUser(int $userId, bool $hasCategoryNames, bool $feedNames = false): self
    {
        // Bank category columns are the worst-named of any source we read, so the
        // same matcher the tracking importer uses earns its keep here: exact name,
        // then a remembered alias, then punctuation/case equivalence.
        $matcher = new CategoryMatcher(
            Category::query()->where('user_id', $userId)->ordered()->get(),
            CategoryAlias::query()->where('user_id', $userId)->pluck('category_id', 'alias_key')->all(),
        );

        return new self(
            $hasCategoryNames ? $matcher : null,
            // Payee/memo rules are the user's own decisions, so they carry the same
            // trust as a resolved category-name match — but only get asked once
            // that tier has come up empty (see the category-resolution rule).
            new CategoryRuleMatcher(
                CategoryRule::query()->where('user_id', $userId)->orderBy('sort_order')->with('category')->get(),
            ),
            // The last tier, and the only one that is inference rather than a
            // decision: it reads the payee itself, which is all most bank exports
            // give us. Its answers are suggestions and never resolutions — see the
            // merchant-category rule in docs/csv-import-rules.md. Built from the
            // full category list whether or not the source names categories.
            TransactionClassifier::forUser($userId, $matcher),
            DismissedSuggestion::pairsFor($userId),
            $feedNames,
        );
    }

    /**
     * @return array{category_id: ?int, resolved_via: ?string, resolved_rule_id: ?int, suggested_id: ?int, suggested_via: ?string, suggested_label: ?string}
     */
    public function resolve(string $payee, ?string $memo, string $categoryName, ?float $amount): array
    {
        // Which tier answered, not just what it answered. The import
        // preview's create-a-rule button needs both: it is offered only on
        // rows nothing confident has claimed, and after a rule is authored
        // the rule's own id is how the fan-out tells the rows it just took
        // from the rows an earlier rule already had.
        $resolved = ($this->names !== null && $categoryName !== '') ? $this->names->resolve($categoryName) : null;
        $resolvedVia = $resolved === null ? null : 'name';
        $resolvedRule = null;

        if ($resolved === null) {
            $resolvedRule = $this->rules->match($payee, $memo);
            $resolved = $resolvedRule?->category;
            $resolvedVia = $resolvedRule === null ? null : 'rule';
        }

        // Only offered when nothing resolved. Unlike the tracking worksheet,
        // an unresolved name is not an error here — the transaction simply
        // imports as Uncategorized.
        //
        // Two sources, and the source's own claim about itself comes first: a
        // close spelling of the category *it* named outranks anything read
        // off the payee, which is a guess about a row that did not say.
        $suggestedId = null;
        $suggestedVia = null;
        $suggestedLabel = null;

        if ($resolved === null) {
            if ($this->names !== null && $categoryName !== '') {
                $suggestedId = match (true) {
                    ! $this->feedNames => $this->names->suggest($categoryName)?->id,
                    // "Credit card payment" means the debt categories, but on the
                    // card's own ledger that counts one payment twice. Left to the
                    // user's history, below.
                    MerchantNormalizer::isCardPayment($payee, $memo) => null,
                    default => $this->names->suggestByMeaning($categoryName)?->id,
                };
                $suggestedVia = $suggestedId === null ? null : 'name';
            }

            if ($suggestedId === null) {
                $suggestion = $this->classifier->suggest($payee, $memo, $amount ?? 0.0);
                $suggestedId = $suggestion?->categoryId;
                $suggestedLabel = $suggestion?->label?->value;
                // A label that mapped to nothing still has a via, so the
                // caller can tell "we did not know this merchant" from
                // "we did, and the mapping is missing".
                $suggestedVia = $suggestion === null ? null : $suggestion->via;
            }

            // A guess the user has already refused for this merchant is not
            // made again, whichever tier it came from this time (the
            // suggestion-review rule in docs/bank-sync-rules.md). Only ever a
            // suggestion: this sits inside the nothing-resolved branch, so a
            // dismissal cannot touch a name match or one of the user's rules.
            if ($suggestedId !== null && $this->dismissed !== []
                && isset($this->dismissed[DismissedSuggestion::pair(DismissedSuggestion::keyFor($payee, $memo), $suggestedId)])) {
                $suggestedId = null;
                $suggestedVia = null;
                $suggestedLabel = null;
            }
        }

        return [
            'category_id' => $resolved?->id,
            'resolved_via' => $resolvedVia,
            'resolved_rule_id' => $resolvedRule?->id,
            'suggested_id' => $suggestedId,
            'suggested_via' => $suggestedVia,
            'suggested_label' => $suggestedLabel,
        ];
    }
}
