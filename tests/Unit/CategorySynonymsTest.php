<?php

namespace Tests\Unit;

use App\Enums\MerchantLabel;
use App\Support\CategoryMatcher;
use App\Support\Data\CategorySynonyms;
use PHPUnit\Framework\TestCase;

/**
 * The synonym map is hand-written, so the only thing standing between a typo in
 * it and a tier that silently stops firing is this file.
 */
class CategorySynonymsTest extends TestCase
{
    /**
     * Keys are looked up by CategoryMatcher::normalize() output and never
     * normalized again on the way in, so a key that is not already in that form
     * is simply unreachable — a dead entry that fails by doing nothing.
     * 'Medical & Dental' as a key rather than 'medicalanddental' is the shape of
     * the mistake this catches.
     */
    public function test_every_key_is_already_normalized(): void
    {
        foreach (array_keys([...CategorySynonyms::all(), ...CategorySynonyms::feedNames()]) as $key) {
            $this->assertSame(
                $key,
                CategoryMatcher::normalize($key),
                "Synonym key \"{$key}\" is not in CategoryMatcher::normalize() form and can never match."
            );
        }
    }

    /**
     * The two ambiguous words this map deliberately refuses, recorded as a test
     * because the temptation to add them is the whole point of the rule: "gas"
     * is a utility bill in one budget and gasoline in the next, and "food" is
     * groceries to some people and eating out to others. Either one guesses on
     * behalf of half the users who write it.
     */
    public function test_the_ambiguous_words_stay_out(): void
    {
        foreach (['gas', 'food'] as $word) {
            $this->assertNull(
                CategorySynonyms::conceptForFeedName($word),
                "\"{$word}\" means different things in different budgets and must stay unmapped."
            );
        }
    }

    /**
     * Every merchant label either has a concept or is deliberately left without
     * one. This does not require a concept per label — the spelling tiers still
     * exist — but a label whose word is *in* the map under a different concept
     * would be a genuine authoring error, so pin the ones that are claimed.
     */
    public function test_claimed_labels_map_to_their_own_concept(): void
    {
        $expected = [
            'Restaurants' => 'restaurants',
            'Groceries' => 'groceries',
            'Healthcare' => 'healthcare',
            'Transportation' => 'transportation',
            'Utilities' => 'utilities',
            'Shopping' => 'shopping',
            'Personal Care' => 'personalcare',
            'Travel' => 'travel',
            'Education' => 'education',
            'Fees' => 'fees',
            'Income' => 'income',
            'Transfer' => 'transfer',
            'Insurance' => 'insurance',
            'Rent' => 'housing',
            'Mortgage' => 'housing',
            'Subscription' => 'subscriptions',
            'Entertainment' => 'entertainment',
        ];

        // Every label is accounted for, so adding an eighteenth forces a decision
        // here. Compared as sets: this list is grouped by concept for reading,
        // while MerchantLabel::cases() is in the dataset's own order.
        $labels = array_map(fn (MerchantLabel $l) => $l->value, MerchantLabel::cases());
        sort($labels);
        $claimed = array_keys($expected);
        sort($claimed);

        $this->assertSame(
            $labels,
            $claimed,
            'MerchantLabel changed; decide which concept the new label belongs to.'
        );

        foreach ($expected as $label => $concept) {
            $this->assertSame(
                $concept,
                CategorySynonyms::conceptFor(CategoryMatcher::normalize($label)),
                "The {$label} label should read as the \"{$concept}\" concept."
            );
        }
    }

    /**
     * A feed's name must stay out of the map that reads the user's own category
     * names: a "Coffee" of theirs would tie with their "Dining Out" there.
     */
    public function test_a_feeds_names_are_read_one_way(): void
    {
        $this->assertSame([], array_intersect_key(CategorySynonyms::feedNames(), CategorySynonyms::all()));
        $this->assertNull(CategorySynonyms::conceptFor('taxisandrideshares'));
        $this->assertSame([], array_diff(CategorySynonyms::feedNames(), CategorySynonyms::all()), 'a concept nothing of the user\'s can hold');
    }

    /**
     * Pharmacy is its own concept rather than part of healthcare, and that is
     * load-bearing: put it under healthcare and the Healthcare label ties
     * between "Medical & Dental" and "Pharmacy" in the app's own sample pool,
     * at which point conceptMatch() falls through and the pair this whole tier
     * was built for stops matching.
     */
    public function test_pharmacy_is_not_healthcare(): void
    {
        $this->assertSame('pharmacy', CategorySynonyms::conceptFor('pharmacy'));
        $this->assertSame('healthcare', CategorySynonyms::conceptFor('medicalanddental'));
    }

    public function test_income_tax_is_told_apart_from_the_taxes_that_outlast_a_paycheck(): void
    {
        foreach (['Taxes', 'Income Tax', 'Estimated taxes', 'Self-Employment Tax'] as $name) {
            $this->assertTrue(CategorySynonyms::isIncomeTax(CategoryMatcher::normalize($name)), $name);
        }
        foreach (['Property Tax', 'Vehicle tax', 'Tax preparation', 'Groceries'] as $name) {
            $this->assertFalse(CategorySynonyms::isIncomeTax(CategoryMatcher::normalize($name)), $name);
        }
    }
}
