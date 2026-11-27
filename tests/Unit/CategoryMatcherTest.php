<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\User;
use App\Support\CategoryMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryMatcherTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, string>  $aliases  raw alias => category name it points at
     */
    private function matcher(array $names, array $aliases = []): CategoryMatcher
    {
        $categories = collect($names)->map(
            fn (string $name) => Category::factory()->for($this->user)->create(['name' => $name]),
        );

        $aliasMap = [];
        foreach ($aliases as $alias => $target) {
            $aliasMap[CategoryMatcher::normalize($alias)] = $categories->firstWhere('name', $target)->id;
        }

        return new CategoryMatcher($categories, $aliasMap);
    }

    public function test_normalize_folds_case_punctuation_spacing_and_ampersands(): void
    {
        $this->assertSame('diningout', CategoryMatcher::normalize('Dining Out'));
        $this->assertSame('diningout', CategoryMatcher::normalize('  dining-out '));
        $this->assertSame('diningout', CategoryMatcher::normalize('Dining/Out'));
        $this->assertSame('homeandgarden', CategoryMatcher::normalize('Home & Garden'));
        $this->assertSame('homeandgarden', CategoryMatcher::normalize('home and garden'));
        $this->assertSame('', CategoryMatcher::normalize('—/—'));
    }

    public function test_normalize_keeps_non_ascii_letters(): void
    {
        $this->assertSame('épicerie', CategoryMatcher::normalize('Épicerie'));
        $this->assertSame('kaffee', CategoryMatcher::normalize('Kaffee!'));
    }

    public function test_resolve_matches_the_exact_name_case_insensitively(): void
    {
        $matcher = $this->matcher(['Groceries']);

        $this->assertSame('Groceries', $matcher->resolve('gRoCeRiEs')?->name);
        $this->assertSame('Groceries', $matcher->resolve('  Groceries  ')?->name);
    }

    public function test_resolve_matches_on_punctuation_and_spacing_alone(): void
    {
        $matcher = $this->matcher(['Dining Out', 'Home & Garden']);

        $this->assertSame('Dining Out', $matcher->resolve('Dining-Out')?->name);
        $this->assertSame('Dining Out', $matcher->resolve('DININGOUT')?->name);
        $this->assertSame('Home & Garden', $matcher->resolve('Home and Garden')?->name);
    }

    public function test_resolve_uses_a_stored_alias(): void
    {
        $matcher = $this->matcher(['Dining Out', 'Fuel'], ['Dining/Restaurants' => 'Dining Out']);

        $this->assertSame('Dining Out', $matcher->resolve('Dining/Restaurants')?->name);
        // Aliases are stored normalized, so the raw casing in the file is irrelevant.
        $this->assertSame('Dining Out', $matcher->resolve('DINING RESTAURANTS')?->name);
    }

    public function test_an_exact_name_outranks_an_alias_pointing_elsewhere(): void
    {
        // A stale alias must not hijack a name that is now a real category.
        $matcher = $this->matcher(['Fuel', 'Transportation'], ['Fuel' => 'Transportation']);

        $this->assertSame('Fuel', $matcher->resolve('Fuel')?->name);
    }

    public function test_resolve_returns_null_for_an_unrelated_name(): void
    {
        $matcher = $this->matcher(['Groceries']);

        $this->assertNull($matcher->resolve('Widgets'));
        $this->assertNull($matcher->resolve(''));
    }

    public function test_suggest_offers_a_close_spelling(): void
    {
        $matcher = $this->matcher(['Groceries', 'Mortgage']);

        $this->assertSame('Groceries', $matcher->suggest('Grocery')?->name);
        $this->assertSame('Groceries', $matcher->suggest('Grocerys')?->name);
    }

    public function test_suggest_offers_a_containing_name(): void
    {
        $matcher = $this->matcher(['Fuel', 'Mortgage']);

        // Edit distance alone scores this far too harshly to ever surface.
        $this->assertSame('Fuel', $matcher->suggest('Auto Fuel')?->name);
        $this->assertSame('Mortgage', $matcher->suggest('Mortgage Payment')?->name);
    }

    public function test_suggest_matches_on_a_shared_word(): void
    {
        $matcher = $this->matcher(['Groceries', 'Mortgage']);

        // Five edits apart as whole strings; one word apart.
        $this->assertSame('Groceries', $matcher->suggest('Grocery Stores')?->name);
    }

    public function test_a_whole_string_match_beats_a_merely_shared_word(): void
    {
        $matcher = $this->matcher(['Groceries', 'Grocery Delivery Service']);

        // "Grocery" shares a word with the second, but is a near-spelling of the
        // first — the closer whole-string match has to win.
        $this->assertSame('Groceries', $matcher->suggest('Grocery')?->name);
    }

    public function test_suggest_refuses_when_a_shared_word_fits_several_categories(): void
    {
        $matcher = $this->matcher(['Mortgage Payment', 'Insurance Payment']);

        // "Payment" is all these have in common, and it cannot choose between
        // them — the tie rule is what keeps the loose token tier honest.
        $this->assertNull($matcher->suggest('Vehicle Payment'));
    }

    public function test_suggest_ignores_short_words(): void
    {
        $matcher = $this->matcher(['Dining Out']);

        // "Out" is shared but too slight to justify a suggestion on its own.
        $this->assertNull($matcher->suggest('Nights Out'));
    }

    public function test_suggest_refuses_a_short_coincidence(): void
    {
        $matcher = $this->matcher(['Food']);

        // Two edits apart, but on a four-letter word that is a different thing.
        $this->assertNull($matcher->suggest('Fuel'));
    }

    public function test_suggest_refuses_to_choose_between_equally_close_names(): void
    {
        $matcher = $this->matcher(['Fuel', 'Fuil']);

        $this->assertNull($matcher->suggest('Fuol'), 'a tie must ask rather than guess');
    }

    public function test_suggest_returns_nothing_when_resolve_already_succeeded(): void
    {
        $matcher = $this->matcher(['Groceries']);

        $this->assertNull($matcher->suggest('Groceries'));
        $this->assertNull($matcher->suggest('groceries'));
    }

    public function test_matcher_ignores_an_alias_pointing_at_a_category_it_was_not_given(): void
    {
        $categories = collect([Category::factory()->for($this->user)->create(['name' => 'Groceries'])]);
        $matcher = new CategoryMatcher($categories, ['somethingelse' => 999999]);

        $this->assertNull($matcher->resolve('Something Else'));
    }

    /**
     * The pair this tier was built for. Ten edits apart, no containment, no
     * shared word of four characters — every spelling tier in suggest() is
     * blind to it, and they mean the same thing.
     */
    public function test_suggest_matches_a_synonym_no_spelling_tier_can_reach(): void
    {
        $matcher = $this->matcher(['Dining Out', 'Groceries']);

        $this->assertSame('Dining Out', $matcher->suggest('Restaurants')?->name);
        $this->assertSame('concept', $matcher->suggestTierFor('Restaurants'));
    }

    /** Thirteen edits apart, and the reason "Medical & Dental" could be kept. */
    public function test_suggest_matches_medical_and_dental_to_healthcare(): void
    {
        $matcher = $this->matcher(['Health Insurance', 'Medical & Dental', 'Pharmacy']);

        $this->assertSame('Medical & Dental', $matcher->suggest('Healthcare')?->name);
        $this->assertSame('concept', $matcher->suggestTierFor('Healthcare'));
    }

    /**
     * Meaning outranks spelling. "Dining Out" is the concept match while
     * "Restaurant Supply" is nearly the query itself, and the concept wins —
     * which is the whole ordering claim, stated where it can fail.
     */
    public function test_a_concept_match_outranks_a_closer_spelling(): void
    {
        $matcher = $this->matcher(['Dining Out', 'Restaurant Supply']);

        $this->assertSame('Dining Out', $matcher->suggest('Restaurants')?->name);
    }

    /**
     * Several categories sharing a concept **falls through** to the spelling
     * tiers rather than refusing, which is the opposite of what suggest() does
     * with a tie of its own. See conceptMatch(): the concept did not narrow it,
     * so the tiers below still get their turn — refusing here would withdraw
     * suggestions that work today.
     */
    public function test_a_concept_shared_by_two_categories_falls_through_to_spelling(): void
    {
        $matcher = $this->matcher(['Dining Out', 'Takeout', 'Restaurant Supply']);

        // Both of the first two are the "restaurants" concept, so it cannot
        // decide; containment then picks the name the query is inside of.
        $this->assertSame('Restaurant Supply', $matcher->suggest('Restaurants')?->name);
        $this->assertSame('fuzzy', $matcher->suggestTierFor('Restaurants'));
    }

    /** A concept never promotes a guess into a resolution. */
    public function test_a_concept_match_never_resolves(): void
    {
        $matcher = $this->matcher(['Dining Out']);

        $this->assertNull($matcher->resolve('Restaurants'));
        $this->assertNull($matcher->tierFor('Restaurants'));
    }

    /** Nothing to say about a word the map has no opinion on. */
    public function test_suggest_tier_is_null_when_nothing_matches(): void
    {
        $matcher = $this->matcher(['Groceries']);

        $this->assertNull($matcher->suggest('Skydiving'));
        $this->assertNull($matcher->suggestTierFor('Skydiving'));
    }
}
