<?php

namespace Tests\Unit;

use App\BankSync\ConnectKind;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\ProviderRegistry;
use App\BankSync\Providers\Teller\TellerProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ProviderContractTests;
use Tests\TestCase;

/**
 * The Teller adapter against fixtures built from its documented shapes. Two
 * facts are still the docs' word rather than a sandbox's — which sign means
 * money out, and the widget's CSP origins — and docs/bank-sync-rules.md says
 * so; correct the fixtures when a sandbox run says otherwise.
 */
class TellerProviderTest extends TestCase
{
    use ProviderContractTests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.providers.teller', [
            'enabled' => true, 'application_id' => 'app_test', 'environment' => 'sandbox', 'cert' => '', 'key' => '',
        ]);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/teller/{$name}.json")), true);
    }

    protected function contractProvider(): BankDataProvider
    {
        return new TellerProvider;
    }

    protected function contractClaimInput(): array
    {
        return ['accessToken' => 'token_contract', 'enrollment' => ['id' => 'enr_example01', 'institution' => ['name' => 'Example Bank']]];
    }

    protected function fakeContractClaim(): void
    {
        Http::fake(['api.teller.io/accounts' => Http::response($this->fixture('accounts'))]);
    }

    protected function contractSecret(): array
    {
        return ['access_token' => 'token_contract_secret', 'enrollment_id' => 'enr_example01'];
    }

    protected function fakeContractFetch(): void
    {
        Http::fake([
            'api.teller.io/accounts/acc_checking01/balances' => Http::response($this->fixture('balances')),
            'api.teller.io/accounts/acc_checking01/transactions*' => Http::response($this->fixture('transactions')),
            'api.teller.io/accounts' => Http::response($this->fixture('accounts')),
        ]);
    }

    protected function contractHosts(): array
    {
        return ['api.teller.io'];
    }

    public function test_it_is_configured_only_with_the_applications_own_credentials(): void
    {
        $this->assertTrue((new TellerProvider)->isConfigured(), 'sandbox needs only an application id');

        config()->set('finuoso.bank_sync.providers.teller.application_id', '');
        $this->assertFalse((new TellerProvider)->isConfigured());

        config()->set('finuoso.bank_sync.providers.teller.application_id', 'app_test');
        config()->set('finuoso.bank_sync.providers.teller.environment', 'production');
        $this->assertFalse((new TellerProvider)->isConfigured(), 'production needs a certificate and key');

        $cert = tempnam(sys_get_temp_dir(), 'teller-cert');
        $key = tempnam(sys_get_temp_dir(), 'teller-key');
        config()->set('finuoso.bank_sync.providers.teller.cert', $cert);
        config()->set('finuoso.bank_sync.providers.teller.key', $key);
        $this->assertFalse((new TellerProvider)->isConfigured(), 'production needs the token signing key too');

        config()->set('finuoso.bank_sync.providers.teller.signing_key', 'not a key');
        $this->assertFalse((new TellerProvider)->isConfigured(), 'an unreadable signing key is no key');

        config()->set('finuoso.bank_sync.providers.teller.signing_key', base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())));
        $this->assertTrue((new TellerProvider)->isConfigured());
        @unlink($cert);
        @unlink($key);
    }

    public function test_an_unconfigured_teller_is_not_offered(): void
    {
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'teller');
        $this->assertSame('teller', app(ProviderRegistry::class)->offered()?->key());

        config()->set('finuoso.bank_sync.providers.teller.application_id', '');
        $this->assertNull((new ProviderRegistry($this->app))->offered());
    }

    public function test_it_connects_through_its_widget(): void
    {
        $flow = (new TellerProvider)->connectFlow();

        $this->assertSame(ConnectKind::Widget, $flow->kind);
        $this->assertSame('https://cdn.teller.io/connect/connect.js', $flow->script);
        $this->assertSame(['applicationId' => 'app_test', 'environment' => 'sandbox', 'products' => ['transactions', 'balance']], $flow->options);
        $this->assertSame('accessToken', $flow->consoleField);
        $this->assertSame('nonce', $flow->nonceOption);
        $this->assertSame(['https://cdn.teller.io'], $flow->cspSources['script-src']);
        // The widget's frame is Teller's apex and nothing wider.
        $this->assertSame(['https://teller.io'], $flow->cspSources['frame-src']);
    }

    /** Update mode: straight to the stored enrollment's bank, and never the token. */
    public function test_repairing_opens_the_widget_on_the_stored_enrollment(): void
    {
        $flow = (new TellerProvider)->connectFlow($this->contractSecret());

        $this->assertSame('enr_example01', $flow->options['enrollmentId']);
        $this->assertNotContains('token_contract_secret', $flow->options);
    }

    /**
     * @return array{0: string, 1: string} a keypair: secret key, and the public key as configured
     */
    private function signingKeypair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        config()->set('finuoso.bank_sync.providers.teller.signing_key', base64_encode(sodium_crypto_sign_publickey($pair)));

        return [sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair)];
    }

    private function answer(string $secretKey, string $nonce, bool $prehash = false): array
    {
        $message = "{$nonce}.token_abc.usr_1.enr_example01.sandbox";
        $signed = $prehash ? hash('sha256', $message, true) : $message;

        return [
            'accessToken' => 'token_abc',
            'user' => ['id' => 'usr_1'],
            'enrollment' => ['id' => 'enr_example01', 'institution' => ['name' => 'Example Bank']],
            'signatures' => [base64_encode(sodium_crypto_sign_detached($signed, $secretKey))],
        ];
    }

    public function test_a_widget_answer_signed_over_our_nonce_verifies(): void
    {
        [$secret] = $this->signingKeypair();

        (new TellerProvider)->verifyConnect($this->answer($secret, 'nonce_1'), 'nonce_1');
        // The docs' "with a SHA-256 digest" is ambiguous until a sandbox run; both readings pass.
        (new TellerProvider)->verifyConnect($this->answer($secret, 'nonce_1', prehash: true), 'nonce_1');
        $this->addToAssertionCount(2);
    }

    public function test_a_signing_key_pasted_as_pem_is_read(): void
    {
        [$secret, $public] = $this->signingKeypair();
        $der = hex2bin('302a300506032b6570032100').$public;
        config()->set('finuoso.bank_sync.providers.teller.signing_key', "-----BEGIN PUBLIC KEY-----\n".base64_encode($der)."\n-----END PUBLIC KEY-----\n");

        (new TellerProvider)->verifyConnect($this->answer($secret, 'nonce_1'), 'nonce_1');
        $this->addToAssertionCount(1);
    }

    public function test_an_answer_not_signed_over_our_nonce_is_refused(): void
    {
        [$secret] = $this->signingKeypair();
        $cases = [
            'another nonce' => [$this->answer($secret, 'nonce_theirs'), 'nonce_1'],
            'a swapped token' => [['accessToken' => 'token_other'] + $this->answer($secret, 'nonce_1'), 'nonce_1'],
            'no signatures' => [array_diff_key($this->answer($secret, 'nonce_1'), ['signatures' => 1]), 'nonce_1'],
            'another key' => [$this->answer(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()), 'nonce_1'), 'nonce_1'],
            'garbage' => [['signatures' => ['!!', 42, ['x']]] + $this->answer($secret, 'nonce_1'), 'nonce_1'],
        ];

        foreach ($cases as $case => [$answer, $nonce]) {
            try {
                (new TellerProvider)->verifyConnect($answer, $nonce);
                $this->fail("{$case} verified");
            } catch (ProviderAuthFailed $e) {
                $this->assertStringNotContainsString('token_', $e->getMessage(), $case);
            }
        }
    }

    public function test_one_valid_signature_among_several_is_enough_for_a_key_rotation(): void
    {
        [$secret] = $this->signingKeypair();
        $answer = $this->answer($secret, 'nonce_1');
        $old = base64_encode(sodium_crypto_sign_detached('nonce_1.token_abc.usr_1.enr_example01.sandbox', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        $answer['signatures'] = [$old, ...$answer['signatures']];

        (new TellerProvider)->verifyConnect($answer, 'nonce_1');
        $this->addToAssertionCount(1);
    }

    /** Teller's documented 404 for a disconnected enrollment is the case Reconnect exists for. */
    public function test_a_disconnected_enrollment_is_a_refused_credential_naming_what_the_bank_wants(): void
    {
        Http::fake(['api.teller.io/accounts' => Http::response(['error' => [
            'code' => 'enrollment.disconnected.user_action.mfa_required', 'message' => 'token_contract_secret needs MFA',
        ]], 404)]);

        try {
            $this->contractFetch();
            $this->fail('A disconnected enrollment was not refused.');
        } catch (ProviderAuthFailed $e) {
            $this->assertStringContainsString('sign in again', $e->getMessage());
            $this->assertStringNotContainsString('token_contract_secret', $e->getMessage(), 'Teller\'s own message is never echoed');
        }
    }

    public function test_a_plain_404_is_still_the_provider_unavailable(): void
    {
        Http::fake(['api.teller.io/accounts' => Http::response(['error' => ['code' => 'not_found', 'message' => '']], 404)]);

        $this->expectException(ProviderUnavailable::class);
        $this->contractFetch();
    }

    public function test_an_account_closed_since_it_was_listed_is_skipped_and_the_rest_sync(): void
    {
        $accounts = $this->fixture('accounts');
        $accounts[1] = ['status' => 'open', 'id' => 'acc_gone01', 'name' => 'Old Card'] + $accounts[1];
        Http::fake([
            'api.teller.io/accounts/acc_gone01/*' => Http::response(['error' => ['code' => 'gone', 'message' => '']], 410),
            'api.teller.io/accounts/acc_checking01/balances' => Http::response($this->fixture('balances')),
            'api.teller.io/accounts/acc_checking01/transactions*' => Http::response($this->fixture('transactions')),
            'api.teller.io/accounts' => Http::response($accounts),
        ]);

        $result = $this->contractFetch();

        $this->assertSame(['acc_checking01'], array_map(fn ($a) => $a->externalId, $result->accounts));
        $this->assertSame(['Teller reports Old Card as closed, so it was skipped.'], $result->warnings);
    }

    public function test_the_sandbox_without_a_signing_key_has_nothing_to_verify_against(): void
    {
        (new TellerProvider)->verifyConnect(['accessToken' => 'token_abc'], 'nonce_1');
        $this->addToAssertionCount(1);
    }

    public function test_a_claim_proves_the_token_and_keeps_the_enrollment(): void
    {
        $this->fakeContractClaim();

        $grant = (new TellerProvider)->claim(['accessToken' => 'token_abc']);

        $this->assertSame(['access_token' => 'token_abc', 'enrollment_id' => 'enr_example01'], $grant->secret);
        $this->assertSame('Example Bank', $grant->label);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('token_abc:')));
    }

    public function test_fetch_maps_accounts_and_transactions_and_skips_closed_accounts(): void
    {
        $this->fakeContractFetch();

        $result = (new TellerProvider)->fetch($this->contractSecret(), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-20'));

        $this->assertCount(1, $result->accounts);
        [$checking] = $result->accounts;
        $this->assertSame(['acc_checking01', 'Everyday Checking', 'Example Bank', 'USD', 28575.02, 28500.0],
            [$checking->externalId, $checking->name, $checking->institution, $checking->currency, $checking->balance, $checking->availableBalance]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'acc_closed01'));

        [$streaming, $payroll, $grocer] = $result->transactions;
        $this->assertSame([true, null, '2026-03-18'], [$streaming->pending, $streaming->postedOn, $streaming->transactedOn->toDateString()]);
        $this->assertSame(['Corner Grocer', 'CORNER GROCER #12 SPRINGFIELD', 'groceries', -42.10, '2026-03-13'],
            [$grocer->payee, $grocer->memo, $grocer->categoryHint, $grocer->amount, $grocer->postedOn->toDateString()]);
        $this->assertSame(['ACH PAYROLL ACME', null, 2500.0], [$payroll->payee, $payroll->memo, $payroll->amount],
            'no counterparty: the description is the payee');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/transactions')
            && $r['start_date'] === '2026-03-01' && $r['end_date'] === '2026-03-20');
    }

    public function test_transactions_are_paged_backwards_from_the_oldest_id_seen(): void
    {
        $rows = $this->fixture('transactions');
        Http::fake([
            'api.teller.io/accounts/acc_checking01/balances' => Http::response($this->fixture('balances')),
            'api.teller.io/accounts/acc_checking01/transactions*' => Http::sequence()
                ->push([$rows[0], $rows[1]])
                ->push([$rows[2]]),
            'api.teller.io/accounts' => Http::response($this->fixture('accounts')),
        ]);
        $provider = new class extends TellerProvider
        {
            protected int $pageSize = 2;
        };

        $result = $provider->fetch($this->contractSecret(), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-20'));

        $this->assertSame(['txn_003', 'txn_002', 'txn_001'], array_map(fn ($t) => $t->externalId, $result->transactions));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/transactions') && ($r['from_id'] ?? null) === 'txn_002');
    }

    /** A date that does not parse is no date, never an exception: the engine drops a posted row without one. */
    public function test_a_date_that_does_not_parse_reads_as_none(): void
    {
        $rows = $this->fixture('transactions');
        $rows[2]['date'] = 'not-a-date';
        Http::fake([
            'api.teller.io/accounts/acc_checking01/balances' => Http::response($this->fixture('balances')),
            'api.teller.io/accounts/acc_checking01/transactions*' => Http::response($rows),
            'api.teller.io/accounts' => Http::response($this->fixture('accounts')),
        ]);

        $result = (new TellerProvider)->fetch($this->contractSecret(), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-20'));

        $this->assertSame([null, null], [$result->transactions[2]->postedOn, $result->transactions[2]->transactedOn]);
    }

    public function test_revoke_ends_the_enrollment(): void
    {
        Http::fake(['api.teller.io/accounts' => Http::response('', 204)]);

        $this->assertTrue((new TellerProvider)->revoke($this->contractSecret()));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://api.teller.io/accounts');
    }
}
