<?php

namespace Tests\Unit;

use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\Providers\SimpleFin\SimpleFinProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProviderContractTests;
use Tests\TestCase;

/**
 * The SimpleFIN adapter against recorded protocol shapes — never the network
 * (TestCase prevents stray requests). The SSRF half matters as much as the
 * parsing: the setup token is a URL the server POSTs to.
 */
class SimpleFinProviderTest extends TestCase
{
    use ProviderContractTests;

    private const SECRET = ['base_url' => 'https://bridge.simplefin.org/simplefin', 'username' => 'u', 'password' => 'p'];

    protected function contractProvider(): BankDataProvider
    {
        return $this->provider();
    }

    protected function contractClaimInput(): array
    {
        return ['setup_token' => $this->token('https://bridge.simplefin.org/simplefin/claim/abc')];
    }

    protected function fakeContractClaim(): void
    {
        Http::fake(['bridge.simplefin.org/simplefin/claim/*' => Http::response('https://user:secret-pass@bridge.simplefin.org/simplefin')]);
    }

    protected function contractSecret(): array
    {
        return ['base_url' => 'https://bridge.simplefin.org/simplefin', 'username' => 'contract-user', 'password' => 'contract-pass'];
    }

    protected function fakeContractFetch(): void
    {
        Http::fake(['bridge.simplefin.org/simplefin/accounts*' => Http::response(
            json_decode(file_get_contents(base_path('tests/Fixtures/simplefin/accounts.json')), true),
        )]);
    }

    protected function contractHosts(): array
    {
        return ['bridge.simplefin.org'];
    }

    private function provider(): SimpleFinProvider
    {
        return new SimpleFinProvider;
    }

    private function token(string $url): string
    {
        return base64_encode($url);
    }

