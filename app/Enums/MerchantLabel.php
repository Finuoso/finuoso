<?php

namespace App\Enums;

/**
 * The vocabulary the bundled merchant data is labeled in — a closed set of
 * seventeen, flat, with no hierarchy.
 *
 * **This is not a standard, and the name is deliberate.** These seventeen are
 * the label set of one synthetic dataset (see App\Support\Data\MerchantLexicon
 * for the attribution): a single publisher, no governance, no versioning
 * commitment. It was called MerchantLabel until 2026-09 and the settings card
 * that maps it was headed "Standard Categories", which oversold both — a reader
 * could reasonably take it for something published. Real standards do exist
 * here and neither is this: MCC (ISO 18245) classifies merchants, but arrives
 * with card-network data rather than in a downloaded CSV, and COICOP 2018
 * classifies household consumption *by purpose*, which is what a budget
 * category is (see config/finuoso.php, where the sample pool is anchored to it).
 *
 * That distinction is the whole reason this enum exists as its own vocabulary.
 * A label answers *what kind of business took the money*; one of the user's
 * categories answers *what purpose it served*. The two genuinely disagree —
 * Walmart is one merchant and a basket of groceries, clothing and a lightbulb —
 * so a label can never *name* one of the user's rows. What it does is stand
 * between the merchant data and their own naming: the classifier answers with a
 * label, and the label is resolved onto a category through
 * App\Support\CategoryMatcher exactly as any other foreign name is (see the
 * merchant-category rule in docs/csv-import-rules.md). A label nothing maps to
 * simply yields no suggestion.
 *
 * The values are the dataset's own strings, verbatim and deliberately so: they
 * are what the bundled tables are keyed by, and inventing our own spelling
 * would buy a translation layer and nothing else. Which is also why they must
 * not leak into user-facing naming — swap the data source and this list moves.
 * tests/Unit/SampleCategoryCoverageTest.php is the guard: it asserts every
 * label has somewhere plausible to land in the sample pool, so a future source
 * carrying a label the pool has no home for fails loudly instead of silently
 * suggesting nothing.
 */
enum MerchantLabel: string
{
    case Restaurants = 'Restaurants';
    case Groceries = 'Groceries';
    case Shopping = 'Shopping';
    case Transportation = 'Transportation';
    case Entertainment = 'Entertainment';
    case Utilities = 'Utilities';
    case Subscription = 'Subscription';
    case Healthcare = 'Healthcare';
    case Insurance = 'Insurance';
    case Mortgage = 'Mortgage';
    case Rent = 'Rent';
    case Travel = 'Travel';
    case Education = 'Education';
    case PersonalCare = 'Personal Care';
    case Transfer = 'Transfer';
    case Income = 'Income';
    case Fees = 'Fees';

    /**
     * The label as a person reads it, which is also the string the alias tier
     * looks it up by — hence just the value, never a re-spelling.
     */
    public function label(): string
    {
        return $this->value;
    }

    /**
     * Which side of a budget this label belongs on.
     *
     * Only two labels are not spending: money arriving is Income, and money
     * moved between the user's own places is a Transfer. Everything else leaves
     * the budget, which is what CashFlow::Expense means here.
     *
     * Used to keep a suggestion off a category pointing the wrong way — a
     * paycheck must never be offered a Cash Out row — not to decide direction,
     * which the row's own signed amount already settles.
     */
    public function cashFlow(): CashFlow
    {
        return match ($this) {
            self::Income => CashFlow::Income,
            self::Transfer => CashFlow::Transfer,
            default => CashFlow::Expense,
        };
    }
}
