<?php

namespace App\Support;

use App\Enums\RuleMatchField;
use App\Models\Category;
use App\Models\CategoryRule;
use Illuminate\Support\Collection;

/**
 * Resolves a transaction's payee/memo onto one of the user's categories via
 * their own authored rules — a different algorithm from CategoryMatcher's
 * name-equivalence tiers, since a rule's pattern is matched by containment
 * against free text ("AMAZON" in "AMAZON.COM*A1B2C3 SEATTLE WA") rather than
 * compared as one category-name-shaped string against another.
 *
 * Runs after CategoryMatcher::resolve() has already had first refusal against
 * the file's own category column (see the category-resolution rule in
 * docs/csv-import-rules.md) — a rule is only asked when that tier came up
 * empty, never to override it.
 */
class CategoryRuleMatcher
{
    /**
     * @param  Collection<int, CategoryRule>  $rules  ordered() — first match wins
     */
    public function __construct(private readonly Collection $rules) {}

    public function resolve(string $payee, ?string $memo): ?Category
    {
        return $this->match($payee, $memo)?->category;
    }

    /**
     * The rule that claimed this row, rather than only the category it names.
     *
     * Two rules may point at one category, so "which category" cannot answer
     * "did *this* rule fire" — which is exactly what the import preview's
     * create-a-rule button needs, since a newly authored rule is appended last
     * and loses every tie to a rule that was already there.
     */
    public function match(string $payee, ?string $memo): ?CategoryRule
    {
        foreach ($this->rules as $rule) {
            if ($this->matches($rule, $payee, $memo)) {
                return $rule;
            }
        }

        return null;
    }

    private function matches(CategoryRule $rule, string $payee, ?string $memo): bool
    {
        $needle = mb_strtolower($rule->pattern);
        $haystacks = match ($rule->match_field) {
            RuleMatchField::Payee => [$payee],
            RuleMatchField::Memo => [$memo ?? ''],
            RuleMatchField::Either => [$payee, $memo ?? ''],
        };

        foreach ($haystacks as $haystack) {
            if ($haystack !== '' && str_contains(mb_strtolower($haystack), $needle)) {
                return true;
            }
        }

        return false;
    }
}
