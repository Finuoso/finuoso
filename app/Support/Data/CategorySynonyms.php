<?php

namespace App\Support\Data;

/**
 * Normalized phrase => concept slug. Two names sharing a concept mean the same
 * thing, whoever wrote them.
 *
 * This is the tier App\Support\CategoryMatcher was missing. Every other tier it
 * has compares *spelling* — containment, edit distance, a shared word — and no
 * threshold reaches a synonym: "Restaurants" is ten edits from "Dining Out"
 * with nothing in common, "Healthcare" is thirteen from "Medical & Dental".
 * Those are the pairs this file exists for, and two of the renames in the
 * COICOP pool rework were really workarounds for their absence.
 *
 * **This is our own curated opinion about English, not anybody's standard**, and
 * it takes the App\Support\MarketAssumptions footing rather than the
 * MerchantLexicon one: nothing here is redistributed, so there is no attribution
 * to carry — but equally there is nobody to appeal to when an entry is wrong.
 * That is exactly why a concept match only ever produces a *suggestion*.
 * CategoryMatcher::resolve() is untouched by this file and must stay so: it
 * reflects a user's decision or a typographic identity, never our reading of
 * what a word means.
 *
 * **Keys are CategoryMatcher::normalize() output**, so they are lowercase and
 * stripped of everything but letters and digits, and "&" has already folded to
 * "and" — which is what makes "Medical & Dental" arrive here as
 * `medicalanddental` for free. CategorySynonymsTest asserts every key survives
 * its own normalizer, which is the only way a typo in this file gets caught.
 *
 * Three rules were learned writing it, each from a case that went wrong:
 *
 * 1. **An ambiguous word belongs to no concept.** Bare "gas" is a utility bill
 *    in one budget and gasoline in the next, and bare "food" is groceries to
 *    some people and eating out to others. Both are absent on purpose; the
 *    spelling tiers below can still do whatever they were going to do.
 * 2. **Do not put two plausible categories of the same user in one concept
 *    where a label points at it.** `pharmacy` is its own concept rather than
 *    part of `healthcare` precisely so the Healthcare label cannot tie between
 *    "Medical & Dental" and "Pharmacy" in the app's own sample pool.
 * 3. **A tie falls through rather than refusing.** See conceptFor()'s callers —
 *    "concepts could not decide, so use spelling" is not a guess. `insurance`
 *    is the deliberate case: it carries only the bare word, so the Insurance
 *    label finds nothing unique and falls through to the containment tier,
 *    which picks "Car Insurance" over "Health Insurance" on length alone. That
 *    is an accident rather than a decision, it predates this file, and it is
 *    left standing here rather than fixed by inventing a preference.
 */
