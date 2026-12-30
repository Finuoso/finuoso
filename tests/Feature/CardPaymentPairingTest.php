<?php

namespace Tests\Feature;

use App\BankSync\SuggestionReview;
use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\RefusedTransferPair;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\CardPaymentPairing;
use App\Services\TransactionSummaryService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The card-payment rule in docs/transfer-rules.md: what is offered, and what each answer writes. */
class CardPaymentPairingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $checking;

    private Account $visa;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', false);
        $this->user = $this->signIn();
        $this->checking = $this->account('Checking', AccountType::Checking);
        $this->visa = $this->account('Everyday Visa', AccountType::CreditCard);
    }

    private function account(string $name, AccountType $type): Account
    {
        return Account::factory()->for($this->user)->create(['name' => $name, 'type' => $type, 'active' => true]);
    }

    private function row(Account $account, string $date, string $payee, float $amount, array $more = []): Transaction
    {
        return Transaction::factory()->for($account->user)->for($account)
            ->create(['date' => $date, 'payee' => $payee, 'amount' => $amount, 'category_id' => null, 'memo' => null, 'source' => TransactionSource::Sync, ...$more]);
    }

    /** @return array{Transaction, Transaction} */
    private function payment(array $out = [], array $in = []): array
    {
        return [
            $this->row($this->checking, '2026-03-10', 'CITI AUTOPAY PAYMENT', -214.50, $out),
            $this->row($this->visa, '2026-03-12', 'PAYMENT THANK YOU', 214.50, $in),
        ];
    }

    /** @return list<string> */
    private function offered(Account $account): array
    {
        return app(CardPaymentPairing::class)->offers($account)->map->token->all();
    }

    private function answer(Account $account, string $token, string $action)
    {
        return $this->post("/accounts/{$account->id}/suggestions", [
            'payments' => [$token => ['action' => $action]], 'reviewed_through' => now()->toIso8601String(),
        ])->assertSessionHasNoErrors();
    }

    public function test_both_ledgers_offer_the_payment_and_linking_makes_it_a_transfer(): void
    {
        [$out, $in] = $this->payment();
        $token = $out->id.'-'.$in->id;

        foreach ([$this->checking, $this->visa] as $account) {
            $this->assertSame([$token], $this->offered($account));
            $this->get("/accounts/{$account->id}/ledger")->assertOk()
                ->assertSee('1 card payment');
        }
        $this->assertSame([], $this->offered($this->account('Savings', AccountType::Savings)));

        $this->answer($this->visa, $token, SuggestionReview::USE)->assertSessionHas('status', 'Linked 1 card payment.');

        $this->assertSame($in->id, $out->fresh()->transfer_id);
        $this->assertSame($out->id, $in->fresh()->transfer_id);
        // Each side reads as its bank wrote it.
        $this->assertSame(['CITI AUTOPAY PAYMENT', '2026-03-10'], [$out->fresh()->payee, $out->fresh()->date->toDateString()]);
        $this->assertSame(['PAYMENT THANK YOU', '2026-03-12'], [$in->fresh()->payee, $in->fresh()->date->toDateString()]);
        $this->assertSame([], $this->offered($this->checking));
    }

    #[DataProvider('misses')]
    public function test_what_is_not_offered(array $out, array $in): void
    {
        $this->payment($out, $in);
        $this->assertSame([], $this->offered($this->checking));
    }

    public static function misses(): array
    {
        return [
            'a cent apart' => [['amount' => -214.49], []],
            'six days apart' => [['date' => '2026-03-06'], []],
            'neither side reads as a payment' => [['payee' => 'CORNER GROCER'], ['payee' => 'CORNER GROCER REFUND']],
        ];
    }

    public function test_one_side_reading_as_a_payment_is_enough_whatever_the_source(): void
    {
        [$out, $in] = $this->payment(['payee' => 'Visa', 'source' => TransactionSource::Manual], ['source' => TransactionSource::Manual, 'date' => '2026-03-15']);
        $this->assertSame([$out->id.'-'.$in->id], $this->offered($this->checking));
    }

    /** A bank that files the row for us settles it, whatever the wording. */
    public function test_the_banks_own_category_counts_as_reading_like_a_payment(): void
    {
        [$out, $in] = $this->payment(['payee' => 'WEB 0099812'], ['payee' => 'MISC 4411']);
        $this->assertSame([], $this->offered($this->checking));

        $connection = new BankConnection(['provider' => 'fake']);
        $connection->credentials = ['token' => 'secret'];
        $connection->save();
        $feed = RemoteAccount::query()->forceCreate(['user_id' => $this->user->id, 'bank_connection_id' => $connection->id, 'external_id' => 'A1', 'name' => 'Checking']);
        (new RemoteTransaction)->forceFill([
            'user_id' => $this->user->id, 'remote_account_id' => $feed->id, 'external_id' => 'x1', 'posted_on' => '2026-03-10', 'transacted_on' => '2026-03-10', 'last_seen_at' => now(),
            'amount' => -214.50, 'payee' => 'WEB 0099812', 'category_hint' => 'Credit card payment',
            'state' => RemoteTransactionState::Written, 'transaction_id' => $out->id,
        ])->save();

        $this->assertSame([$out->id.'-'.$in->id], $this->offered($this->checking));
    }

    public function test_a_row_already_linked_or_split_is_left_alone(): void
    {
        [$out] = $this->payment();
        TransactionSplit::factory()->count(2)->create(['transaction_id' => $out->id, 'amount' => -107.25]);
        $this->assertSame([], $this->offered($this->checking));

        $out->splits()->delete();
        $this->assertCount(1, $this->offered($this->checking));
        $savings = $this->account('Savings', AccountType::Savings);
        $peer = $this->row($savings, '2026-03-10', 'Transfer', 214.50, ['transfer_id' => $out->id]);
        $out->update(['transfer_id' => $peer->id]);
        $this->assertSame([], $this->offered($this->checking));
    }

    /** A mortgage is owed money too, and its own payments are left for later. */
    public function test_only_a_payment_onto_a_card_from_an_account_that_is_not_a_debt(): void
    {
        $loan = $this->account('Mortgage', AccountType::Loan);
        $this->row($this->checking, '2026-03-10', 'CREDIT CARD PAYMENT', -900);
        $this->row($loan, '2026-03-10', 'PAYMENT THANK YOU', 900);
        $this->row($loan, '2026-03-10', 'CREDIT CARD PAYMENT', -50);
        $this->row($this->visa, '2026-03-10', 'PAYMENT THANK YOU', 50);

        foreach ([$this->checking, $loan, $this->visa] as $account) {
            $this->assertSame([], $this->offered($account));
        }
    }

    /** The grocery bill that happened to cost the same loses to the row that says what it is. */
    public function test_the_better_match_wins_and_a_tie_offers_nothing(): void
    {
        [$out, $in] = $this->payment();
        $this->row($this->checking, '2026-03-12', 'CORNER GROCER', -214.50);
        $this->assertSame([$out->id.'-'.$in->id], $this->offered($this->checking));

        // Two cards paid the same amount in one week: nobody can say which is which.
        $travel = $this->account('Travel Card', AccountType::CreditCard);
        $this->row($travel, '2026-03-11', 'PAYMENT THANK YOU', 214.50);
        $this->row($this->checking, '2026-03-11', 'AMEX EPAYMENT ACH PMT', -214.50);
        foreach ([$this->checking, $this->visa, $travel] as $account) {
            $this->assertSame([], $this->offered($account));
        }
    }

    public function test_another_users_rows_never_pair(): void
    {
        $theirs = Account::factory()->create(['type' => AccountType::Checking]);
        $out = $this->row($theirs, '2026-03-10', 'CITI AUTOPAY PAYMENT', -214.50);
        $in = $this->row($this->visa, '2026-03-12', 'PAYMENT THANK YOU', 214.50);

        $this->assertSame([], $this->offered($this->visa));
        $this->assertFalse(app(TransferService::class)->link($out, $in));
        $this->post("/accounts/{$theirs->id}/suggestions", ['payments' => [$out->id.'-'.$in->id => ['action' => 'use']]])->assertNotFound();
    }

    public function test_never_and_unlink_are_remembered_until_forgotten(): void
    {
        [$out, $in] = $this->payment();
        $token = $out->id.'-'.$in->id;

        $this->answer($this->checking, $token, SuggestionReview::SKIP);
        $this->assertSame([$token], $this->offered($this->visa));

        $this->answer($this->checking, $token, SuggestionReview::DISMISS)->assertSessionHas('status', 'Kept 1 pair separate.');
        $this->assertSame([], $this->offered($this->visa));

        $pair = RefusedTransferPair::sole();
        $this->get('/settings/import-mappings')->assertOk()->assertSee('Payments Kept Separate')->assertSee('CITI AUTOPAY PAYMENT');
        $this->delete("/refused-transfer-pairs/{$pair->id}")->assertRedirect('/settings/import-mappings');
        $this->assertSame([$token], $this->offered($this->visa));

        $this->answer($this->visa, $token, SuggestionReview::USE);
        $this->post("/transactions/{$in->id}/unlink")->assertRedirect();
        $this->assertSame([], $this->offered($this->checking));
        $this->assertSame([$out->id, $in->id], [RefusedTransferPair::sole()->out_transaction_id, RefusedTransferPair::sole()->in_transaction_id]);

        $this->signIn();
        $this->delete('/refused-transfer-pairs/'.RefusedTransferPair::sole()->id)->assertNotFound();
    }

    /** What the worksheet reads is the point: linking must not turn a payment into spending. */
    #[DataProvider('categories')]
    public function test_the_category_linking_leaves(?string $paying, ?string $card, ?string $left, string $starts, array $before, array $after): void
    {
        $categories = collect(['Card payment', 'Other'])->mapWithKeys(fn (string $name) => [
            $name => Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => CashFlow::Expense]),
        ]);
        [$out, $in] = $this->payment(['category_id' => $categories->get($paying)?->id], ['category_id' => $categories->get($card)?->id]);
        $token = $out->id.'-'.$in->id;
        $totals = fn () => collect((new TransactionSummaryService)->totalsForYear(2026))
            ->mapWithKeys(fn ($total, $key) => [$categories->first(fn ($c) => $key === $c->id.'_3')->name => $total])->all();

        $this->assertEqualsCanonicalizing($before, $totals());
        $html = $this->get("/accounts/{$this->checking->id}/ledger")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="payment-'.$token.'-'.$starts.'"\s+checked/', $html);
        $this->assertSame($card !== null, str_contains($html, 'Linking clears '.$card));

        $this->answer($this->checking, $token, SuggestionReview::USE);

        $this->assertSame($categories->get($left)?->id, $out->fresh()->category_id);
        $this->assertNull($in->fresh()->category_id);
        $this->assertSame($after, $totals());
    }

    public static function categories(): array
    {
        return [
            'none' => [null, null, null, 'use', [], []],
            'the paying side only' => ['Card payment', null, 'Card payment', 'use', ['Card payment' => '214.50'], ['Card payment' => '214.50']],
            'the same on both' => ['Card payment', 'Card payment', null, 'skip', [], []],
            'one on each' => ['Card payment', 'Other', 'Card payment', 'skip', ['Card payment' => '214.50', 'Other' => '-214.50'], ['Card payment' => '214.50']],
            'the card side only' => [null, 'Other', null, 'skip', ['Other' => '-214.50'], []],
        ];
    }

    /** A row changed after the dialog was drawn is no longer the pair it showed. */
    public function test_an_answer_about_a_pair_that_changed_writes_nothing(): void
    {
        [$out, $in] = $this->payment();
        $out->update(['amount' => -200]);

        $this->answer($this->checking, $out->id.'-'.$in->id, SuggestionReview::USE)->assertSessionHas('status', 'Nothing changed.');

        $this->assertNull($in->fresh()->transfer_id);
    }
}
