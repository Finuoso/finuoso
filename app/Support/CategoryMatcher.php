<?php

namespace App\Support;

use App\Models\Category;
use App\Support\Data\CategorySynonyms;
use Illuminate\Support\Collection;

/**
 * Resolves a category name from an outside system onto one of the user's own
 * categories. Both CSV importers run on it, because both face the same problem:
 * the file says "Gas/Fuel" or "Dining/Restaurants" and the user's category is
 * called "Fuel" or "Dining Out".
 *
 * The split that matters is resolve() vs suggest(). resolve() is confident
 * enough to act on silently; suggest() is a guess that the user has to confirm
 * before anything is written. Nothing here ever writes on a guess.
 */
class CategoryMatcher
{
    /** Ranked worse than any whole-string match, so those always win. */
    private const TOKEN_PENALTY = 100;

    /** @var array<string, Category> keyed by lowercased exact name */
    private array $byName = [];

    /** @var array<string, Category> keyed by normalized name */
    private array $byNormalized = [];

    /** @var array<string, Category> */
    private array $byAlias = [];

    /** @var array<string, list<string>> significant words, keyed by normalized name */
    private array $tokens = [];

    /** @var array<string, list<Category>> categories sharing a concept, keyed by concept slug */
    private array $byConcept = [];

    /**
     * @param  Collection<int, Category>  $categories
     * @param  array<string, int>  $aliases  normalized alias => category id
     */
    public function __construct(Collection $categories, array $aliases = [])
    {
        $byId = [];

        foreach ($categories as $category) {
            $byId[$category->id] = $category;
            $this->byName[mb_strtolower($category->name)] = $category;

            // Two categories whose names normalize identically ("Dining Out" and
            // "Dining-Out") would collide; first wins and the other stays
            // reachable by its exact name, which is the only safe tiebreak.
            $key = self::normalize($category->name);
            $this->byNormalized[$key] ??= $category;
            // Tokens come from the original name: normalize() strips the spaces
            // that tell us where the word boundaries were.
            $this->tokens[$key] ??= self::tokenize($category->name);

            $concept = CategorySynonyms::conceptFor($key);
            if ($concept !== null) {
                $this->byConcept[$concept][] = $category;
            }
        }

        foreach ($aliases as $key => $categoryId) {
            if (isset($byId[$categoryId])) {
                $this->byAlias[$key] = $byId[$categoryId];
            }
        }
    }

