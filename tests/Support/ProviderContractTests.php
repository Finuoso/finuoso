<?php

namespace Tests\Support;

use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * What "plugs in" means, checked rather than asserted: every adapter's test
 * uses this, and it pins the promises the sync engine relies on and never
 * re-checks — see the provider contract rule in docs/bank-sync-rules.md. A new
 * provider that passes these and its own mapping tests needs nothing else
 * from the engine.
 *
 * The using class supplies the provider, recorded responses and its hosts.
 */
trait ProviderContractTests
{
    abstract protected function contractProvider(): BankDataProvider;

    /** @return array<string, mixed> what connectFlow() would collect */
    abstract protected function contractClaimInput(): array;

    /** Fake whatever a successful claim of contractClaimInput() talks to. */
    abstract protected function fakeContractClaim(): void;

    /** @return array<string, mixed> a stored secret, as claim() would have produced */
    abstract protected function contractSecret(): array;

    /** Fake a full, successful fetch — with at least one pending and one posted transaction. */
    abstract protected function fakeContractFetch(): void;

    /** @return list<string> every host the adapter may contact */
    abstract protected function contractHosts(): array;

    private function contractFetch()
    {
        return $this->contractProvider()->fetch($this->contractSecret(), CarbonImmutable::now()->subDays(30), CarbonImmutable::now());
    }

    public function test_contract_it_states_how_it_connects_and_what_it_can_do(): void
    {
        $provider = $this->contractProvider();
        $flow = $provider->connectFlow();
        $can = $provider->capabilities();

        $this->assertNotSame('', $provider->key());
        $this->assertNotSame('', $flow->consoleField);
        $this->assertGreaterThan(0, $can->maxWindowDays);
        $this->assertGreaterThanOrEqual($can->maxWindowDays, $can->maxHistoryDays);
        $this->assertGreaterThan(0, $can->minIntervalMinutes);
    }

    public function test_contract_a_claim_yields_a_secret(): void
    {
        $this->fakeContractClaim();

        $grant = $this->contractProvider()->claim($this->contractClaimInput());

        $this->assertNotSame([], $grant->secret);
    }

    public function test_contract_fetched_rows_keep_the_engines_assumptions(): void
    {
        $this->fakeContractFetch();

        $result = $this->contractFetch();

        $accounts = array_map(fn ($a) => $a->externalId, $result->accounts);
        $this->assertNotEmpty($accounts);
        $this->assertSame($accounts, array_values(array_unique($accounts)), 'account ids are unique');
        $this->assertNotContains('', $accounts);
        foreach ($result->accounts as $account) {
            $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $account->currency);
        }

        $seen = [];
        $states = [];
        foreach ($result->transactions as $t) {
            $this->assertNotSame('', $t->externalId);
            $this->assertContains($t->accountExternalId, $accounts, 'every row belongs to a reported account');
            $key = $t->accountExternalId."\0".$t->externalId;
            $this->assertArrayNotHasKey($key, $seen, 'ids are unique within an account');
            $seen[$key] = true;
            $this->assertSame(round($t->amount, 2), $t->amount, 'amounts are rounded to cents');
            $this->assertSame($t->pending, $t->postedOn === null, 'pending exactly when there is no posted date');
            $states[$t->pending ? 'pending' : 'posted'] = true;
        }
        $this->assertSame(['pending' => true, 'posted' => true], array_intersect_key(['pending' => true, 'posted' => true], $states),
            'the fixture exercises both states');

        Http::assertSent(fn (Request $r) => in_array(parse_url($r->url(), PHP_URL_HOST), $this->contractHosts(), true));
        Http::assertNotSent(fn (Request $r) => ! in_array(parse_url($r->url(), PHP_URL_HOST), $this->contractHosts(), true));
    }

    public function test_contract_failures_map_onto_the_three_exceptions_without_the_secret(): void
    {
        $cases = [401 => ProviderAuthFailed::class, 403 => ProviderAuthFailed::class, 429 => ProviderRateLimited::class, 503 => ProviderUnavailable::class];
        $sequence = Http::sequence();
        foreach (array_keys($cases) as $status) {
            $sequence->push('', $status);
        }
        $sequence->pushFailedConnection();
        Http::fake(['*' => $sequence]);

        foreach ([...$cases, 'no connection' => ProviderUnavailable::class] as $case => $expected) {
            try {
                $this->contractFetch();
                $this->fail("Expected {$expected} for {$case}.");
            } catch (Throwable $e) {
                $this->assertInstanceOf($expected, $e, (string) $case);
                foreach ($this->contractSecret() as $value) {
                    if (is_string($value) && strlen($value) > 3) {
                        $this->assertStringNotContainsString($value, $e->getMessage(), "{$case} leaks the secret");
                    }
                }
            }
        }
    }
}
