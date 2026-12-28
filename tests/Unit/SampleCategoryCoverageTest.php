<?php

namespace Tests\Unit;

use App\Enums\MerchantLabel;
use App\Models\Category;
use App\Support\CategoryMatcher;
use App\Support\Data\CategorySynonyms;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Every merchant label has somewhere plausible to land in the sample pool.
 *
 * This does **not** assert the two vocabularies agree in naming, and must never
 * be tightened into that. The sample pool is anchored to COICOP 2018 — what a
 * household spends on, by purpose — while App\Enums\MerchantLabel is one
 * synthetic dataset's list of what kind of business took the money. They are
 * different questions with different answers, and `category_aliases` is the
 * join precisely so neither has to bend to the other.
 *
 * What it does assert is a coverage floor: a user who installs the ready-made
 * set and opens the Merchant Categories card finds every picker filled, by name
 * or by fuzzy suggestion, rather than a row reading "— Not mapped —" with
 * nothing sensible to choose. That is the state the pool was rebuilt to reach
 * (ten of seventeen were blank before 2026-09), and it is fragile in both
 * directions: dropping a sample row or swapping the merchant table for a source
 * carrying a label this set has no home for would otherwise fail silently, as a
 * suggestion that never appears.
 *
 * Two rows exist only to hold this floor and are called out in the config's own
 * header: "Shopping" is a shop-type rather than a purpose, and "Transfer to
 * Savings" is named for a payment rail. If a future edit wants them gone, the
 * honest move is to let this test grow a documented exemption list rather than
 * to weaken the assertion.
 *
 * Needs no database — CategoryMatcher reads only `id` and `name`, so the pool
 * can be built straight from config the way CategorySetInstaller would write it.
 */
class SampleCategoryCoverageTest extends TestCase
{
    public function test_every_merchant_label_has_a_home_in_the_sample_pool(): void
    {
        $matcher = $this->matcherForSamplePool();

        foreach (MerchantLabel::cases() as $label) {
            $hit = $matcher->resolve($label->value) ?? $matcher->suggest($label->value);

            $this->assertNotNull(
                $hit,
                "No sample category answers the merchant label \"{$label->value}\". Either add a "
                .'row for it in config/finuoso.php, or record why the label has no budget purpose.'
            );
        }
    }

    /**
     * The pool is what CategorySetInstaller writes, so it has to satisfy the
     * column constraints that writer runs into: `categories` is unique on
     * (user_id, name), and both name and group_name are varchar(40). A
     * duplicate name would abort the install halfway through its transaction.
     */
    public function test_the_sample_pool_is_installable(): void
    {
        $rows = self::samplePool();

        $names = array_column($rows, 'name');
        $this->assertSame($names, array_values(array_unique($names)), 'Sample category names must be unique.');

        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(40, mb_strlen($row['name']), "Name too long: {$row['name']}");
            $this->assertLessThanOrEqual(40, mb_strlen($row['group_name']), "Group too long: {$row['group_name']}");
        }
    }

    /**
     * Every detailed category Plaid can send (its v2 taxonomy, without the group),
     * against the starter categories. "Taxis and ride shares" is one letter from
     * "Taxes" and filed Uber there, so a feed's name may match by meaning alone.
     */
    public function test_no_bank_category_reaches_a_starter_category_by_spelling(): void
    {
        $matcher = $this->matcherForSamplePool();
        $names = ['Dividends', 'Interest earned', 'Retirement pension', 'Tax refund', 'Unemployment', 'Wages', 'Other income',
            'Cash advances and loans', 'Deposit', 'Investment and retirement funds', 'Savings', 'Account transfer', 'Other transfer in',
            'Withdrawal', 'Other transfer out', 'Car payment', 'Credit card payment', 'Personal loan payment', 'Mortgage payment',
            'Student loan payment', 'Other payment', 'Atm fees', 'Foreign transaction fees', 'Insufficient funds', 'Interest charge',
            'Overdraft fees', 'Other bank fees', 'Casinos and gambling', 'Music and audio', 'Sporting events amusement parks and museums',
            'Tv and movies', 'Video games', 'Other entertainment', 'Beer wine and liquor', 'Coffee', 'Fast food', 'Groceries',
            'Restaurant', 'Vending machines', 'Other food and drink', 'Bookstores and newsstands', 'Clothing and accessories',
            'Convenience stores', 'Department stores', 'Discount stores', 'Electronics', 'Gifts and novelties', 'Office supplies',
            'Online marketplaces', 'Pet supplies', 'Sporting goods', 'Superstores', 'Tobacco and vape', 'Other general merchandise',
            'Furniture', 'Hardware', 'Repair and maintenance', 'Security', 'Other home improvement', 'Dental care', 'Eye care',
            'Nursing care', 'Pharmacies and supplements', 'Primary care', 'Veterinary services', 'Other medical',
            'Gyms and fitness centers', 'Hair and beauty', 'Laundry and dry cleaning', 'Other personal care',
            'Accounting and financial planning', 'Automotive', 'Childcare', 'Consulting and legal', 'Education', 'Insurance',
            'Postage and shipping', 'Storage', 'Other general services', 'Donations', 'Government departments and agencies',
            'Tax payment', 'Other government and non profit', 'Bikes and scooters', 'Gas', 'Parking', 'Public transit',
            'Taxis and ride shares', 'Tolls', 'Other transportation', 'Flights', 'Lodging', 'Rental cars', 'Other travel',
            'Gas and electricity', 'Internet and cable', 'Rent', 'Sewage and waste management', 'Telephone', 'Water', 'Other utilities', 'Other'];

        foreach ($names as $name) {
            $hit = $matcher->suggestByMeaning($name);
            if ($hit !== null) {
                $this->assertSame(
                    CategorySynonyms::conceptForFeedName(CategoryMatcher::normalize($name)),
                    CategorySynonyms::conceptFor(CategoryMatcher::normalize($hit->name)),
                    "\"{$name}\" reached \"{$hit->name}\"",
                );
            }
        }

        $expected = ['Taxis and ride shares' => 'Public Transportation', 'Fast food' => 'Restaurants', 'Flights' => 'Travel',
            'Dental care' => 'Medical & Dental', 'Tax payment' => 'Taxes', 'Savings' => 'Transfer to Savings', 'Account transfer' => null,
            'Gifts and novelties' => null, 'Gas' => null];
        foreach ($expected as $name => $category) {
            $this->assertSame($category, $matcher->suggestByMeaning($name)?->name, $name);
        }
    }

    /** @return list<array{name: string, group_name: string}> */
    private static function samplePool(): array
    {
        return (require __DIR__.'/../../config/finuoso.php')['sample_categories'];
    }

    private function matcherForSamplePool(): CategoryMatcher
    {
        $categories = new Collection;

        foreach (array_values(self::samplePool()) as $index => $row) {
            $category = new Category;
            $category->id = $index + 1;
            $category->name = $row['name'];
            $categories->push($category);
        }

        return new CategoryMatcher($categories);
    }
}