final class CategorySynonyms
{
    /** @var array<string, string> */
    private const PHRASES = [
        // Eating out. Deliberately excludes bare "food" — see rule 1.
        'restaurants' => 'restaurants',
        'restaurant' => 'restaurants',
        'diningout' => 'restaurants',
        'dining' => 'restaurants',
        'eatingout' => 'restaurants',
        'takeout' => 'restaurants',
        'takeaway' => 'restaurants',
        'fastfood' => 'restaurants',
        'cafe' => 'restaurants',
        'cafes' => 'restaurants',
        'coffeeshops' => 'restaurants',
        'foodanddining' => 'restaurants',
        'barsandrestaurants' => 'restaurants',

        // Eating in.
        'groceries' => 'groceries',
        'grocery' => 'groceries',
        'grocerystores' => 'groceries',
        'supermarket' => 'groceries',
        'supermarkets' => 'groceries',
        'foodshopping' => 'groceries',
        'foodandgroceries' => 'groceries',

        // Care. "pharmacy" is its own concept — see rule 2.
        'healthcare' => 'healthcare',
        'health' => 'healthcare',
        'medical' => 'healthcare',
        'medicalanddental' => 'healthcare',
        'medicalanddentalcare' => 'healthcare',
        'dental' => 'healthcare',
        'dentist' => 'healthcare',
        'doctor' => 'healthcare',
        'doctors' => 'healthcare',
        'clinic' => 'healthcare',
        'vision' => 'healthcare',
        'healthandfitness' => 'healthcare',

        'pharmacy' => 'pharmacy',
        'pharmacies' => 'pharmacy',
        'prescriptions' => 'pharmacy',
        'drugstore' => 'pharmacy',
        'drugstores' => 'pharmacy',

        // The home. Bare "gas" is absent — see rule 1.
        'utilities' => 'utilities',
        'utility' => 'utilities',
        'electric' => 'utilities',
        'electricity' => 'utilities',
        'power' => 'utilities',
        'gasandelectric' => 'utilities',
        'waterandsewer' => 'utilities',
        'trash' => 'utilities',
        'billsandutilities' => 'utilities',

        'rent' => 'housing',
        'mortgage' => 'housing',
        'rentmortgage' => 'housing',
        'rentandmortgage' => 'housing',
        'housing' => 'housing',
        'homeloan' => 'housing',
        'housepayment' => 'housing',

        'household' => 'household',
        'householdgoods' => 'household',
        'homegoods' => 'household',
        'housewares' => 'household',
        'furnishings' => 'household',
        'furniture' => 'household',
        'homesupplies' => 'household',

        'internet' => 'communication',
        'phone' => 'communication',
        'internetandphone' => 'communication',
        'mobile' => 'communication',
        'cellphone' => 'communication',
        'cable' => 'communication',
        'cableandinternet' => 'communication',
        'telecom' => 'communication',

        // Getting about. Bare "gas" is absent here too.
        'transportation' => 'transportation',
        'transport' => 'transportation',
        'transit' => 'transportation',
        'publictransit' => 'transportation',
        'publictransportation' => 'transportation',
        'rideshare' => 'transportation',
        'autoandtransport' => 'transportation',
        'parking' => 'transportation',
        'tolls' => 'transportation',
        'commute' => 'transportation',

        'fuel' => 'fuel',
        'gasoline' => 'fuel',
        'gasstations' => 'fuel',
        'gasandfuel' => 'fuel',
        'petrol' => 'fuel',

        // Only the bare word — see rule 3.
        'insurance' => 'insurance',

        // Spending on yourself.
        'clothing' => 'clothing',
        'clothes' => 'clothing',
        'apparel' => 'clothing',
        'footwear' => 'clothing',
        'shoes' => 'clothing',

        'shopping' => 'shopping',
        'retail' => 'shopping',
        'merchandise' => 'shopping',
        'generalmerchandise' => 'shopping',

        'personalcare' => 'personalcare',
        'grooming' => 'personalcare',
        'salon' => 'personalcare',
        'barber' => 'personalcare',
        'haircut' => 'personalcare',
        'toiletries' => 'personalcare',
        'beauty' => 'personalcare',

        'entertainment' => 'entertainment',
        'recreation' => 'entertainment',
        'movies' => 'entertainment',
        'hobbies' => 'entertainment',
        'funmoney' => 'entertainment',

        'subscription' => 'subscriptions',
        'subscriptions' => 'subscriptions',
        'membership' => 'subscriptions',
        'memberships' => 'subscriptions',
        'dues' => 'subscriptions',

        'travel' => 'travel',
        'vacation' => 'travel',
        'holiday' => 'travel',
        'trips' => 'travel',
        'travelandvacation' => 'travel',
        'hotels' => 'travel',
        'lodging' => 'travel',
        'airfare' => 'travel',
        'flights' => 'travel',

        'education' => 'education',
        'educationservices' => 'education',
        'tuition' => 'education',
        'school' => 'education',
        'courses' => 'education',
        'booksandeducation' => 'education',

        // Money as a cost in itself.
        'fees' => 'fees',
        'bankfees' => 'fees',
        'feesandcharges' => 'fees',
        'servicecharges' => 'fees',
        'bankcharges' => 'fees',
        'financecharges' => 'fees',

        'creditcard' => 'debt',
        'creditcards' => 'debt',
        'creditcardpayment' => 'debt',
        'loan' => 'debt',
        'loans' => 'debt',
        'loanpayment' => 'debt',
        'studentloans' => 'debt',
        'debtpayments' => 'debt',

        // Money arriving. Several of these can co-exist in one budget, so this
        // concept ties often and falls through — which is fine, and is why
        // "paycheck" is included rather than held back to force a unique hit.
        'income' => 'income',
        'otherincome' => 'income',
        'paycheck' => 'income',
        'paychecks' => 'income',
        'salary' => 'income',
        'wages' => 'income',
        'earnings' => 'income',

        'transfer' => 'transfer',
        'transfers' => 'transfer',

        // Its own concept, not `transfer`: the merchant table's Transfer label
        // covers a loan app, a card payment and money sent to a person, and none
        // of those is money put into savings.
        'savings' => 'savings',
        'tosavings' => 'savings',
        'transfertosavings' => 'savings',

        // No merchant label points at these; they are here for the importers,
        // where a file's own category column uses words the sample pool doesn't.
        'gifts' => 'gifts',
        'giftsandgiving' => 'gifts',
        'giving' => 'gifts',
        'charity' => 'gifts',
        'donations' => 'gifts',

        'pets' => 'pets',
        'petcare' => 'pets',
        'veterinary' => 'pets',
        'vet' => 'pets',

        'childcare' => 'childcare',
        'daycare' => 'childcare',
        'babysitting' => 'childcare',

        'taxes' => 'taxes',
        'incometax' => 'taxes',
        'propertytax' => 'taxes',
    ];

