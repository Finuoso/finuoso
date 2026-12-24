<?php

namespace App\BankSync\Providers\SimpleFin;

use App\BankSync\ConnectFlow;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\FetchResult;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderGrant;
use App\BankSync\ProviderTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * SimpleFIN (https://www.simplefin.org/protocol.html, v2), through SimpleFIN
 * Bridge: the user buys access themselves and pastes a setup token, so neither
 * the operator nor a self-hoster needs a developer account, and there is no
 * third-party script to let past the CSP.
 *
 * **The setup token is a URL the user hands us, and we POST to it** — the
 * shape of a server-side request forgery. So both the claim URL and the Access
 * URL it returns must be https on a configured bridge host, redirects are not
 * followed, and the Access URL's embedded credentials are split out into the
 * stored secret rather than kept in a URL that an exception message could echo.
 * See the secrets rule in docs/bank-sync-rules.md.
 *
 * Limits are the Bridge's, from its developer page (checked 2026-10-21): 90
 * days per /accounts request — 45 recommended by the Bridge's own responses
 * since, see capabilities() — about 24 requests a day, data refreshed daily.
 * There is no revoke endpoint; a user revokes an app at the Bridge.
 */
class SimpleFinProvider implements BankDataProvider
{
    /**
     * A first sync is three requests in a row (capabilities()), inside a job
     * the worker gives 75 seconds: 20 each keeps the three under it. The
     * Bridge answers from data it already holds, in about a second.
     */
    private const TIMEOUT_SECONDS = 20;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    /** @var list<string> */
    private array $hosts;

    public function __construct()
    {
        $this->hosts = array_values(array_filter(array_map(
            fn (string $host) => strtolower(trim($host)),
            (array) config('finuoso.bank_sync.providers.simplefin.hosts', []),
        )));
    }

    public function key(): string
    {
        return 'simplefin';
    }

    public function label(): string
    {
        return 'SimpleFIN Bridge';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            pending: true,
            // The developer page still says 90 days per request, but the Bridge
            // itself now answers a longer one with "Requested date range exceeds
            // recommended range of 45 days. In the future, this may be capped."
            // (seen 2026-11-14 on a first sync). That warning landed on every
            // new connection as its last error, so a first sync is a few requests
            // short enough to stay under it rather than one of 90; history depth
            // is unchanged. 44, not 45: fetch() asks one second past the window's
            // end (the protocol's end-date is exclusive), and exactly 45 days
            // plus that second still drew the warning.
            maxWindowDays: 44,
            maxHistoryDays: 90,
            // Daily data and a 24-a-day budget: four syncs a day is plenty and
            // leaves the user's quota for anything else they connect.
            minIntervalMinutes: 360,
            revocable: false,
        );
    }

    /** Nothing of the application's own: the user brings the whole credential. Only the host allowlist must exist. */
    public function isConfigured(): bool
    {
        return $this->hosts !== [];
    }

    public function connectFlow(array $repairing = []): ConnectFlow
    {
        // The price is the Bridge's own, read off its front page on 2026-11-14
        // ($1.50 a month or $15.00 a year, plus tax). The steps name nothing on
        // the Bridge's signed-in screens, which we cannot see and it may change:
        // only what its public pages say — banks are connected there, and each
        // program given access is an "app" that gets a setup token.
        return ConnectFlow::paste(
            'SimpleFIN setup token',
            'https://bridge.simplefin.org/simplefin/create',
            steps: [
                'Open SimpleFIN Bridge and create an account. It is a separate service that connects to your banks, and SimpleFIN charges for it: about $1.50 a month or $15 a year. If you already have one with your banks connected, skip to step 3.',
                'Connect your banks there. You sign in to each bank on the Bridge, never here.',
                'Ask the Bridge for a setup token for a new app, copy it, and paste it below.',
            ],
            repairSteps: [
                'Open SimpleFIN Bridge and check that your subscription is current and each bank there is still connected.',
                'Ask the Bridge for a new setup token, copy it, and paste it below. The old one cannot be used again.',
            ],
            helpLabel: 'Open SimpleFIN Bridge',
            tokenShape: 'base64-url',
        );
    }

    /** A pasted token comes from the Bridge itself; there is no widget answer to prove. */
    public function verifyConnect(array $input, string $nonce): void {}

    /** A Paste flow has no widget to open. */
    public function widgetSession(string $userRef, array $repairing = []): array
    {
        return [];
    }

    /** A new setup token yields a new Access URL, so `$repairing` has nothing to offer. */
    public function claim(array $input, array $repairing = []): ProviderGrant
    {
        $claimUrl = base64_decode(trim((string) ($input['setup_token'] ?? '')), true);
        if ($claimUrl === false || ! str_starts_with($claimUrl, 'https://')) {
            throw new ProviderAuthFailed('That does not look like a SimpleFIN setup token.');
        }
        $this->assertAllowed($claimUrl);

        $response = $this->send(fn () => $this->client()->post($claimUrl));
        if ($response->status() === 403) {
            throw new ProviderAuthFailed('SimpleFIN did not accept that setup token. A token works once — make a new one at the Bridge.');
        }
        $this->throwUnlessOk($response);

        $parts = parse_url(trim($response->body()));
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'], $parts['user'], $parts['pass'])) {
            throw new ProviderUnavailable('SimpleFIN answered the claim with something that is not an access URL.');
        }
        $base = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');
        $this->assertAllowed($base);

        return new ProviderGrant([
            'base_url' => $base,
            'username' => rawurldecode($parts['user']),
            'password' => rawurldecode($parts['pass']),
        ], 'SimpleFIN Bridge');
    }

    public function fetch(array $secret, CarbonImmutable $from, CarbonImmutable $to): FetchResult
    {
        $base = (string) ($secret['base_url'] ?? '');
        $this->assertAllowed($base);

        $response = $this->send(fn () => $this->client()
            ->withBasicAuth((string) ($secret['username'] ?? ''), (string) ($secret['password'] ?? ''))
            ->acceptJson()
            ->get($base.'/accounts', [
                'start-date' => $from->getTimestamp(),
                // end-date is exclusive in the protocol.
                'end-date' => $to->getTimestamp() + 1,
                'pending' => 1,
                'version' => 2,
            ]));

        match ($response->status()) {
            401, 403 => throw new ProviderAuthFailed('SimpleFIN refused this connection — it may have been revoked at the Bridge. Reconnect with a new setup token.'),
            402 => throw new ProviderPaymentRequired('SimpleFIN says the Bridge subscription needs payment. Update billing at the Bridge, then press Sync now.'),
            429 => throw new ProviderRateLimited('SimpleFIN asked us to slow down; the next scheduled sync will try again.'),
            default => $this->throwUnlessOk($response),
        };

        // A 200 whose body is not a JSON object — a proxy's error page, a
        // truncated reply — is the provider being unavailable. Read as an empty
        // account set it was a *successful* sync of nothing: the last error
        // cleared, the window marked answered, pending rows marked vanished.
        $set = $response->json();
        if (! is_array($set)) {
            throw new ProviderUnavailable('SimpleFIN answered with something that was not account data.');
        }

        return $this->parse($set);
    }

    /** Every request is answered from the bank, so there is no history still to arrive. */
    public function historyComplete(array $secret): bool
    {
        return true;
    }

    public function revoke(array $secret): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $set  an Account Set
     */
    private function parse(array $set): FetchResult
    {
        $connections = [];
        foreach ((array) ($set['connections'] ?? []) as $connection) {
            $connections[$connection['conn_id'] ?? ''] = $connection['name'] ?? null;
        }

        // v2's structured errors name the bank login (`conn_id`) or the account
        // they are about, so the card can say which feed is affected rather
        // than printing one line over the whole connection.
        $errors = array_values(array_filter((array) ($set['errlist'] ?? []), 'is_array'));
        $aboutAccount = $aboutConnection = [];
        foreach ($errors as $error) {
            $message = $this->errorMessage($error);
            if (isset($error['account_id'])) {
                $aboutAccount[(string) $error['account_id']] ??= $message;
            } elseif (isset($error['conn_id'])) {
                $aboutConnection[(string) $error['conn_id']] ??= $message;
            }
        }

        $accounts = [];
        $transactions = [];
        foreach ((array) ($set['accounts'] ?? []) as $account) {
            $id = (string) ($account['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $balance = isset($account['balance']) ? (float) $account['balance'] : null;
            $accounts[] = new ProviderAccount(
                externalId: $id,
                name: (string) ($account['name'] ?? 'Account'),
                // v2 names the institution through its connection; v1's org
                // object is still accepted so an older bridge reads the same.
                institution: $connections[$account['conn_id'] ?? ''] ?? ($account['org']['name'] ?? null),
                // A custom currency is a URL; Finuoso only knows ISO codes.
                currency: preg_match('/^[A-Za-z]{3}$/', (string) ($account['currency'] ?? '')) ? strtoupper($account['currency']) : 'XXX',
                balance: $balance,
                availableBalance: isset($account['available-balance']) ? (float) $account['available-balance'] : $balance,
                balanceAsOf: isset($account['balance-date']) ? $this->day((int) $account['balance-date'], startOfDay: false) : null,
                warning: $aboutAccount[$id] ?? $aboutConnection[(string) ($account['conn_id'] ?? '')] ?? null,
            );

            foreach ((array) ($account['transactions'] ?? []) as $transaction) {
                $posted = (int) ($transaction['posted'] ?? 0);
                $pending = ! empty($transaction['pending']) || $posted === 0;
                $transacted = isset($transaction['transacted_at']) ? (int) $transaction['transacted_at'] : null;

                $transactions[] = new ProviderTransaction(
                    externalId: (string) ($transaction['id'] ?? ''),
                    accountExternalId: $id,
                    postedOn: $pending ? null : $this->day($posted),
                    transactedOn: $transacted ? $this->day($transacted) : ($pending ? null : $this->day($posted)),
                    // The protocol is already inflow-positive: "positive numbers
                    // indicate money being deposited into the account".
                    amount: round((float) ($transaction['amount'] ?? 0), 2),
                    // payee and memo are not in the spec, but the Bridge sends
                    // them when the institution does; description always comes.
                    payee: (string) ($transaction['payee'] ?? $transaction['description'] ?? ''),
                    memo: isset($transaction['memo']) ? (string) $transaction['memo']
                        : (isset($transaction['payee']) ? ($transaction['description'] ?? null) : null),
                    categoryHint: null,
                    pending: $pending,
                );
            }
        }

        $warnings = array_map($this->errorMessage(...), $errors);
        if ($warnings === []) {
            $warnings = array_map('strval', (array) ($set['errors'] ?? []));
        }

        return new FetchResult($accounts, array_values(array_filter($transactions, fn ($t) => $t->externalId !== '')), $warnings);
    }

    /**
     * One structured error in the owner's words. A `con.auth` error means a bank
     * wants signing in to again, and that happens at the Bridge — said here,
     * because Reconnect on our card is the wrong place to send them: the
     * Bridge's own access is still good.
     *
     * @param  array<string, mixed>  $error
     */
    private function errorMessage(array $error): string
    {
        $message = rtrim((string) ($error['msg'] ?? $error['code'] ?? 'Unknown error'));

        return str_starts_with((string) ($error['code'] ?? ''), 'con.auth')
            ? rtrim($message, '.').'. Sign in to that bank again at SimpleFIN Bridge.'
            : $message;
    }

    private function day(int $timestamp, bool $startOfDay = true): CarbonImmutable
    {
        $moment = CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'));

        return $startOfDay ? $moment->startOfDay() : $moment;
    }

    private function client(): PendingRequest
    {
        return Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::TIMEOUT_SECONDS)->withoutRedirecting();
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            // The exception's own message carries the URL; ours does not.
            throw new ProviderUnavailable('SimpleFIN could not be reached.');
        }
    }

    private function throwUnlessOk(Response $response): void
    {
        if (! $response->successful()) {
            throw new ProviderUnavailable("SimpleFIN answered with HTTP {$response->status()}.");
        }
    }

    /**
     * Scheme and host are the allowlist. The rest closes what a hand-made
     * token could add to an allowed host: credentials of its own, another port,
     * or bytes — whitespace, controls, a backslash — that a second URL parser
     * might read differently from this one. A Bridge URL carries none of them;
     * an Access URL's credentials are split out before it is checked. The path
     * stays open, since the protocol lets a server choose its own and the hosts
     * list is the operator's to widen.
     */
    private function assertAllowed(#[\SensitiveParameter] string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ! in_array($host, $this->hosts, true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || preg_match('/[^\x21-\x7e]|\\\\/', $url)) {
            throw new ProviderAuthFailed('That SimpleFIN address is not one this server is allowed to contact.');
        }
    }
}
