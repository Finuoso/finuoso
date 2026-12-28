<?php

namespace App\BankSync\Providers\Plaid;

use App\BankSync\ConnectFlow;
use App\BankSync\ConnectKind;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderCredentialGone;
use App\BankSync\Exceptions\ProviderException;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\FetchResult;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderGrant;
use App\BankSync\ProviderTransaction;
use App\Enums\AccountType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Plaid (https://plaid.com/docs/), Transactions product: the operator holds
 * the application's keys (`finuoso.bank_sync.providers.plaid`) and pays per
 * connected bank, the user signs in to their bank inside Plaid Link, a widget
 * in our page. See the provider contract and widget rules in
 * docs/bank-sync-rules.md.
 *
 * The flow, as Plaid's own docs put it (read 2026-12-23):
 * - **Link opens on a link token** this server asks for at the click
 *   (widgetSession(), /link/token/create), unique per session, four hours for
 *   a new connection and thirty minutes in update mode.
 * - **Its answer is a public token**, exchanged server-side
 *   (/item/public_token/exchange) for the long-lived access token. That
 *   exchange is the proof the answer is Plaid's, so verifyConnect() only
 *   checks its shape.
 * - **Reconnect is update mode**: Link opens on a token made from the access
 *   token, and "an Item's access_token does not change when using Link in
 *   update mode", so claim() keeps the stored secret and checks it works.
 * - **Transactions are read by date window** (/transactions/get, paged), which
 *   is the engine's own shape. Plaid encourages /transactions/sync, a cursor,
 *   for new integrations; /transactions/get is not deprecated, and a cursor
 *   would need the engine's windows, overlap and vanish logic rebuilt around
 *   it.
 *
 * Plaid reports money *out* as a positive amount and what is owed on a credit
 * card or loan as a positive balance; both are flipped here into the engine's
 * inflow-positive sign. The balance is the one /transactions/get already
 * carries, Plaid's cached figure, not the billed real-time /accounts/balance/get.
 */
class PlaidProvider implements BankDataProvider
{
    private const TIMEOUT_SECONDS = 20;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    /** Plaid's largest page for /transactions/get. */
    private const PAGE_SIZE = 500;

    /** A window of more than this many pages is cut short rather than looping without end. */
    private const MAX_PAGES = 20;

    /**
     * The history every new connection asks Link for: Plaid's ceiling. Plaid
     * fixes it when the bank is connected and it cannot be raised later, so
     * asking for less would cap every later import-from at what was asked.
     */
    private const DAYS_REQUESTED = 730;

    /** How many times a read whose total moved under it starts again before it keeps what it has. */
    private const MAX_RESTARTS = 2;

    /**
     * How long claim() waits for Plaid's first pull, which answers
     * PRODUCT_NOT_READY for a few seconds after the exchange (four in the
     * sandbox, 2026-12-23). Waiting here lets the card list the new
     * connection's accounts at once; past it, the connection is saved and its
     * first sync says Plaid is still gathering.
     */
    private const READY_WAIT_SECONDS = 12;

    private const READY_POLL_SECONDS = 2;

    private const HOSTS = ['sandbox' => 'sandbox.plaid.com', 'production' => 'production.plaid.com'];

    /**
     * Error codes that mean the access is gone or needs its owner: the
     * connection stops and the card offers Reconnect (update mode). Every
     * other Plaid error is transient or ours, and the next sync retries it.
     */
    private const NEEDS_OWNER = [
        'ITEM_LOGIN_REQUIRED', 'ITEM_LOCKED', 'USER_SETUP_REQUIRED', 'INSUFFICIENT_CREDENTIALS',
        'INVALID_CREDENTIALS', 'INVALID_MFA', 'INVALID_UPDATED_USERNAME', 'MFA_NOT_SUPPORTED',
        'NO_ACCOUNTS', 'ITEM_NOT_SUPPORTED', 'USER_PERMISSION_REVOKED', 'ACCESS_NOT_GRANTED',
        'INVALID_PUBLIC_TOKEN',
    ];

    /** The connection no longer exists at Plaid, so update mode cannot repair it. */
    private const GONE = ['ITEM_NOT_FOUND', 'INVALID_ACCESS_TOKEN'];

    public function key(): string
    {
        return 'plaid';
    }

    public function label(): string
    {
        return 'Plaid';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            pending: true,
            // No window limit of Plaid's own: a window is paged. 90 keeps one
            // fetch to a first sync's whole history.
            maxWindowDays: 90,
            // Every new connection asks Link for Plaid's ceiling
            // (DAYS_REQUESTED), so this is how far back Plaid can answer;
            // a first sync still reads only initial_history_days of it.
            maxHistoryDays: self::DAYS_REQUESTED,
            // Plaid refreshes an Item's transactions one to four times a day,
            // and /transactions/get reads what it already holds.
            minIntervalMinutes: 360,
            // /item/remove, which also ends the item's billing.
            revocable: true,
        );
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== '' && $this->secret() !== '' && $this->host() !== null;
    }

    public function connectFlow(array $repairing = []): ConnectFlow
    {
        return new ConnectFlow(
            ConnectKind::Widget,
            'Connect your bank through Plaid',
            script: 'https://cdn.plaid.com/link/v2/stable/link-initialize.js',
            // Plaid's published policy for a page hosting Link, as origins:
            // the script and its frame from the CDN, the API host for its calls.
            // style-src's 'unsafe-inline' is already the app's.
            cspSources: [
                'script-src' => ['https://cdn.plaid.com'],
                'frame-src' => ['https://cdn.plaid.com'],
                'connect-src' => ['https://'.($this->host() ?? self::HOSTS['production'])],
            ],
            consoleField: 'public_token',
            consolePrompt: 'Plaid public token',
            privacyPolicy: 'https://plaid.com/legal/#end-user-privacy-policy',
            session: true,
        );
    }

    /**
     * A link token: for a new connection, asking for Transactions and the
     * history the engine will read; for a repair, update mode on the stored
     * access token. `$userRef` is Plaid's client_user_id, which its docs say
     * is for searching its dashboard's logs and must carry no personal
     * information.
     */
    public function widgetSession(string $userRef, array $repairing = []): array
    {
        $body = [
            'client_name' => mb_substr((string) config('app.name', 'Finuoso'), 0, 30),
            'language' => 'en',
            'country_codes' => ['US'],
            'user' => ['client_user_id' => $userRef],
        ];
        if (isset($repairing['access_token'])) {
            $body['access_token'] = (string) $repairing['access_token'];
        } else {
            $body['products'] = ['transactions'];
            $body['transactions'] = ['days_requested' => self::DAYS_REQUESTED];
        }

        $token = $this->call('/link/token/create', $body)['link_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new ProviderUnavailable('Plaid did not issue a link token.');
        }

        return ['token' => $token];
    }

    /** The exchange in claim() is the proof; this only refuses what cannot be a public token for this environment. */
    public function verifyConnect(array $input, string $nonce): void
    {
        $token = $input['public_token'] ?? null;
        if (! is_string($token) || ! preg_match('/^public-'.preg_quote((string) config('finuoso.bank_sync.providers.plaid.env'), '/').'-[0-9a-f-]{8,64}$/', $token)) {
            throw new ProviderAuthFailed('The bank connection did not finish. Try connecting again.');
        }
    }

    public function claim(array $input, array $repairing = []): ProviderGrant
    {
        $institution = is_string($input['institution'] ?? null) ? $input['institution'] : null;

        // Update mode: the access token is unchanged, so prove it works again
        // and keep it. A bank still wanting its sign-in answers here.
        if (isset($repairing['access_token'])) {
            $answer = $this->call('/accounts/get', ['access_token' => (string) $repairing['access_token']]);

            return new ProviderGrant($repairing, $institution ?? $this->institution($answer));
        }

        $publicToken = $input['public_token'] ?? null;
        if (! is_string($publicToken) || $publicToken === '') {
            throw new ProviderAuthFailed('The bank connection did not finish. Try connecting again.');
        }
        $exchange = $this->call('/item/public_token/exchange', ['public_token' => $publicToken]);
        $accessToken = $exchange['access_token'] ?? null;
        if (! is_string($accessToken) || $accessToken === '') {
            throw new ProviderUnavailable('Plaid answered the exchange without an access token.');
        }

        $this->awaitFirstPull($accessToken);

        return new ProviderGrant(
            ['access_token' => $accessToken, 'item_id' => (string) ($exchange['item_id'] ?? '')],
            $institution ?? 'Plaid',
        );
    }

    public function fetch(array $secret, CarbonImmutable $from, CarbonImmutable $to): FetchResult
    {
        $accessToken = (string) ($secret['access_token'] ?? '');

        // Pages are read by position, so a row Plaid adds or drops while the
        // window is being read moves every later row across a page edge: an
        // added one is read twice, a dropped one is never read at all. Plaid's
        // total moves with it, so a read whose total changed starts again.
        for ($restarts = 0; ; $restarts++) {
            $last = $restarts === self::MAX_RESTARTS;
            $read = $this->readWindow($accessToken, $from, $to, $last);
            if (! $read['shifted'] || $last) {
                break;
            }
        }

        $warnings = [];
        if ($read['shifted']) {
            $warnings[] = 'Plaid was still changing this period\'s transactions while they were read, so one may be missing. Sync again in a few minutes.';
        }
        if ($read['cut']) {
            $warnings[] = 'Plaid had more transactions in this period than one sync reads; the rest follow on the next.';
        }

        // A row read twice across a moved page edge is one transaction.
        $rows = [];
        foreach ($read['rows'] as $i => $row) {
            $id = (string) ($row['transaction_id'] ?? '');
            $rows[$id === '' ? "#{$i}" : $id] ??= $row;
        }

        return $this->parse($read['accounts'], array_values($rows), $read['institution'], $warnings);
    }

    /**
     * One pass over a window, page by page. A pass stops as soon as the
     * total moves, since it will be read again, unless it is the last one
     * allowed, which reads on to keep all it can.
     *
     * @return array{rows: list<array>, accounts: list<array>, institution: ?string, shifted: bool, cut: bool}
     */
    private function readWindow(string $accessToken, CarbonImmutable $from, CarbonImmutable $to, bool $last): array
    {
        $accounts = $institution = $first = null;
        $rows = [];
        $offset = $pages = $total = 0;
        $shifted = false;

        do {
            $answer = $this->call('/transactions/get', [
                'access_token' => $accessToken,
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
                'options' => ['count' => self::PAGE_SIZE, 'offset' => $offset],
            ]);
            $accounts ??= array_values(array_filter((array) ($answer['accounts'] ?? []), 'is_array'));
            $institution ??= $this->institution($answer);
            $page = array_values(array_filter((array) ($answer['transactions'] ?? []), 'is_array'));
            array_push($rows, ...$page);
            $offset += count($page);
            $total = (int) ($answer['total_transactions'] ?? 0);
            $first ??= $total;
            $shifted = $shifted || $total !== $first;
        } while ((! $shifted || $last) && $page !== [] && $offset < $total && ++$pages < self::MAX_PAGES);

        return [
            'rows' => $rows,
            'accounts' => $accounts ?? [],
            'institution' => $institution,
            'shifted' => $shifted,
            'cut' => $offset < $total,
        ];
    }

    /**
     * Plaid gathers an item's history after the exchange: the latest days
     * first, the rest a minute or more later. `/transactions/sync` states how
     * far it has got; one row is asked for and no cursor is kept, since the
     * reads stay on date windows. Only the two states that mean "more is
     * coming" hold the engine back; an unknown one reads as complete, as
     * every connection did before this was asked.
     */
    public function historyComplete(array $secret): bool
    {
        try {
            $status = $this->call('/transactions/sync', [
                'access_token' => (string) ($secret['access_token'] ?? ''),
                'count' => 1,
            ])['transactions_update_status'] ?? null;
        } catch (NotReady) {
            return false;
        }

        return ! in_array($status, ['NOT_READY', 'INITIAL_UPDATE_COMPLETE'], true);
    }

    public function revoke(array $secret): bool
    {
        if (! isset($secret['access_token'])) {
            return false;
        }
        $this->call('/item/remove', ['access_token' => (string) $secret['access_token']]);

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $warnings
     */
    private function parse(array $accounts, array $rows, ?string $institution, array $warnings): FetchResult
    {
        $mapped = [];
        foreach ($accounts as $account) {
            $id = (string) ($account['account_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $balances = (array) ($account['balances'] ?? []);
            // What is owed is positive at Plaid; a debt is negative here.
            $owed = in_array($account['type'] ?? null, ['credit', 'loan'], true);
            $current = is_numeric($balances['current'] ?? null) ? (float) $balances['current'] : null;
            $balance = $current === null ? null : ($owed ? -$current : $current);
            // A depository account's available figure is money; a card's is
            // credit left, which is not a balance at all.
            $available = ! $owed && is_numeric($balances['available'] ?? null) ? (float) $balances['available'] : $balance;
            $asOf = is_string($balances['last_updated_datetime'] ?? null)
                ? rescue(fn () => CarbonImmutable::parse($balances['last_updated_datetime']), null, false)
                : null;

            $mapped[] = new ProviderAccount(
                externalId: $id,
                name: (string) ($account['name'] ?? $account['official_name'] ?? 'Account'),
                institution: $institution,
                // An unofficial (crypto) currency has no ISO code.
                currency: preg_match('/^[A-Za-z]{3}$/', (string) ($balances['iso_currency_code'] ?? '')) ? strtoupper($balances['iso_currency_code']) : 'XXX',
                balance: $balance,
                availableBalance: $available,
                // Plaid dates a balance only for one card issuer; otherwise it
                // is what Plaid held when we asked.
                balanceAsOf: $asOf ?? CarbonImmutable::now(),
                type: $this->accountType($account['type'] ?? null, $account['subtype'] ?? null),
            );
        }

        $transactions = [];
        foreach ($rows as $row) {
            $date = $this->day($row['date'] ?? null);
            // A posted row whose date does not read is kept as pending, as the
            // contract requires and SimpleFIN does: it stays in staging rather
            // than reaching a ledger on no date.
            $pending = ! empty($row['pending']) || $date === null;
            $authorized = $this->day($row['authorized_date'] ?? null);
            $merchant = $this->merchant($row);

            $transactions[] = new ProviderTransaction(
                externalId: (string) ($row['transaction_id'] ?? ''),
                accountExternalId: (string) ($row['account_id'] ?? ''),
                postedOn: $pending ? null : $date,
                transactedOn: $authorized ?? $date,
                // Plaid: positive is money out of the account.
                amount: round(-(float) ($row['amount'] ?? 0), 2),
                payee: (string) ($merchant ?? $row['name'] ?? ''),
                memo: $merchant !== null && is_string($row['name'] ?? null) && $row['name'] !== $merchant ? $row['name'] : null,
                categoryHint: $this->categoryHint($row['personal_finance_category'] ?? null),
                pending: $pending,
            );
        }

        return new FetchResult($mapped, array_values(array_filter($transactions, fn ($t) => $t->externalId !== '')), $warnings);
    }

    /**
     * The merchant Plaid read out of the bank's description, or null to use the
     * description itself. A low-confidence name cut from inside a longer word is
     * not a merchant: "SparkFun" came back as "FUN", which made a payee nobody
     * knows and a rule that would also have matched every REFUND.
     *
     * @param  array<string, mixed>  $row
     */
    private function merchant(array $row): ?string
    {
        $merchant = $row['merchant_name'] ?? null;
        if (! is_string($merchant) || $merchant === '') {
            return null;
        }
        $name = is_string($row['name'] ?? null) ? $row['name'] : '';
        $sure = collect((array) ($row['counterparties'] ?? []))->contains(fn ($party) => is_array($party)
            && ($party['name'] ?? null) === $merchant
            && in_array($party['confidence_level'] ?? null, ['HIGH', 'VERY_HIGH'], true));
        $quoted = preg_quote($merchant, '/');
        $fragment = preg_match('/[\p{L}\p{N}]'.$quoted.'/iu', $name) === 1
            && preg_match('/(?<![\p{L}\p{N}])'.$quoted.'/iu', $name) !== 1;

        return $fragment && ! $sure ? null : $merchant;
    }

    /**
     * Plaid's type and subtype as one of ours. An HSA is money that is not
     * ordinary cash, whichever type Plaid files it under, so it is Other and
     * stays out of cash on hand. Null for a type Plaid has added since, which
     * leaves the ledger's type to the account's name.
     */
    private function accountType(mixed $type, mixed $subtype): ?AccountType
    {
        return match (true) {
            $subtype === 'hsa' => AccountType::Other,
            $type === 'loan' => AccountType::Loan,
            $type === 'credit' => AccountType::CreditCard,
            $type === 'investment', $type === 'brokerage' => AccountType::Investment,
            $type === 'depository' => match ($subtype) {
                'savings', 'money market', 'cd' => AccountType::Savings,
                default => AccountType::Checking,
            },
            $type === 'other', $type === 'payroll' => AccountType::Other,
            default => null,
        };
    }

    /**
     * Plaid's detailed category, in words and without its group's prefix
     * ("FOOD_AND_DRINK_GROCERIES" → "Groceries"), for the name and alias
     * tiers: the detailed name is the one closest to a person's own category.
     */
    private function categoryHint(mixed $category): ?string
    {
        if (! is_array($category) || ! is_string($category['detailed'] ?? null)) {
            return null;
        }
        $primary = is_string($category['primary'] ?? null) ? $category['primary'].'_' : '';
        $detailed = str_starts_with($category['detailed'], $primary) ? substr($category['detailed'], strlen($primary)) : $category['detailed'];
        $words = strtolower(str_replace('_', ' ', $detailed));

        return $words === '' ? null : ucfirst($words);
    }

    /** @param  array<string, mixed>  $answer */
    private function institution(array $answer): ?string
    {
        $name = $answer['item']['institution_name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function awaitFirstPull(string $accessToken): void
    {
        $today = CarbonImmutable::now()->toDateString();
        for ($waited = 0; $waited < self::READY_WAIT_SECONDS; $waited += self::READY_POLL_SECONDS) {
            try {
                $this->call('/transactions/get', [
                    'access_token' => $accessToken, 'start_date' => $today, 'end_date' => $today, 'options' => ['count' => 1],
                ]);

                return;
            } catch (ProviderException $e) {
                if (! $e instanceof NotReady) {
                    return;
                }
            }
            Sleep::for(self::READY_POLL_SECONDS)->seconds();
        }
    }

    private function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

        return $day !== false && $day->format('Y-m-d') === $value ? $day : null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $path, array $body): array
    {
        $host = $this->host() ?? throw new ProviderUnavailable('Plaid is not configured on this server.');
        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->acceptJson()
                ->post("https://{$host}{$path}", ['client_id' => $this->clientId(), 'secret' => $this->secret(), ...$body]);
        } catch (ConnectionException) {
            throw new ProviderUnavailable('Plaid could not be reached.');
        }

        if ($response->successful()) {
            $json = $response->json();
            if (! is_array($json)) {
                throw new ProviderUnavailable('Plaid answered with something that was not JSON.');
            }

            return $json;
        }

        throw $this->failure($response);
    }

    /**
     * Plaid's error object onto the contract's three exceptions. The messages
     * are ours, never Plaid's error_message, so nothing the request carried
     * can reach the card.
     */
    private function failure(Response $response): ProviderException
    {
        $json = $response->json();
        $code = is_array($json) ? (string) ($json['error_code'] ?? '') : '';
        $type = is_array($json) ? (string) ($json['error_type'] ?? '') : '';

        return match (true) {
            $code === 'ITEM_LOGIN_REQUIRED' => new ProviderAuthFailed('Your bank wants you to sign in again. Press Reconnect.'),
            $code === 'INVALID_PUBLIC_TOKEN' => new ProviderAuthFailed('The bank connection expired before it was saved. Connect again.'),
            in_array($code, self::GONE, true) => new ProviderCredentialGone('Plaid no longer has this connection. Disconnect it and connect the bank again.'),
            in_array($code, self::NEEDS_OWNER, true) => new ProviderAuthFailed("Plaid could not reach this bank for you ({$code}). Press Reconnect."),
            $code === 'PRODUCT_NOT_READY' => new NotReady('Plaid is still gathering this bank\'s transactions. Press Sync now in a minute, or wait for the next sync.'),
            $type === 'RATE_LIMIT_EXCEEDED' || $response->status() === 429 => new ProviderRateLimited('Plaid asked us to slow down; the next scheduled sync will try again.'),
            $type === 'INSTITUTION_ERROR' => new ProviderUnavailable('The bank is not answering Plaid right now; the next sync will try again.'),
            $code === 'INVALID_API_KEYS' => new ProviderUnavailable('Plaid refused this server\'s keys. The operator needs to check them.'),
            $code === '' && in_array($response->status(), [401, 403], true) => new ProviderAuthFailed('Plaid refused this connection. Press Reconnect.'),
            default => new ProviderUnavailable("Plaid answered with HTTP {$response->status()}".($code !== '' ? " ({$code})." : '.')),
        };
    }

    private function host(): ?string
    {
        return self::HOSTS[(string) config('finuoso.bank_sync.providers.plaid.env')] ?? null;
    }

    private function clientId(): string
    {
        return (string) config('finuoso.bank_sync.providers.plaid.client_id');
    }

    private function secret(): string
    {
        return (string) config('finuoso.bank_sync.providers.plaid.secret');
    }
}