    /**
     * What a bank feed calls a category, normalized as above, for names no
     * person would give one of their own. Plaid's vocabulary (its detailed
     * personal finance categories without their group), which is fixed, so every
     * name worth reading can be listed rather than matched by spelling.
     *
     * **One-way, and not part of PHRASES for that reason.** PHRASES also reads
     * the user's *own* category names, and "Coffee" or "Water" there would tie
     * with their "Dining Out" or "Utilities" and take away an answer that works
     * today. These are only ever looked up from the feed's side
     * (CategoryMatcher::suggestByMeaning()).
     *
     * @var array<string, string>
     */
    private const FEED_NAMES = [
        'coffee' => 'restaurants',

        'taxisandrideshares' => 'transportation',
        'bikesandscooters' => 'transportation',
        'othertransportation' => 'transportation',

        'rentalcars' => 'travel',
        'othertravel' => 'travel',

        'gasandelectricity' => 'utilities',
        'water' => 'utilities',
        'sewageandwastemanagement' => 'utilities',
        'otherutilities' => 'utilities',
        'internetandcable' => 'communication',
        'telephone' => 'communication',
        'mortgagepayment' => 'housing',

        'primarycare' => 'healthcare',
        'dentalcare' => 'healthcare',
        'eyecare' => 'healthcare',
        'nursingcare' => 'healthcare',
        'othermedical' => 'healthcare',
        'pharmaciesandsupplements' => 'pharmacy',
        'veterinaryservices' => 'pets',
        'petsupplies' => 'pets',

        'clothingandaccessories' => 'clothing',
        'departmentstores' => 'shopping',
        'discountstores' => 'shopping',
        'superstores' => 'shopping',
        'onlinemarketplaces' => 'shopping',
        'othergeneralmerchandise' => 'shopping',

        'hairandbeauty' => 'personalcare',
        'otherpersonalcare' => 'personalcare',

        'musicandaudio' => 'entertainment',
        'tvandmovies' => 'entertainment',
        'videogames' => 'entertainment',
        'sportingeventsamusementparksandmuseums' => 'entertainment',
        'otherentertainment' => 'entertainment',

        'personalloanpayment' => 'debt',
        'studentloanpayment' => 'debt',
        'atmfees' => 'fees',
        'foreigntransactionfees' => 'fees',
        'insufficientfunds' => 'fees',
        'overdraftfees' => 'fees',
        'otherbankfees' => 'fees',

        'taxpayment' => 'taxes',
        'accounttransfer' => 'transfer',
    ];

    /**
     * Category names that mean tax on income, normalized as above. A narrower
     * list than the `taxes` concept on purpose, and not a concept of its own:
     * income tax stops when the income does and property tax does not, which is
     * the one thing its readers ask (RetirementSpendEstimator::incomeTax()).
     * Bare "Taxes" is here because it is what the starter categories call it;
     * it can hold property tax too, so a reader is always told which
     * categories were read and can say otherwise.
     *
     * @var list<string>
     */
    private const INCOME_TAX = [
        'tax', 'taxes', 'incometax', 'incometaxes', 'federaltax', 'federaltaxes', 'federalincometax',
        'statetax', 'statetaxes', 'stateincometax', 'estimatedtax', 'estimatedtaxes', 'quarterlytax',
        'quarterlytaxes', 'selfemploymenttax', 'selfemploymenttaxes', 'taxsetaside', 'taxsavings', 'taxreserve',
    ];

    /** Whether a normalized category name means tax on income. */
    public static function isIncomeTax(string $normalized): bool
    {
        return in_array($normalized, self::INCOME_TAX, true);
    }

    /**
     * The concept a normalized name belongs to, or null when we have no opinion.
     *
     * Takes an *already normalized* key: every caller has one to hand, and
     * normalizing here as well would hide a malformed constant behind a second
     * pass that quietly fixed it.
     */
    public static function conceptFor(string $normalized): ?string
    {
        return self::PHRASES[$normalized] ?? null;
    }

    /** conceptFor(), asked of a name a bank feed sent rather than one a person wrote. */
    public static function conceptForFeedName(string $normalized): ?string
    {
        return self::PHRASES[$normalized] ?? self::FEED_NAMES[$normalized] ?? null;
    }

    /** @return array<string, string> */
    public static function feedNames(): array
    {
        return self::FEED_NAMES;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::PHRASES;
    }
}
