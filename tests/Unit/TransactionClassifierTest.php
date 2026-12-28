<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\MerchantLabel;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CategoryMatcher;
use App\Support\MerchantNormalizer;
use App\Support\MerchantSuggestion;
use App\Support\TransactionClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionClassifierTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
    }

    /**
     * @param  array<string, string>  $aliases  raw alias => category name
     */
    private function classifier(array $categories, array $aliases = [], bool $withHistory = false): TransactionClassifier
    {
        $models = collect($categories)->map(fn (string $name) => Category::factory()
            ->for($this->user)->create(['name' => $name]));

        $aliasMap = [];
        foreach ($aliases as $alias => $target) {
            $aliasMap[CategoryMatcher::normalize($alias)] = $models->firstWhere('name', $target)->id;
        }

        $matcher = new CategoryMatcher($models, $aliasMap);

        return $withHistory
            ? TransactionClassifier::forUser($this->user->id, $matcher)
            : new TransactionClassifier($matcher);
    }

    private function categoryNamed(string $name): Category
    {
        return Category::query()->where('user_id', $this->user->id)->where('name', $name)->firstOrFail();
    }

    private function recordDecision(string $payee, string $categoryName, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            Transaction::factory()->for($this->account)->create([
                'user_id' => $this->user->id,
                'payee' => $payee,
                'category_id' => $this->categoryNamed($categoryName)->id,
                'amount' => -20.00,
            ]);
        }
    }

    public function test_the_bundled_table_resolves_a_merchant_onto_a_matching_category(): void
    {
        $classifier = $this->classifier(['Groceries']);

        $suggestion = $classifier->suggest('PUBLIX #3611', null, -84.20);

        $this->assertSame(MerchantLabel::Groceries, $suggestion?->label);
        $this->assertSame($this->categoryNamed('Groceries')->id, $suggestion?->categoryId);
        $this->assertSame(MerchantSuggestion::VIA_MERCHANT, $suggestion?->via);
    }

    public function test_a_label_reaches_a_differently_named_category_through_an_alias(): void
    {
        // The whole of the mapping question: the user calls it "Food", the
        // bundled table says "Groceries", and the alias is what joins them.
        $classifier = $this->classifier(['Food'], ['Groceries' => 'Food']);

        $suggestion = $classifier->suggest('PUBLIX #3611', null, -84.20);

        $this->assertSame($this->categoryNamed('Food')->id, $suggestion?->categoryId);
    }

    public function test_a_recognised_merchant_with_no_mapping_still_reports_its_label(): void
    {
        // Not the same as an unknown merchant: this one is fixable from the
        // standard-categories card, and the preview says so.
        $classifier = $this->classifier(['Rent']);

        $suggestion = $classifier->suggest('PUBLIX #3611', null, -84.20);

        $this->assertSame(MerchantLabel::Groceries, $suggestion?->label);
        $this->assertNull($suggestion?->categoryId);
        $this->assertFalse($suggestion?->isResolved());
    }

    public function test_an_unknown_merchant_yields_nothing_at_all(): void
    {
        $classifier = $this->classifier(['Groceries']);

        $this->assertNull($classifier->suggest('BRYANS CORNER SHOP LTD', null, -12.00));
    }

    public function test_the_users_own_history_outranks_the_bundled_table(): void
    {
        $classifier = $this->classifier(['Groceries', 'Household'], withHistory: false);
        $this->recordDecision('PUBLIX #3611', 'Household', times: 2);

        // Rebuild so the history is read after the decisions exist.
        $classifier = $this->classifier([], withHistory: true);

        $suggestion = $classifier->suggest('PUBLIX #7788', null, -84.20);

        $this->assertSame($this->categoryNamed('Household')->id, $suggestion?->categoryId);
        $this->assertSame(MerchantSuggestion::VIA_HISTORY, $suggestion?->via);
    }

    public function test_history_refuses_to_break_a_tie(): void
    {
        $this->classifier(['Groceries', 'Household']);
        $this->recordDecision('TRADER JOES', 'Groceries', times: 2);
        $this->recordDecision('TRADER JOES', 'Household', times: 2);

        $history = TransactionClassifier::historyFor($this->user->id);

        $this->assertArrayNotHasKey('trader joes', $history);
    }

    public function test_history_ignores_uncategorized_rows(): void
    {
        $this->classifier(['Groceries']);
        Transaction::factory()->for($this->account)->create([
            'user_id' => $this->user->id, 'payee' => 'PUBLIX', 'category_id' => null, 'amount' => -10.00,
        ]);

        $this->assertSame([], TransactionClassifier::historyFor($this->user->id));
    }

    public function test_an_income_label_is_withheld_when_the_money_went_out(): void
    {
        // The direction guard. "ADOBE INC PAYROLL" reads as Income in the
        // bundled table; charged rather than received, it is not a paycheck,
        // and offering one against a payment is the loudest way to be wrong.
        $classifier = $this->classifier(['Paycheck']);

        $this->assertNull($classifier->suggest('ADOBE INC PAYROLL', null, -1500.00));
        $this->assertNotNull($classifier->suggest('ADOBE INC PAYROLL', null, 1500.00));
    }

    public function test_an_expense_label_survives_money_arriving(): void
    {
        // The mirror case is an ordinary refund, so the guard stays one-sided.
        $classifier = $this->classifier(['Groceries']);

        $suggestion = $classifier->suggest('PUBLIX #3611', null, 12.40);

        $this->assertSame($this->categoryNamed('Groceries')->id, $suggestion?->categoryId);
    }

    public function test_a_longer_merchant_phrase_beats_the_one_it_starts_with(): void
    {
        $classifier = $this->classifier(['Subscription']);

        $this->assertSame(
            MerchantLabel::Subscription,
            $classifier->suggest('GOOGLE CLOUD.COM', null, -60.00)?->label,
        );
    }

    public function test_a_descriptor_with_nothing_in_it_yields_nothing(): void
    {
        $classifier = $this->classifier(['Groceries']);

        $this->assertNull($classifier->suggest('#4567', null, -10.00));
    }

    public function test_every_label_declares_a_cash_flow(): void
    {
        $this->assertSame(CashFlow::Income, MerchantLabel::Income->cashFlow());
        $this->assertSame(CashFlow::Transfer, MerchantLabel::Transfer->cashFlow());
        $this->assertSame(CashFlow::Expense, MerchantLabel::Groceries->cashFlow());
    }

    /**
     * The concept path: the table knows the merchant, the label points at
     * nothing the user mapped, and "Dining Out" means the same as
     * "Restaurants". Reported as its own tier, because it is two inferences
     * stacked and must not wear the badge an authored mapping wears.
     */
    public function test_a_label_reaches_a_synonymous_category_with_no_mapping(): void
    {
        $classifier = $this->classifier(['Dining Out', 'Groceries']);

        $suggestion = $classifier->suggest('CHIPOTLE 2841', null, -12.40);

        $this->assertNotNull($suggestion);
        $this->assertSame(MerchantLabel::Restaurants, $suggestion->label);
        $this->assertSame('Dining Out', Category::find($suggestion->categoryId)?->name);
        $this->assertSame(MerchantSuggestion::VIA_MERCHANT_CONCEPT, $suggestion->via);
    }

    /**
     * An authored mapping still outranks the concept map and keeps the stronger
     * tier's name, so the badge on the preview goes on saying which of the two
     * actually answered.
     */
    public function test_an_authored_mapping_outranks_the_concept_tier(): void
    {
        $classifier = $this->classifier(['Dining Out', 'Eating Out'], ['Restaurants' => 'Eating Out']);

        $suggestion = $classifier->suggest('CHIPOTLE 2841', null, -12.40);

        $this->assertSame('Eating Out', Category::find($suggestion->categoryId)?->name);
        $this->assertSame(MerchantSuggestion::VIA_MERCHANT, $suggestion->via);
    }

    /**
     * The merchant path takes a concept answer and refuses a merely fuzzy one.
     * "Restaurant Supply" is one containment away from the Restaurants label and
     * has nothing to do with eating out; a spelling coincidence against one of
     * seventeen fixed strings is not evidence about a payee.
     */
    public function test_the_merchant_path_refuses_a_fuzzy_only_match(): void
    {
        $classifier = $this->classifier(['Restaurant Supply', 'Groceries']);

        $suggestion = $classifier->suggest('CHIPOTLE 2841', null, -12.40);

        // The label survives so the preview can still say "we knew this
        // merchant, you have nothing mapped to it" — that is a fixable problem
        // and a different one from not knowing the merchant at all.
        $this->assertSame(MerchantLabel::Restaurants, $suggestion?->label);
        $this->assertNull($suggestion->categoryId);
        $this->assertSame(MerchantSuggestion::VIA_MERCHANT, $suggestion->via);
    }

    public function test_a_payment_app_payment_to_a_person_is_not_guessed(): void
    {
        // The bundled table carries first names as Transfer, and the lead-in
        // strip reduces the descriptor to the name — which made every Zelle
        // payment to an Andrew a Transfer, rent and birthday present alike.
        $classifier = $this->classifier(['Transfer'], ['Transfer' => 'Transfer']);
        $this->assertSame(MerchantLabel::Transfer, $classifier->suggest('ANDREW SMITH', null, -40.00)?->label);

        $suggestion = $classifier->suggest('ZELLE PAYMENT TO ANDREW SMITH 19238', null, -40.00);

        $this->assertSame(MerchantSuggestion::VIA_PEER, $suggestion?->via);
        $this->assertNull($suggestion->categoryId);
        $this->assertNull($suggestion->label);
    }

    public function test_a_card_payment_is_not_guessed_until_the_user_has_filed_one(): void
    {
        $classifier = $this->classifier(['Transfer to Savings', 'Credit Cards']);
        foreach (['AUTOMATIC PAYMENT - THANK', 'Payment Thank You - Web', 'CREDIT CARD 3333 PAYMENT *//'] as $payee) {
            $this->assertNull($classifier->suggest($payee, null, 2078.50), $payee);
        }

        $this->recordDecision('AUTOMATIC PAYMENT - THANK', 'Credit Cards');
        $suggestion = $this->classifier([], withHistory: true)->suggest('AUTOMATIC PAYMENT - THANK', null, 2078.50);

        $this->assertSame($this->categoryNamed('Credit Cards')->id, $suggestion?->categoryId);
        $this->assertSame(MerchantSuggestion::VIA_HISTORY, $suggestion?->via);
    }

    public function test_the_transfer_label_does_not_mean_savings(): void
    {
        // A loan app is a Transfer in the bundled table, and not money saved.
        $suggestion = $this->classifier(['Transfer to Savings'])->suggest('KLARNA PAYMENT', null, -40.00);
        $this->assertSame(MerchantLabel::Transfer, $suggestion?->label);
        $this->assertNull($suggestion->categoryId);

        $this->assertNotNull($this->classifier(['Transfers'])->suggest('KLARNA PAYMENT', null, -40.00)?->categoryId);
    }

    public function test_a_recipient_the_user_has_filed_before_is_still_suggested(): void
    {
        $this->classifier(['Rent', 'Gifts']);
        $this->recordDecision('Zelle payment to Jane Doe 55120', 'Rent', times: 2);
        $classifier = $this->classifier([], withHistory: true);

        $suggestion = $classifier->suggest('ZELLE PAYMENT TO JANE DOE 91873', null, -950.00);

        $this->assertSame($this->categoryNamed('Rent')->id, $suggestion?->categoryId);
        $this->assertSame(MerchantSuggestion::VIA_HISTORY, $suggestion?->via);
    }

    public function test_a_payment_app_row_naming_nobody_does_not_learn_from_history(): void
    {
        // Its key is the app itself, so one past choice would otherwise be
        // offered for every payment the app ever makes.
        $this->classifier(['Dining Out']);
        $this->recordDecision('VENMO PAYMENT 1023456789 WEB ID: 3264681992', 'Dining Out', times: 3);
        $classifier = $this->classifier([], withHistory: true);

        $suggestion = $classifier->suggest('VENMO PAYMENT 1099887766 WEB ID: 3264681992', null, -25.00);

        $this->assertSame(MerchantSuggestion::VIA_PEER, $suggestion?->via);
        $this->assertNull($suggestion->categoryId);
    }

    public function test_money_arriving_and_purchases_through_the_app_are_untouched(): void
    {
        $classifier = $this->classifier(['Salary'], ['Income' => 'Salary']);

        // The table's inbound answer stands.
        $this->assertSame(MerchantLabel::Income, $classifier->suggest('ZELLE PAYMENT FROM JANE DOE', null, 200.00)?->label);
        // A shop paid through the app is a shop.
        $this->assertFalse(MerchantNormalizer::isPeerPayment('VENMO *BLUE BOTTLE'));
    }

    public function test_each_recipient_keys_apart_and_consistently(): void
    {
        $normalizer = MerchantNormalizer::class;

        $this->assertSame('jane doe', $normalizer::peerRecipient('ZELLE PAYMENT TO JANE DOE 19238'));
        $this->assertSame('jane doe', $normalizer::peerRecipient('Zelle payment to Jane Doe 55120'));
        $this->assertSame('bob lee', $normalizer::peerRecipient('VENMO PAYMENT TO BOB LEE'));
        $this->assertSame('', $normalizer::peerRecipient('VENMO PAYMENT 1023456789 WEB ID: 3264681992'));
        $this->assertTrue($normalizer::isPeerPayment('CASH APP*JANE DOE*'));
        $this->assertFalse($normalizer::isPeerPayment('PUBLIX #3611'));
    }
}
