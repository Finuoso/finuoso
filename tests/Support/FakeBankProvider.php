<?php

namespace Tests\Support;

use App\BankSync\ConnectFlow;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\FetchResult;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderGrant;
use App\BankSync\ProviderTransaction;
use App\Enums\AccountType;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * A scriptable provider for the sync engine's tests: give it accounts and
 * transactions, and it answers fetch() with whichever transactions fall inside
 * the window asked for — so a test of the overlap or the chunking reads what a
 * real provider would send. Every call is recorded.
 */
class FakeBankProvider implements BankDataProvider
{
    /** @var list<ProviderAccount> */
    public array $accounts = [];

    /** @var list<ProviderTransaction> */
    public array $transactions = [];

    /** @var list<string> */
    public array $warnings = [];

    /** Thrown from the next fetch() instead of answering. */
    public ?Throwable $failWith = null;

    /** @var list<array{from: string, to: string}> */
    public array $fetches = [];

    /** @var list<array<string, mixed>> what each revoke() that succeeded was handed */
    public array $revoked = [];

    /** @var list<Throwable> thrown by the next revoke() calls, one each, before revoke() succeeds */
    public array $revokeFailures = [];

    public int $revokeCalls = 0;

    public function __construct(public ProviderCapabilities $capabilities = new ProviderCapabilities(
        pending: true, maxWindowDays: 60, maxHistoryDays: 90, minIntervalMinutes: 60, revocable: true,
    )) {}

    public function key(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake Bank';
    }

    public function capabilities(): ProviderCapabilities
    {
        return $this->capabilities;
    }

    /** Flip to false to stand in for a provider whose application credentials are missing. */
    public bool $configured = true;

    /** @var list<array<string, mixed>> */
    public array $claims = [];

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    /** Set to stand in for a provider connected some other way (a widget). */
    public ?ConnectFlow $flow = null;

    /** @var list<array<string, mixed>> what each connectFlow() was asked to repair */
    public array $repairing = [];

    public function connectFlow(array $repairing = []): ConnectFlow
    {
        $this->repairing[] = $repairing;

        return $this->flow ?? ConnectFlow::paste('Setup token');
    }

    /** @var list<array{input: array<string, mixed>, nonce: string}> */
    public array $verified = [];

    /** A widget answer verifies when it carries `signed_for` equal to the nonce it was issued. */
    public function verifyConnect(array $input, string $nonce): void
    {
        $this->verified[] = ['input' => $input, 'nonce' => $nonce];
        if (($input['signed_for'] ?? null) !== $nonce) {
            throw new ProviderAuthFailed('That answer could not be verified.');
        }
    }

    /** @var list<array{user: string, repairing: array<string, mixed>}> */
    public array $sessions = [];

    /** What widgetSession() answers; a Throwable is thrown instead. */
    public array|Throwable $session = ['token' => 'session-token'];

    public function widgetSession(string $userRef, array $repairing = []): array
    {
        $this->sessions[] = ['user' => $userRef, 'repairing' => $repairing];
        if ($this->session instanceof Throwable) {
            throw $this->session;
        }

        return $this->session;
    }

    /** @var list<array<string, mixed>> the `$repairing` each claim() was handed */
    public array $claimRepairing = [];

    public function claim(array $input, array $repairing = []): ProviderGrant
    {
        $this->claims[] = $input;
        $this->claimRepairing[] = $repairing;
        $token = (string) ($input['setup_token'] ?? $input['accessToken'] ?? '');
        if ($token === 'bad') {
            throw new ProviderAuthFailed('That setup token was not accepted.');
        }

        return new ProviderGrant(['token' => $token], 'Fake Bank');
    }

    /** @var list<bool> the next historyComplete() answers, one each; true once they run out */
    public array $historyAnswers = [];

    public int $historyChecks = 0;

    public function historyComplete(array $secret): bool
    {
        $this->historyChecks++;

        return array_shift($this->historyAnswers) ?? true;
    }

    /** Called at the start of every fetch, e.g. to let the clock run as a slow provider would. */
    public ?\Closure $onFetch = null;

    public function fetch(array $secret, CarbonImmutable $from, CarbonImmutable $to): FetchResult
    {
        $this->fetches[] = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
        if ($this->onFetch !== null) {
            ($this->onFetch)();
        }

        if ($this->failWith !== null) {
            [$error, $this->failWith] = [$this->failWith, null];
            throw $error;
        }

        $inWindow = array_values(array_filter($this->transactions, function (ProviderTransaction $t) use ($from, $to) {
            $day = $t->postedOn ?? $t->transactedOn;

            return $day === null || ($day->greaterThanOrEqualTo($from->startOfDay()) && $day->lessThanOrEqualTo($to->endOfDay()));
        }));

        return new FetchResult($this->accounts, $inWindow, $this->warnings);
    }

    public function revoke(array $secret): bool
    {
        $this->revokeCalls++;
        if (($failure = array_shift($this->revokeFailures)) !== null) {
            throw $failure;
        }
        $this->revoked[] = $secret;

        return $this->capabilities->revocable;
    }

    public function account(string $id, string $name = 'Checking', ?float $balance = 1000.0, ?AccountType $type = null): ProviderAccount
    {
        return $this->accounts[] = new ProviderAccount($id, $name, 'Fake Bank', 'USD', $balance, $balance, CarbonImmutable::now(), type: $type);
    }

    public function posted(string $id, string $account, string $date, float $amount, string $payee, ?string $hint = null): ProviderTransaction
    {
        return $this->transactions[] = new ProviderTransaction(
            $id, $account, CarbonImmutable::parse($date), CarbonImmutable::parse($date), $amount, $payee, null, $hint, false,
        );
    }

    public function pending(string $id, string $account, string $date, float $amount, string $payee): ProviderTransaction
    {
        return $this->transactions[] = new ProviderTransaction(
            $id, $account, null, CarbonImmutable::parse($date), $amount, $payee, null, null, true,
        );
    }

    /** Replace a transaction by id, as a provider does when a pending row posts. */
    public function replace(string $id, ?ProviderTransaction $with): void
    {
        $this->transactions = array_values(array_filter($this->transactions, fn (ProviderTransaction $t) => $t->externalId !== $id));
        if ($with !== null) {
            $this->transactions[] = $with;
        }
    }
}
