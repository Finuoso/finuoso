<?php

namespace App\BankSync\Providers\Teller;

use App\BankSync\ConnectFlow;
use App\BankSync\ConnectKind;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\FetchResult;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderGrant;
use App\BankSync\ProviderTransaction;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Teller (https://teller.io/docs/api, read 2026-10-21) — the second provider,
 * and the one that shaped the contract's credential half. Unlike SimpleFIN it
 * needs **the application's own credentials**: an application id for its
 * Connect widget, and outside the sandbox an mTLS client certificate on every
 * request — so it is offered only where the operator has supplied them
 * (isConfigured), which in practice means the hosted instance. Each user's
 * credential is the access token Teller Connect hands back per enrollment
 * (one bank), sent as the HTTP Basic username.
 *
 * The base URL is a constant: unlike a SimpleFIN setup token, nothing a user
 * supplies chooses where we connect, so there is no SSRF surface here.
 *
 * Mapping, for the engine's purposes: `status` pending|posted, the processed
 * `counterparty.name` as the payee with the raw statement `description` as
 * memo (the same split the Bridge makes), and Teller's own `details.category`
 * (groceries, dining, …) as the category hint the name/alias tier reads.
 * `last_four` is deliberately never read — the contract has nowhere to put an
 * account-number fragment, which is the data-minimization rule working.
 */
class TellerProvider implements BankDataProvider
{
    private const BASE_URL = 'https://api.teller.io';

    private const TIMEOUT_SECONDS = 30;

    /** Transactions per page; paging continues from the oldest id seen until a short page. */
    protected int $pageSize = 250;

    /** A runaway-paging stop, far beyond any 90-day window of a real account. */
    private const MAX_PAGES = 40;

    public function key(): string
    {
        return 'teller';
    }

    public function label(): string
    {
        return 'Teller';
    }

    public function capabilities(): ProviderCapabilities
    {
        // Teller filters transactions by date, so the window is not the
        // protocol's limit the way it is SimpleFIN's; 90 days keeps one sync
        // to a bounded number of pages, and history depth varies by bank.
        return new ProviderCapabilities(
            pending: true,
            maxWindowDays: 90,
            maxHistoryDays: 90,
            minIntervalMinutes: 360,
            revocable: true,
        );
    }

    /**
     * The application half: an id always, and outside the sandbox a client
     * certificate and key the process can read **and** the token signing key
     * that proves a widget answer is Teller's (verifyConnect). Sandbox
     * validates a certificate only if one is presented, and verifies
     * signatures only once a signing key is configured.
     */
    public function isConfigured(): bool
    {
        if ($this->config('application_id') === '') {
            return false;
        }

        return $this->environment() === 'sandbox'
            || (is_readable($this->config('cert')) && is_readable($this->config('key')) && $this->signingKey() !== null);
    }

    /**
     * Teller Connect. Repairing opens it in update mode on the stored
     * enrollment — straight to that bank's sign-in, and the access token
     * keeps working afterwards, so a reconnect issues no new one. The
     * enrollment id is an identifier, not a credential, which is why it may be
     * rendered into the page.
     */
    public function connectFlow(array $repairing = []): ConnectFlow
    {
        $enrollment = (string) ($repairing['enrollment_id'] ?? '');

        return new ConnectFlow(
            kind: ConnectKind::Widget,
            label: 'Connect your bank',
            help: 'https://teller.io/docs/guides/connect',
            script: 'https://cdn.teller.io/connect/connect.js',
            options: array_filter([
                'applicationId' => $this->config('application_id'),
                'environment' => $this->environment(),
                'products' => ['transactions', 'balance'],
                'enrollmentId' => $enrollment !== '' ? $enrollment : null,
            ]),
            // The script origin is documented. The frame origin is read off the
            // script itself: the last copy the Wayback Machine holds (2026-09-22)
            // injects an iframe whose `host` option defaults to https://teller.io,
            // and we never pass `host`. Still to confirm in a sandbox run once
            // Teller's hosts answer again — see ROADMAP's bank sync entry.
            cspSources: [
                'script-src' => ['https://cdn.teller.io'],
                'frame-src' => ['https://teller.io'],
            ],
            nonceOption: 'nonce',
            consoleField: 'accessToken',
            consolePrompt: 'Teller access token (from a Teller Connect enrollment)',
        );
    }

    /**
     * Teller signs every enrollment opened with a nonce: an Ed25519 signature
     * over `nonce.accessToken.userId.enrollmentId.environment`, by the
     * application's token signing key (Teller dashboard → Token signing key).
     * `signatures` is a list so a key rotation can carry both; one valid
     * signature is enough. Without a configured key — the sandbox only, since
     * isConfigured() demands one elsewhere — there is nothing to check against.
     *
     * Teller's docs say "ED25519 with a SHA-256 digest", which is ambiguous:
     * Ed25519 hashes internally, so either the message is signed as it stands
     * or its SHA-256 is. Both are accepted until a sandbox run says which —
     * both bind the same five values, so neither is weaker — and then the
     * other is removed (ROADMAP's bank sync entry).
     */
    public function verifyConnect(array $input, string $nonce): void
    {
        $key = $this->signingKey();
        if ($key === null) {
            return;
        }

        $message = implode('.', [
            $nonce,
            (string) ($input['accessToken'] ?? ''),
            (string) ($input['user']['id'] ?? ''),
            (string) ($input['enrollment']['id'] ?? ''),
            $this->environment(),
        ]);

        foreach (array_slice((array) ($input['signatures'] ?? []), 0, 5) as $signature) {
            $raw = is_string($signature) ? base64_decode($signature, true) : false;
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
                continue;
            }
            if (sodium_crypto_sign_verify_detached($raw, $message, $key)
                || sodium_crypto_sign_verify_detached($raw, hash('sha256', $message, true), $key)) {
                return;
            }
        }

        throw new ProviderAuthFailed('Teller’s answer could not be verified, so nothing was connected. Try connecting again.');
    }

    /**
     * The token signing public key as 32 raw bytes, from whichever form it was
     * pasted in: bare base64 of the key, or a PEM / base64 DER public key
     * (SubjectPublicKeyInfo, whose Ed25519 form is a fixed 12-byte prefix).
     * Null when unset or unreadable, which isConfigured() treats as absent.
     */
    private function signingKey(): ?string
    {
        $text = trim(preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $this->config('signing_key')) ?? '');
        $raw = $text === '' ? false : base64_decode($text, true);
        if ($raw === false) {
            return null;
        }

        $spki = hex2bin('302a300506032b6570032100');
        if (strlen($raw) === 44 && str_starts_with($raw, $spki)) {
            $raw = substr($raw, 12);
        }

        return strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $raw : null;
    }

    /**
     * Takes Teller Connect's onSuccess payload — `accessToken`, and
     * `enrollment.id` / `enrollment.institution.name` when the widget sent it.
     * The token is proven with one GET /accounts before anything is stored.
     */
    public function claim(array $input): ProviderGrant
    {
        $token = trim((string) ($input['accessToken'] ?? ''));
        if ($token === '') {
            throw new ProviderAuthFailed('Teller did not hand back an access token.');
        }

        $accounts = $this->accounts($token);

        return new ProviderGrant(
            [
                'access_token' => $token,
                'enrollment_id' => (string) ($input['enrollment']['id'] ?? $accounts[0]['enrollment_id'] ?? ''),
            ],
            $input['enrollment']['institution']['name'] ?? $accounts[0]['institution']['name'] ?? 'Teller',
        );
    }

    public function fetch(array $secret, CarbonImmutable $from, CarbonImmutable $to): FetchResult
    {
        $token = (string) ($secret['access_token'] ?? '');
        $accounts = [];
        $transactions = [];
        $warnings = [];

        foreach ($this->accounts($token) as $account) {
            // A closed account still lists, and still answers, but has nothing
            // new to say — skipping it saves two requests a sync.
            if (($account['status'] ?? 'open') !== 'open') {
                continue;
            }
            $id = (string) ($account['id'] ?? '');
            if ($id === '') {
                continue;
            }

            // Teller's own id, but it lands in a path: encoded, so no value of it
            // can reach another endpoint.
            $path = '/accounts/'.rawurlencode($id);
            // 410 Gone is Teller's word for an account closed since it was
            // listed: that account is skipped, and the rest of the enrollment
            // still syncs, rather than one closed card failing every sync.
            $balances = $this->get($token, "{$path}/balances", gone: true);
            if ($balances === null) {
                $warnings[] = 'Teller reports '.($account['name'] ?? 'an account').' as closed, so it was skipped.';

                continue;
            }
            $ledger = isset($balances['ledger']) ? (float) $balances['ledger'] : null;
            $available = isset($balances['available']) ? (float) $balances['available'] : null;

            $accounts[] = new ProviderAccount(
                externalId: $id,
                name: (string) ($account['name'] ?? 'Account'),
                institution: $account['institution']['name'] ?? null,
                currency: preg_match('/^[A-Za-z]{3}$/', (string) ($account['currency'] ?? '')) ? strtoupper($account['currency']) : 'XXX',
                balance: $ledger ?? $available,
                availableBalance: $available ?? $ledger,
                balanceAsOf: CarbonImmutable::now(),
            );

            foreach ($this->transactions($token, $path, $from, $to) as $row) {
                $transactions[] = $this->transaction($id, $row);
            }
        }

        return new FetchResult($accounts, $transactions, $warnings);
    }

    /** DELETE /accounts ends the whole enrollment — and Teller's billing for it. */
    public function revoke(array $secret): bool
    {
        $response = $this->send(fn () => $this->client((string) ($secret['access_token'] ?? ''))->delete('/accounts'));

        return $response->successful();
    }

    /** @return list<array<string, mixed>> */
    private function accounts(string $token): array
    {
        return array_values($this->get($token, '/accounts'));
    }

    /**
     * Newest first, inside [from, to] (both inclusive in Teller's API), paged
     * backwards by `from_id`.
     *
     * @return list<array<string, mixed>>
     */
    private function transactions(string $token, string $accountPath, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $fromId = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $batch = array_values($this->get($token, "{$accountPath}/transactions", array_filter([
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
                'count' => $this->pageSize,
                'from_id' => $fromId,
            ])));

            array_push($rows, ...$batch);
            if (count($batch) < $this->pageSize) {
                break;
            }
            $fromId = (string) end($batch)['id'];
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $row */
    private function transaction(string $accountId, array $row): ProviderTransaction
    {
        $pending = ($row['status'] ?? 'posted') === 'pending';
        $date = $this->date($row['date'] ?? null);
        $counterparty = $row['details']['counterparty']['name'] ?? null;
        $description = (string) ($row['description'] ?? '');

        return new ProviderTransaction(
            externalId: (string) ($row['id'] ?? ''),
            accountExternalId: $accountId,
            postedOn: $pending ? null : $date,
            transactedOn: $date,
            amount: $this->inflowPositive((float) ($row['amount'] ?? 0)),
            payee: (string) ($counterparty ?? $description),
            memo: $counterparty !== null && $description !== '' ? $description : null,
            categoryHint: $row['details']['category'] ?? null,
            pending: $pending,
        );
    }

    /**
     * A date that does not parse is no date rather than an exception, which
     * would end the whole sync on one row; the engine drops a posted row that
     * has none (BankSyncer::screen()).
     */
    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * The contract's one piece of arithmetic. Teller's docs call `amount` "the
     * signed amount" without saying which sign is money out; their examples
     * show card payments negative, which is already inflow-positive, so this
     * is the identity — **unconfirmed until a sandbox run**, which is why it
     * is one named method and a fixture rather than a cast buried in mapping.
     */
    private function inflowPositive(float $amount): float
    {
        return round($amount, 2);
    }

    private function client(string $token): PendingRequest
    {
        $client = Http::baseUrl(self::BASE_URL)
            ->withBasicAuth($token, '')
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->withoutRedirecting();

        // mTLS: required outside the sandbox, validated in it only if sent.
        if ($this->config('cert') !== '' && $this->config('key') !== '') {
            $client = $client->withOptions(['cert' => $this->config('cert'), 'ssl_key' => $this->config('key')]);
        }

        return $client;
    }

    /**
     * Every read goes through here, so no request can skip the connection
     * guard or the status mapping. `$gone` lets a per-account read answer a
     * 410 (a closed account) with null instead of failing the sync.
     *
     * @param  array<string, mixed>  $query
     * @return ($gone is true ? array<mixed>|null : array<mixed>)
     */
    private function get(string $token, string $path, array $query = [], bool $gone = false): ?array
    {
        $response = $this->send(fn () => $this->client($token)->get($path, $query));
        if ($gone && $response->status() === 410) {
            return null;
        }

        return (array) $this->check($response)->json();
    }

    /**
     * Teller's statuses (https://teller.io/docs/api/errors, read 2026-10-25)
     * onto the contract's three exceptions. A **disconnected enrollment is a
     * 404** whose code begins `enrollment.disconnected` — not a 401 — and it is
     * the case Reconnect exists for, so it is a refused credential; read as a
     * bare 404 it would be retried for ever and the card would never offer the
     * repair. The sub-code says what the bank wants, which is worth passing on
     * to the owner; Teller's own message is not echoed, since nothing pins what
     * it may carry.
     */
    private function check(Response $response): Response
    {
        $code = (string) ($response->json('error.code') ?? '');

        return match (true) {
            $response->successful() => $response,
            str_starts_with($code, 'enrollment.disconnected') => throw new ProviderAuthFailed($this->disconnected($code)),
            in_array($response->status(), [401, 403], true) => throw new ProviderAuthFailed(
                'Teller refused this connection — the bank may need you to connect it again.'
            ),
            $response->status() === 429 => throw new ProviderRateLimited('Teller asked us to slow down; the next scheduled sync will try again.'),
            default => throw new ProviderUnavailable("Teller answered with HTTP {$response->status()}."),
        };
    }

    private function disconnected(string $code): string
    {
        return match ($code) {
            'enrollment.disconnected.credentials_invalid' => 'Your bank sign-in changed, so Teller lost access. Reconnect to sign in again.',
            'enrollment.disconnected.account_locked' => 'Your bank has restricted access to this account. Sort it out with the bank, then reconnect.',
            'enrollment.disconnected.enrollment_inactive' => 'Teller disconnected this bank after a period of inactivity. Reconnect to sign in again.',
            'enrollment.disconnected.user_action.web_login_required' => 'Your bank needs you to sign in on its own website first (to accept new terms, say), then reconnect here.',
            default => 'Your bank needs you to sign in again before Teller can read it. Reconnect to do that.',
        };
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new ProviderUnavailable('Teller could not be reached.');
        }
    }

    private function environment(): string
    {
        $environment = $this->config('environment');

        return in_array($environment, ['sandbox', 'development', 'production'], true) ? $environment : 'sandbox';
    }

    private function config(string $key): string
    {
        return (string) config("finuoso.bank_sync.providers.teller.{$key}", '');
    }
}