    /**
     * Fold away everything that is presentation rather than meaning: case,
     * punctuation, spacing, and the "&"/"and" split that no two systems agree on.
     */
    public static function normalize(string $name): string
    {
        $name = str_ireplace('&', 'and', $name);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /**
     * A match confident enough to apply without asking, strongest tier first:
     *
     *  1. the exact name, case-insensitively — unambiguous by definition, since
     *     category names are unique per user;
     *  2. a stored alias — an explicit decision the user made previously, which
     *     outranks anything we infer;
     *  3. an equal normalized name — the difference is punctuation or spacing
     *     only, so there is nothing for the user to decide.
     */
    public function resolve(string $name): ?Category
    {
        return $this->match($name)['category'];
    }

    /**
     * Which tier resolved the name — 'name', 'alias', 'normalized', or null.
     * The UI surfaces this so an alias doing the work is visible rather than
     * looking like magic.
     */
    public function tierFor(string $name): ?string
    {
        return $this->match($name)['tier'];
    }

    /**
     * @return array{category: ?Category, tier: ?string}
     */
    private function match(string $name): array
    {
        $key = self::normalize($name);

        return match (true) {
            isset($this->byName[mb_strtolower(trim($name))]) => [
                'category' => $this->byName[mb_strtolower(trim($name))], 'tier' => 'name',
            ],
            isset($this->byAlias[$key]) => ['category' => $this->byAlias[$key], 'tier' => 'alias'],
            isset($this->byNormalized[$key]) => ['category' => $this->byNormalized[$key], 'tier' => 'normalized'],
            default => ['category' => null, 'tier' => null],
        };
    }

    /**
     * A close-but-not-certain candidate, for names resolve() could not place.
     * Returns null when nothing is close enough *or* when two categories are
     * equally close — guessing between them is worse than asking.
     *
     * Meaning is asked first and spelling second: conceptMatch() answers
     * "these are the same thing" for pairs no edit distance can reach, and only
     * when it has nothing unique to say do the containment, edit-distance and
     * shared-word tiers below get their turn.
     */
    public function suggest(string $name): ?Category
    {
        $key = self::normalize($name);
        if ($key === '' || $this->resolve($name) !== null) {
            return null;
        }

        $concept = $this->conceptMatch($key);
        if ($concept !== null) {
            return $concept;
        }

        $best = null;
        $bestDistance = PHP_INT_MAX;
        $tied = false;
        $queryTokens = self::tokenize($name);

        foreach ($this->byNormalized as $candidateKey => $category) {
            $distance = $this->distance($key, $candidateKey, $queryTokens);
            if ($distance === null) {
                continue;
            }

            if ($distance < $bestDistance) {
                $best = $category;
                $bestDistance = $distance;
                $tied = false;
            } elseif ($distance === $bestDistance && $category->id !== $best?->id) {
                $tied = true;
            }
        }

        return $tied ? null : $best;
    }

    /**
     * suggest() for a name out of a feed's fixed vocabulary: by meaning, never by
     * spelling. A person's spreadsheet may well write "Grocery" for Groceries, so
     * a near spelling there is evidence. A bank's "Taxis and ride shares" is not
     * a misspelling of anything, and reading it as one filed Uber under Taxes.
     * The merchant tier refuses a spelling match for the same reason.
     */
    public function suggestByMeaning(string $name): ?Category
    {
        if ($this->resolve($name) !== null) {
            return null;
        }
        $concept = CategorySynonyms::conceptForFeedName(self::normalize($name));
        $candidates = $concept === null ? [] : ($this->byConcept[$concept] ?? []);

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * Which tier produced suggest()'s answer — 'concept', 'fuzzy', or null when
     * there was none. The mirror of tierFor() for the guessing half, and what
     * lets the import preview badge a match by *meaning* differently from a
     * match by spelling: the two are not equally trustworthy and wearing one
     * badge would say they were.
     */
    public function suggestTierFor(string $name): ?string
    {
        if ($this->suggest($name) === null) {
            return null;
        }

        return $this->conceptMatch(self::normalize($name)) !== null ? 'concept' : 'fuzzy';
    }

    /**
     * The one category that means the same thing as this name, or null.
     *
     * Ranked above every spelling tier below, because agreeing in meaning is
     * stronger evidence than agreeing in letters — "Dining Out" and
     * "Restaurants" share no letters worth counting and are the same row.
     *
     * **Several candidates falls through rather than refusing.** suggest()'s
     * tie rule exists because guessing between two equally close *spellings*
     * is worse than asking; this is a different situation — the concept simply
     * did not narrow it, and the tiers below may still have an opinion worth
     * offering. Returning null here instead would silently withdraw
     * suggestions that work today (the Insurance label is the live case; see
     * CategorySynonyms' rule 3) and would be caught only by
     * SampleCategoryCoverageTest.
     */
    private function conceptMatch(string $key): ?Category
    {
        $concept = CategorySynonyms::conceptFor($key);

        if ($concept === null) {
            return null;
        }

        $candidates = $this->byConcept[$concept] ?? [];

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * How far apart two normalized names are, or null if they are not close
     * enough to be worth suggesting at all.
     *
     * @param  list<string>  $queryTokens
     */
    private function distance(string $key, string $candidate, array $queryTokens): ?int
    {
        // One name containing the other is the "Auto Fuel" → "Fuel" case, which
        // edit distance scores far too harshly to ever surface. The 4-char floor
        // keeps short fragments from matching half the list.
        $shorter = min(mb_strlen($key), mb_strlen($candidate));
        if ($shorter >= 4 && (str_contains($key, $candidate) || str_contains($candidate, $key))) {
            return abs(mb_strlen($key) - mb_strlen($candidate));
        }

        return $this->editDistance($key, $candidate)
            ?? $this->tokenDistance($queryTokens, $this->tokens[$candidate] ?? []);
    }

    /**
     * Edit distance, or null when the two are too far apart to be worth offering.
     */
    private function editDistance(string $a, string $b): ?int
    {
        $distance = levenshtein($a, $b);
        // levenshtein() returns -1 past its 255-byte limit. Names are capped well
        // below that, so this is belt-and-braces.
        if ($distance < 0) {
            return null;
        }

        // Scale the tolerance with length — 3 edits in "groceries" is a plausible
        // spelling difference, 2 edits in "fuel" turns it into "food" — but cap
        // it, or long names start matching each other on sheer length alone.
        $allowed = min(3, max(1, intdiv(max(mb_strlen($a), mb_strlen($b)), 3)));

        return $distance <= $allowed ? $distance : null;
    }

    /**
     * Compare word by word, for multi-word names whose overlap the whole-string
     * comparison misses entirely: "Grocery Stores" is five edits from
     * "Groceries", but its first word is not.
     *
     * This is the loosest tier, and it is the reason suggest() refuses to break
     * a tie. A shared word like "Payment" matches several categories at once,
     * and the tie rule turns that into "ask the user" rather than a wrong guess.
     *
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function tokenDistance(array $left, array $right): ?int
    {
        $best = null;

        foreach ($left as $a) {
            foreach ($right as $b) {
                $distance = $this->editDistance($a, $b);
                if ($distance !== null && ($best === null || $distance < $best)) {
                    $best = $distance;
                }
            }
        }

        // Ranked below every whole-string match, so those always win outright
        // rather than tying with a mere word in common.
        return $best === null ? null : $best + self::TOKEN_PENALTY;
    }

    /**
     * Words of at least four characters. Shorter ones ("to", "and", "out") carry
     * too little meaning to justify a suggestion on their own.
     *
     * @return list<string>
     */
    private static function tokenize(string $name): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(str_ireplace('&', ' and ', $name))) ?: [];

        return array_values(array_filter($words, fn (string $w) => mb_strlen($w) >= 4));
    }
}