    public function test_a_claim_splits_the_access_url_into_a_secret(): void
    {
        Http::fake(['bridge.simplefin.org/simplefin/claim/*' => Http::response('https://user%40x:p%3Ass@bridge.simplefin.org/simplefin')]);

        $grant = $this->provider()->claim(['setup_token' => $this->token('https://bridge.simplefin.org/simplefin/claim/abc')]);

        $this->assertSame(['base_url' => 'https://bridge.simplefin.org/simplefin', 'username' => 'user@x', 'password' => 'p:ss'], $grant->secret);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_a_used_token_is_refused_as_an_auth_failure(): void
    {
        Http::fake(['*' => Http::response('', 403)]);

        $this->expectException(ProviderAuthFailed::class);
        $this->provider()->claim(['setup_token' => $this->token('https://bridge.simplefin.org/simplefin/claim/used')]);
    }

    #[DataProvider('unsafeTokens')]
    public function test_a_token_naming_anywhere_but_a_bridge_is_refused_without_a_request(string $token): void
    {
        Http::fake();

        try {
            $this->provider()->claim(['setup_token' => $token]);
            $this->fail('Expected the token to be refused.');
        } catch (ProviderAuthFailed) {
        }

        Http::assertNothingSent();
    }

    public static function unsafeTokens(): array
    {
        return [
            'not base64' => ['%%%not-a-token%%%'],
            'plain http' => [base64_encode('http://bridge.simplefin.org/simplefin/claim/x')],
            'internal host' => [base64_encode('https://169.254.169.254/latest/meta-data')],
            'lookalike host' => [base64_encode('https://bridge.simplefin.org.evil.test/claim/x')],
            // What a hand-made token could add to an allowed host.
            'credentials of its own' => [base64_encode('https://someone:pw@bridge.simplefin.org/simplefin/claim/x')],
            'a backslash before the host' => [base64_encode('https://evil.test\\@bridge.simplefin.org/simplefin/claim/x')],
            'another port' => [base64_encode('https://bridge.simplefin.org:6379/simplefin/claim/x')],
            'a control character' => [base64_encode("https://bridge.simplefin.org/simplefin/claim/x\r\nHost: evil.test")],
        ];
    }

    public function test_an_access_url_on_another_port_is_refused(): void
    {
        Http::fake(['*' => Http::response('https://u:p@bridge.simplefin.org:8443/simplefin')]);

        $this->expectException(ProviderAuthFailed::class);
        $this->provider()->claim(['setup_token' => $this->token('https://bridge.simplefin.org/simplefin/claim/abc')]);
    }

    public function test_an_access_url_on_another_host_is_refused(): void
    {
        Http::fake(['*' => Http::response('https://u:p@evil.test/simplefin')]);

        $this->expectException(ProviderAuthFailed::class);
        $this->provider()->claim(['setup_token' => $this->token('https://bridge.simplefin.org/simplefin/claim/abc')]);
    }

    /** A structured error names the bank login or the account it is about; the account carries it. */
    public function test_an_error_lands_on_the_accounts_it_is_about(): void
    {
        Http::fake(['bridge.simplefin.org/simplefin/accounts*' => Http::response([
            'errlist' => [
                ['code' => 'con.auth', 'msg' => 'Authentication required', 'conn_id' => 'CON-1'],
                ['code' => 'act.stale', 'msg' => 'No recent data for this account.', 'account_id' => 'B'],
                ['code' => 'gen.note', 'msg' => 'Scheduled maintenance tonight.'],
            ],
            'connections' => [['conn_id' => 'CON-1', 'name' => 'First Bank'], ['conn_id' => 'CON-2', 'name' => 'Second Bank']],
            'accounts' => [
                ['id' => 'A', 'name' => 'Checking', 'conn_id' => 'CON-1', 'currency' => 'USD', 'balance' => '1.00', 'transactions' => []],
                ['id' => 'B', 'name' => 'Savings', 'conn_id' => 'CON-2', 'currency' => 'USD', 'balance' => '2.00', 'transactions' => []],
                ['id' => 'C', 'name' => 'Card', 'conn_id' => 'CON-2', 'currency' => 'USD', 'balance' => '3.00', 'transactions' => []],
            ],
        ])]);

        $result = $this->provider()->fetch(self::SECRET, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-20'));

        [$a, $b, $c] = $result->accounts;
        $this->assertSame('Authentication required. Sign in to that bank again at SimpleFIN Bridge.', $a->warning);
        $this->assertSame('No recent data for this account.', $b->warning);
        $this->assertNull($c->warning);
        // The connection still hears all of it.
        $this->assertCount(3, $result->warnings);
    }

    public function test_it_says_what_to_do_before_there_is_a_token_to_paste(): void
    {
        $flow = $this->provider()->connectFlow();

        $this->assertCount(3, $flow->steps);
        $this->assertCount(2, $flow->repairSteps);
        $this->assertStringContainsString('separate service', $flow->steps[0]);
        $this->assertSame('Open SimpleFIN Bridge', $flow->helpLabel);
    }

    public function test_fetch_reads_accounts_transactions_and_errors(): void
    {
        Http::fake(['bridge.simplefin.org/simplefin/accounts*' => Http::response(
            json_decode(file_get_contents(base_path('tests/Fixtures/simplefin/accounts.json')), true),
        )]);

        $result = $this->provider()->fetch(self::SECRET, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-20'));

        [$checking, $points] = $result->accounts;
        $this->assertSame(['ACT-1', 'Everyday Checking', 'First Example Bank', 'USD', 1234.56, 1234.56],
            [$checking->externalId, $checking->name, $checking->institution, $checking->currency, $checking->balance, $checking->availableBalance]);
        $this->assertSame(['XXX', -80.0, 920.0], [$points->currency, $points->balance, $points->availableBalance]);

        [$grocer, $payroll, $streaming] = $result->transactions;
        $this->assertSame(['TRN-1', -42.10, 'CORNER GROCER #12', null, false],
            [$grocer->externalId, $grocer->amount, $grocer->payee, $grocer->memo, $grocer->pending]);
        $this->assertSame('2026-03-13', $grocer->postedOn->toDateString());
        $this->assertSame(['Payroll', 'ACH PAYROLL', 2500.0], [$payroll->payee, $payroll->memo, $payroll->amount]);
        $this->assertTrue($streaming->pending);
        $this->assertNull($streaming->postedOn);
        $this->assertSame('2026-03-18', $streaming->transactedOn->toDateString());

        // A bank that wants signing in to again is repaired at the Bridge, so
        // the message says so rather than leaving the owner at Reconnect.
        $this->assertSame(['Second Bank needs you to sign in again. Sign in to that bank again at SimpleFIN Bridge.'], $result->warnings);
        // It is about a bank login none of these accounts belong to.
        $this->assertNull($checking->warning);
        $this->assertNull($points->warning);

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('u:p'))
            && $r['pending'] === 1 && $r['version'] === 2
            && $r['start-date'] === CarbonImmutable::parse('2026-03-01')->getTimestamp()
            && ! str_contains($r->url(), 'u:p@'));
    }

    public function test_a_200_that_is_not_json_is_the_provider_being_unavailable(): void
    {
        Http::fake(['*' => Http::response('<html>Bad gateway</html>', 200)]);

        $this->expectException(ProviderUnavailable::class);

        $this->provider()->fetch(self::SECRET, CarbonImmutable::now()->subDay(), CarbonImmutable::now());
    }

    public function test_fetch_maps_status_codes_onto_the_contracts_exceptions(): void
    {
        $cases = [403 => ProviderAuthFailed::class, 402 => ProviderPaymentRequired::class, 429 => ProviderRateLimited::class, 503 => ProviderUnavailable::class];
        $sequence = Http::sequence();
        foreach (array_keys($cases) as $status) {
            $sequence->push('', $status);
        }
        Http::fake(['*' => $sequence]);

        foreach ($cases as $status => $expected) {

            try {
                $this->provider()->fetch(self::SECRET, CarbonImmutable::now()->subDay(), CarbonImmutable::now());
                $this->fail("Expected {$expected} for HTTP {$status}.");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($expected, $e, "HTTP {$status}");
            }
        }
    }

    public function test_a_stored_secret_pointing_elsewhere_is_refused_before_any_request(): void
    {
        Http::fake();

        $this->expectException(ProviderAuthFailed::class);
        try {
            $this->provider()->fetch(['base_url' => 'https://evil.test', 'username' => 'u', 'password' => 'p'], CarbonImmutable::now()->subDay(), CarbonImmutable::now());
        } finally {
            Http::assertNothingSent();
        }
    }

    /** Every SimpleFIN request is answered from the bank, so nothing is asked and the engine is never held back. */
    public function test_simplefin_history_is_always_complete_without_a_request(): void
    {
        Http::fake();

        $this->assertTrue($this->provider()->historyComplete(self::SECRET));
        Http::assertNothingSent();
    }

    public function test_simplefin_offers_no_revoke(): void
    {
        $this->assertFalse($this->provider()->revoke(self::SECRET));
        $this->assertFalse($this->provider()->capabilities()->revocable);
    }
}
