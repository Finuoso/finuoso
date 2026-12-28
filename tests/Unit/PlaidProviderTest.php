<?php

namespace Tests\Unit;

use App\BankSync\BankSyncer;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderCredentialGone;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\Providers\Plaid\PlaidProvider;
use App\Enums\AccountType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProviderContractTests;
use Tests\TestCase;

/**
 * The Plaid adapter against recorded response shapes (the sandbox's, read
 * 2026-12-23) — never the network. The sign flips are the part a mistake
 * would cost most: Plaid's money out is positive, and so is what a card owes.
 */
class PlaidProviderTest extends TestCase
{
    use ProviderContractTests;

    private const SECRET = ['access_token' => 'access-sandbox-0000-1111', 'item_id' => 'item-1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00'));
        config()->set('finuoso.bank_sync.providers.plaid', [
            'enabled' => true, 'client_id' => 'client-abc', 'secret' => 'secret-xyz', 'env' => 'sandbox',
        ]);
        Sleep::fake();
    }

    protected function contractProvider(): BankDataProvider
    {
        return new PlaidProvider;
    }

    protected function contractClaimInput(): array
    {
        return ['public_token' => 'public-sandbox-1234abcd-0000', 'institution' => 'First Platypus Bank'];
    }

    protected function fakeContractClaim(): void
    {
        Http::fake([
            'sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'access-sandbox-new', 'item_id' => 'item-new']),
            'sandbox.plaid.com/transactions/get' => Http::response($this->fixture()),
        ]);
    }

    protected function contractSecret(): array
    {
        return self::SECRET;
    }

    protected function fakeContractFetch(): void
    {
        Http::fake(['sandbox.plaid.com/transactions/get' => Http::response($this->fixture())]);
    }

    protected function contractHosts(): array
    {
        return ['sandbox.plaid.com'];
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/plaid/transactions-get.json')), true);
    }

    private function error(string $type, string $code, int $status = 400): array
    {
        return [Http::response(['error_type' => $type, 'error_code' => $code, 'error_message' => 'access-sandbox-0000-1111 is bad', 'display_message' => null], $status)];
    }

    public function test_it_is_configured_only_with_both_keys_and_a_known_environment(): void
    {
        $this->assertTrue((new PlaidProvider)->isConfigured());

        config()->set('finuoso.bank_sync.providers.plaid.secret', '');
        $this->assertFalse((new PlaidProvider)->isConfigured());

        config()->set('finuoso.bank_sync.providers.plaid.secret', 'secret-xyz');
        config()->set('finuoso.bank_sync.providers.plaid.env', 'development');
        $this->assertFalse((new PlaidProvider)->isConfigured(), 'Plaid retired its development environment');
    }

    public function test_money_out_is_negative_and_a_cards_balance_is_owed(): void
    {
        $this->fakeContractFetch();
        $result = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now());

        $rows = collect($result->transactions)->keyBy('externalId');
        $this->assertSame(-6.33, $rows['txn-uber']->amount);
        $this->assertSame(2500.0, $rows['txn-payroll']->amount);
        $this->assertSame(-42.1, $rows['txn-grocer-pending']->amount);

        $accounts = collect($result->accounts)->keyBy('externalId');
        $this->assertSame(110.0, $accounts['acc-checking']->balance);
        $this->assertSame(100.0, $accounts['acc-checking']->availableBalance);
        $this->assertSame(-410.0, $accounts['acc-card']->balance);
        // A card's available figure is credit left, not money.
        $this->assertSame(-410.0, $accounts['acc-card']->availableBalance);
        $this->assertSame('First Platypus Bank', $accounts['acc-card']->institution);
        $this->assertSame('USD', $accounts['acc-card']->currency);
        $this->assertTrue($accounts['acc-card']->balanceAsOf->equalTo(CarbonImmutable::now()));
    }

    /** The pairs First Platypus Bank sent in the sandbox on 2026-12-27, and a few it does not. */
    public function test_an_accounts_type_is_plaids_not_a_guess_at_its_name(): void
    {
        $expected = [
            'depository/checking' => AccountType::Checking,
            'depository/cash management' => AccountType::Checking,
            'depository/savings' => AccountType::Savings,
            'depository/cd' => AccountType::Savings,
            'depository/money market' => AccountType::Savings,
            'depository/hsa' => AccountType::Other,
            'investment/hsa' => AccountType::Other,
            'credit/credit card' => AccountType::CreditCard,
            'investment/ira' => AccountType::Investment,
            'investment/401k' => AccountType::Investment,
            'loan/student' => AccountType::Loan,
            'loan/mortgage' => AccountType::Loan,
            'loan/auto' => AccountType::Loan,
            'loan/home equity' => AccountType::Loan,
            'something new/thing' => null,
        ];
        $answer = $this->fixture();
        $answer['accounts'] = collect($expected)->keys()->map(function (string $pair) {
            [$type, $subtype] = explode('/', $pair);

            return ['account_id' => $pair, 'name' => 'Account', 'type' => $type, 'subtype' => $subtype,
                'balances' => ['current' => 100, 'available' => null, 'iso_currency_code' => 'USD']];
        })->all();
        Http::fake(['*/transactions/get' => Http::response($answer)]);

        $accounts = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now())->accounts;

        $this->assertSame($expected, collect($accounts)->mapWithKeys(fn ($a) => [$a->externalId => $a->type])->all());
        $owed = collect($accounts)->keyBy('externalId');
        $this->assertSame(-100.0, $owed['loan/home equity']->balance);
        $this->assertSame(100.0, $owed['depository/cd']->balance);
    }

    /**
     * Plaid documents a card payment and a refund as negative. Its sandbox sends
     * "AUTOMATIC PAYMENT - THANK" as +2078.50 (read 2026-12-27), which is the
     * sandbox's data and not a reason to flip a card's signs: that would turn
     * every real payment into a charge.
     */
    public function test_a_card_payment_and_a_refund_are_inflows_and_a_purchase_is_an_outflow(): void
    {
        $row = fn (string $id, float $amount, string $name) => ['transaction_id' => $id, 'account_id' => 'acc-card',
            'amount' => $amount, 'date' => '2026-12-20', 'name' => $name, 'merchant_name' => null, 'pending' => false];
        $answer = $this->fixture();
        $answer['transactions'] = [$row('buy', 500, 'KFC'), $row('pay', -2078.5, 'AUTOMATIC PAYMENT - THANK'), $row('refund', -40, 'KFC')];
        $answer['total_transactions'] = 3;
        Http::fake(['*/transactions/get' => Http::response($answer)]);

        $rows = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now())->transactions;

        $this->assertSame(['buy' => -500.0, 'pay' => 2078.5, 'refund' => 40.0], collect($rows)->mapWithKeys(fn ($t) => [$t->externalId => $t->amount])->all());
    }

    public function test_a_merchant_cut_from_inside_a_word_is_not_the_payee(): void
    {
        $row = fn (string $id, string $name, ?string $merchant, string $confidence) => ['transaction_id' => $id, 'account_id' => 'acc-card',
            'amount' => 1, 'date' => '2026-12-20', 'name' => $name, 'merchant_name' => $merchant, 'pending' => false,
            'counterparties' => $merchant === null ? [] : [['name' => $merchant, 'type' => 'merchant', 'confidence_level' => $confidence]]];
        $answer = $this->fixture();
        $answer['transactions'] = [
            // As the sandbox sent it, 2026-12-27.
            $row('fragment', 'SparkFun', 'FUN', 'LOW'),
            $row('sure', 'PAYPALNETFLIX', 'Netflix', 'VERY_HIGH'),
            $row('start', 'NETFLIXCOM', 'Netflix', 'LOW'),
            $row('word', 'Uber 072515 SF**POOL**', 'Uber', 'LOW'),
            $row('elsewhere', 'Dd Doordash Burgerkin', 'Burger King', 'LOW'),
        ];
        $answer['total_transactions'] = 5;
        Http::fake(['*/transactions/get' => Http::response($answer)]);

        $rows = collect((new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now())->transactions)->keyBy('externalId');

        $this->assertSame(['SparkFun', 'Netflix', 'Netflix', 'Uber', 'Burger King'], $rows->pluck('payee')->values()->all());
        $this->assertNull($rows['fragment']->memo);
    }

    public function test_dates_payee_memo_and_category_hint(): void
    {
        $this->fakeContractFetch();
        $rows = collect((new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now())->transactions)->keyBy('externalId');

        $uber = $rows['txn-uber'];
        $this->assertSame('2026-12-23', $uber->postedOn->toDateString());
        $this->assertSame('2026-12-22', $uber->transactedOn->toDateString());
        $this->assertSame('Uber', $uber->payee);
        $this->assertSame('Uber 072515 SF**POOL**', $uber->memo);
        $this->assertSame('Taxis and ride shares', $uber->categoryHint);

        $this->assertSame('PAYROLL DEPOSIT', $rows['txn-payroll']->payee);
        $this->assertNull($rows['txn-payroll']->memo);
        $this->assertSame('Wages', $rows['txn-payroll']->categoryHint);

        $pending = $rows['txn-grocer-pending'];
        $this->assertTrue($pending->pending);
        $this->assertNull($pending->postedOn);
        $this->assertSame('Groceries', $pending->categoryHint);

        // Reported as absent, never thrown: the engine keeps it out of a ledger.
        $this->assertTrue($rows['txn-bad-date']->pending);
        $this->assertNull($rows['txn-bad-date']->postedOn);
    }

    public function test_a_window_is_read_page_by_page_with_the_apps_keys(): void
    {
        $first = $this->fixture();
        $first['total_transactions'] = 5;
        $second = [...$this->fixture(), 'total_transactions' => 5, 'transactions' => [[
            'transaction_id' => 'txn-page-2', 'account_id' => 'acc-checking', 'amount' => 1, 'date' => '2026-12-02', 'pending' => false, 'name' => 'Second page',
        ]]];
        Http::fake(['sandbox.plaid.com/transactions/get' => Http::sequence()->push($first)->push($second)]);

        $result = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-23'));

        $this->assertCount(5, $result->transactions);
        Http::assertSent(fn (Request $r) => $r['options']['offset'] === 4
            && $r['client_id'] === 'client-abc' && $r['secret'] === 'secret-xyz'
            && $r['access_token'] === self::SECRET['access_token']
            && $r['start_date'] === '2026-12-01' && $r['end_date'] === '2026-12-23');
    }

    /** A page of the fixture's answer with the given total and rows. */
    private function page(int $total, ?array $transactions = null): array
    {
        $answer = $this->fixture();
        $answer['total_transactions'] = $total;
        if ($transactions !== null) {
            $answer['transactions'] = $transactions;
        }

        return $answer;
    }

    private function row(string $id): array
    {
        return ['transaction_id' => $id, 'account_id' => 'acc-checking', 'amount' => 1, 'date' => '2026-12-02', 'pending' => false, 'name' => $id];
    }

    public function test_a_read_whose_total_moves_between_pages_starts_again_from_the_top(): void
    {
        // Five rows when the read began; one dropped before page two, which
        // moved every later row up across the page edge.
        Http::fake(['sandbox.plaid.com/transactions/get' => Http::sequence()
            ->push($this->page(5))
            ->push($this->page(4, []))
            ->push($this->page(4))]);

        $result = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-23'));

        $this->assertCount(4, $result->transactions);
        $this->assertSame([], $result->warnings);
        $offsets = collect(Http::recorded())->map(fn ($pair) => $pair[0]['options']['offset'])->all();
        $this->assertSame([0, 4, 0], $offsets, 'the second read starts at the first row again');
    }

    public function test_a_read_that_keeps_moving_keeps_what_its_last_pass_found_once_each_and_says_so(): void
    {
        // Every pass finds a row added by its second page, which also repeats
        // the last row of the first page that the addition pushed down.
        $sequence = Http::sequence();
        foreach (range(1, 3) as $pass) {
            $sequence->push($this->page(5))->push($this->page(6, [$this->row('txn-bad-date'), $this->row("txn-new-{$pass}")]));
        }
        Http::fake(['sandbox.plaid.com/transactions/get' => $sequence]);

        $result = (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-23'));

        Http::assertSentCount(6);
        $ids = collect($result->transactions)->pluck('externalId')->sort()->values()->all();
        $this->assertSame(['txn-bad-date', 'txn-grocer-pending', 'txn-new-3', 'txn-payroll', 'txn-uber'], $ids, 'the last pass, a repeated row once');
        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('still changing', $result->warnings[0]);
    }

    public function test_a_new_connection_gets_a_link_token_asking_for_transactions(): void
    {
        Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-sandbox-1', 'expiration' => '2026-12-23T19:00:00Z'])]);

        $this->assertSame(['token' => 'link-sandbox-1'], (new PlaidProvider)->widgetSession('42'));

        Http::assertSent(fn (Request $r) => $r['user'] === ['client_user_id' => '42']
            && $r['products'] === ['transactions']
            && ! isset($r['access_token']));
    }

    public function test_every_new_connection_asks_for_plaids_whole_two_years_but_a_first_sync_reads_initial_history_days(): void
    {
        Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-sandbox-1'])]);

        foreach ([30, 90, 400] as $days) {
            config()->set('finuoso.bank_sync.initial_history_days', $days);
            (new PlaidProvider)->widgetSession('42');
        }

        $asked = collect(Http::recorded())->map(fn ($pair) => $pair[0]['transactions'])->all();
        $this->assertSame(array_fill(0, 3, ['days_requested' => 730]), $asked, 'fixed when the bank is connected, so always the ceiling');

        config()->set('finuoso.bank_sync.initial_history_days', 90);
        $now = CarbonImmutable::parse('2026-12-23 15:00:00');
        $this->assertTrue(BankSyncer::historyFrom((new PlaidProvider)->capabilities(), $now)->equalTo($now->subDays(90)->startOfDay()),
            'a first sync still imports only initial_history_days');
    }

    public function test_a_repair_opens_update_mode_on_the_stored_access_token(): void
    {
        Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-sandbox-update'])]);

        (new PlaidProvider)->widgetSession('42', self::SECRET);

        Http::assertSent(fn (Request $r) => $r['access_token'] === self::SECRET['access_token'] && ! isset($r['products']));
    }

    public function test_a_claim_exchanges_the_public_token_and_waits_out_the_first_pull(): void
    {
        Http::fake([
            'sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'access-sandbox-new', 'item_id' => 'item-new']),
            'sandbox.plaid.com/transactions/get' => Http::sequence()
                ->pushResponse($this->error('ITEM_ERROR', 'PRODUCT_NOT_READY')[0])
                ->push($this->fixture()),
        ]);

        $grant = (new PlaidProvider)->claim($this->contractClaimInput());

        $this->assertSame(['access_token' => 'access-sandbox-new', 'item_id' => 'item-new'], $grant->secret);
        $this->assertSame('First Platypus Bank', $grant->label);
        Sleep::assertSleptTimes(1);
    }

    /** Update mode does not change the access token, so a repair keeps it once it works again. */
    public function test_a_repair_keeps_the_stored_secret_once_the_bank_answers(): void
    {
        Http::fake(['sandbox.plaid.com/accounts/get' => Http::response($this->fixture())]);

        $grant = (new PlaidProvider)->claim(['public_token' => 'public-sandbox-1234abcd-0000'], self::SECRET);

        $this->assertSame(self::SECRET, $grant->secret);
        $this->assertSame('First Platypus Bank', $grant->label);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'exchange'));
    }

    public function test_a_repair_the_bank_still_refuses_is_refused(): void
    {
        Http::fake(['sandbox.plaid.com/accounts/get' => $this->error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED')[0]]);

        $this->expectException(ProviderAuthFailed::class);
        (new PlaidProvider)->claim([], self::SECRET);
    }

    public function test_only_a_public_token_for_this_environment_passes_verification(): void
    {
        (new PlaidProvider)->verifyConnect(['public_token' => 'public-sandbox-1234abcd-0000'], 'nonce');

        foreach ([[], ['public_token' => 'public-production-1234abcd-0000'], ['public_token' => 'access-sandbox-1234abcd']] as $input) {
            try {
                (new PlaidProvider)->verifyConnect($input, 'nonce');
                $this->fail('Accepted '.json_encode($input));
            } catch (ProviderAuthFailed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, array{string, string, class-string, string}> */
    public static function errors(): array
    {
        return [
            'sign in again' => ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', ProviderAuthFailed::class, 'sign in again'],
            'gone at Plaid' => ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN', ProviderAuthFailed::class, 'Disconnect it'],
            'still gathering' => ['ITEM_ERROR', 'PRODUCT_NOT_READY', ProviderUnavailable::class, 'still gathering'],
            'slow down' => ['RATE_LIMIT_EXCEEDED', 'TRANSACTIONS_LIMIT', ProviderRateLimited::class, 'slow down'],
            'bank down' => ['INSTITUTION_ERROR', 'INSTITUTION_DOWN', ProviderUnavailable::class, 'not answering'],
            'our keys' => ['INVALID_INPUT', 'INVALID_API_KEYS', ProviderUnavailable::class, 'operator'],
            'anything else' => ['API_ERROR', 'INTERNAL_SERVER_ERROR', ProviderUnavailable::class, 'INTERNAL_SERVER_ERROR'],
        ];
    }

    #[DataProvider('errors')]
    public function test_plaids_errors_map_onto_the_contract_in_our_own_words(string $type, string $code, string $expected, string $says): void
    {
        Http::fake(['sandbox.plaid.com/*' => $this->error($type, $code, $type === 'API_ERROR' ? 500 : 400)[0]]);

        try {
            (new PlaidProvider)->fetch(self::SECRET, CarbonImmutable::now()->subDay(), CarbonImmutable::now());
            $this->fail('Nothing was thrown.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expected, $e);
            $this->assertStringContainsString($says, $e->getMessage());
            $this->assertStringNotContainsString('access-sandbox', $e->getMessage(), 'Plaid\'s own message is never repeated');
        }
    }

    public function test_revoke_removes_the_item(): void
    {
        Http::fake(['sandbox.plaid.com/item/remove' => Http::response(['request_id' => 'r'])]);

        $this->assertTrue((new PlaidProvider)->revoke(self::SECRET));
        $this->assertFalse((new PlaidProvider)->revoke([]));
        Http::assertSentCount(1);
    }

    public function test_history_is_complete_only_once_plaid_says_its_historical_update_is(): void
    {
        $status = fn (string $s) => Http::response(['added' => [], 'has_more' => true, 'next_cursor' => 'c', 'transactions_update_status' => $s]);
        Http::fake(['sandbox.plaid.com/transactions/sync' => Http::sequence()
            ->pushResponse($this->error('ITEM_ERROR', 'PRODUCT_NOT_READY')[0])
            ->pushResponse($status('NOT_READY'))
            ->pushResponse($status('INITIAL_UPDATE_COMPLETE'))
            ->pushResponse($status('HISTORICAL_UPDATE_COMPLETE'))
            ->pushResponse($status('TRANSACTIONS_UPDATE_STATUS_UNKNOWN'))]);

        $answers = array_map(fn () => (new PlaidProvider)->historyComplete(self::SECRET), range(1, 5));

        $this->assertSame([false, false, false, true, true], $answers);
        Http::assertSent(fn ($request) => $request['count'] === 1 && ! isset($request['cursor'])
            && $request['access_token'] === self::SECRET['access_token']);
    }

    /** The removal job counts an item Plaid no longer has as removed, and retries everything else. */
    public function test_removing_an_item_plaid_no_longer_has_reads_as_gone(): void
    {
        Http::fake(['sandbox.plaid.com/item/remove' => Http::sequence()
            ->pushResponse($this->error('ITEM_ERROR', 'ITEM_NOT_FOUND')[0])
            ->pushResponse($this->error('API_ERROR', 'INTERNAL_SERVER_ERROR', 500)[0])]);

        try {
            (new PlaidProvider)->revoke(self::SECRET);
            $this->fail('expected the item to read as gone');
        } catch (ProviderCredentialGone) {
        }

        $this->expectException(ProviderUnavailable::class);
        (new PlaidProvider)->revoke(self::SECRET);
    }

    public function test_the_widget_admits_plaids_origins_and_opens_on_a_session(): void
    {
        $flow = (new PlaidProvider)->connectFlow();

        $this->assertTrue($flow->session);
        $this->assertNull($flow->nonceOption);
        $this->assertSame('https://cdn.plaid.com/link/v2/stable/link-initialize.js', $flow->script);
        $this->assertSame([
            'script-src' => ['https://cdn.plaid.com'],
            'frame-src' => ['https://cdn.plaid.com'],
            'connect-src' => ['https://sandbox.plaid.com'],
        ], $flow->cspSources);
    }
}
