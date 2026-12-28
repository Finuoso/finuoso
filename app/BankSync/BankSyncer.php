<?php

namespace App\BankSync;

use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\Exceptions\SyncOutlastedRequest;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Import\DuplicateDetector;
use App\Import\ImportCategoryResolver;
use App\Import\LedgerWriter;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\Csv\CsvReader;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * One sync of one connection: fetch from the provider, mirror what it said into
 * the staging tables, then promote what is eligible into the ledger. The three
 * steps are the staging, pending and promotion rules in
 * docs/bank-sync-rules.md, in that order, and nothing here knows which provider
 * it is talking to.
 *
 * Runs in a queue worker with nobody signed in, so it never touches
 * CurrentUser: every owner is the connection's, stamped with forceFill (the
 * owner-in-the-worker rule).
 */
class BankSyncer
{
    public function __construct(private LedgerWriter $writer, private ProviderRegistry $providers) {}

    /**
     * Long enough to outlast any one sync, short enough that a worker killed
     * mid-sync frees its connection by the next scheduled run.
     */
    private const LOCK_SECONDS = 900;

    /** How far an amount may run: what DECIMAL(12,2) holds. */
    private const AMOUNT_LIMIT = 1e10;

    /** What the external_id columns hold. */
    private const ID_LENGTH = 100;

    /** How soon a connection whose history is still arriving is synced again. */
    public const HISTORY_RETRY_SECONDS = 120;

    public const UNEXPECTED_FAILURE = 'The last sync stopped on an unexpected error. It will be tried again at the next scheduled sync.';

    /**
     * @param  ?int  $budgetSeconds  for a sync run inside a web request: how long the
     *                               fetch may go on before it stops short of its next
     *                               chunk and throws SyncOutlastedRequest, writing
     *                               nothing. Null (the job, the console) never stops.
     */
    public function sync(BankConnection $connection, ?CarbonImmutable $now = null, ?int $budgetSeconds = null): SyncReport
    {
        $now ??= CarbonImmutable::now();

        if ($reason = $this->skipReason($connection)) {
            return SyncReport::skipped($reason);
        }

        $lock = self::lock($connection);
        if (! $lock->get()) {
            return SyncReport::skipped('a sync is already running');
        }

        try {
            return $this->run($connection, $now, $budgetSeconds);
        } finally {
            $lock->release();
        }
    }

    /**
     * One sync per connection at a time, whoever starts it. The job's
     * ShouldBeUnique spaces only the queue; Sync now and the console's --now
     * run inline beside it, and two walks of one connection race on every
     * staged row — the unique indexes stop a doubled row, by failing the loser.
     */
    public static function lock(BankConnection $connection): Lock
    {
        return Cache::lock('bank-sync:'.$connection->id, self::LOCK_SECONDS);
    }

    private function run(BankConnection $connection, CarbonImmutable $now, ?int $budgetSeconds = null): SyncReport
    {
        $provider = $connection->provider();
        [$from, $to] = $this->window($connection, $provider->capabilities(), $now);

        try {
            // Asked before the fetch, never after: history that completes in
            // between is then fetched next time rather than recorded unseen.
            $historyPending = ($connection->fetched_from === null || $connection->last_synced_at === null)
                && ! $provider->historyComplete($connection->credentials ?? []);
            $result = $this->fetch($connection, $from, $to, $budgetSeconds);
        } catch (ProviderPaymentRequired $e) {
            // The credential is good, so the connection stays Active: the
            // schedule and Sync now are the retry once the bill is paid, and
            // no new token is asked of an owner who has done nothing wrong.
            $this->recordError($connection, $e->getMessage(), $now);

            return SyncReport::failed($e->getMessage());
        } catch (ProviderAuthFailed $e) {
            // Retrying cannot help, so this is the connection's state rather
            // than the job's failure: recorded, and the job ends cleanly.
            $this->recordError($connection, $e->getMessage(), $now, BankConnectionStatus::NeedsAttention);

            return SyncReport::failed($e->getMessage());
        } catch (ProviderRateLimited $e) {
            // The next scheduled sync is the retry.
            $this->recordError($connection, $e->getMessage(), $now);

            return SyncReport::failed($e->getMessage());
        } catch (ProviderUnavailable $e) {
            // Recorded, then rethrown so the job's backoff retries it.
            $this->recordError($connection, $e->getMessage(), $now);

            throw $e;
        }

        try {
            [$accounts, $vanished] = DB::transaction(fn () => $this->mirror($connection, $result, $from, $to, $now));
        } catch (ValidationException $e) {
            // The row-quota rule, refusing staging itself. Nothing was staged;
            // the next sync would only be refused again until the owner makes room.
            return $this->refusedByQuota($connection, $e, $now);
        }

        $this->pruneUnlinked($connection, $now);

        // How far back the provider has now answered: the floor of every feed's
        // "Import from". Recorded before promotion, which can refuse while the
        // rows it would have written are already staged. Not while the provider
        // is still gathering history: its older rows have not arrived, and
        // recording the day would stop every later window short of them.
        if (! $historyPending) {
            $reached = $connection->fetched_from === null ? $from : $from->min(CarbonImmutable::instance($connection->fetched_from));
            $connection->forceFill(['fetched_from' => $reached->toDateString()])->save();
        }

        try {
            [$written, $held] = $this->promote($connection, $accounts);
        } catch (ValidationException $e) {
            // The row-quota rule refused the batch. Nothing was written; the
            // rows wait in staging until the owner makes room.
            return $this->refusedByQuota($connection, $e, $now);
        }

        $finished = [
            'last_error' => $result->warnings === [] ? null : mb_substr(implode(' ', $result->warnings), 0, 255),
            'last_error_at' => $result->warnings === [] ? null : $now,
        ];
        // Left unset while history is pending, so the next window is the first
        // sync's again and reaches the rows still to come.
        if (! $historyPending) {
            $finished['last_synced_at'] = $now;
        }
        $connection->forceFill($finished)->save();

        if ($historyPending) {
            $this->retrySoon($connection);
        }

        return new SyncReport(
            accounts: count($accounts),
            fetched: count($result->transactions),
            written: $written,
            held: $held,
            vanished: $vanished,
            warnings: $result->warnings,
            historyPending: $historyPending,
        );
    }

    /**
     * Sync again in a few minutes, for a connection whose provider is still
     * gathering its history. Queued for the inline callers (Sync now, a first
     * link, the console); inside the queued job the job's own uniqueness drops
     * this, and the job releases itself instead (SyncBankConnection::handle()).
     * If the history takes longer than the job's tries, the connection stays
     * due (no last_synced_at), so the schedule carries on asking.
     */
    private function retrySoon(BankConnection $connection): void
    {
        SyncBankConnection::dispatch($connection)->delay(now()->addSeconds(self::HISTORY_RETRY_SECONDS));
    }

    /**
     * Write what is already staged for one feed, with no request to the
     * provider. Linking a bank account to a ledger is the moment its staged
     * rows become eligible, and the rows are local: waiting for the next sync
     * made a link look like it had done nothing, for as long as the provider's
     * minimum interval (six hours for SimpleFIN) — the interval that protects
     * the owner's request quota from asks, not from this. Honors the same skip
     * guards a sync does.
     *
     * @return array{0: int, 1: int} written, held
     *
     * @throws ValidationException the row-quota rule; nothing was written
     */
    public function promoteStaged(RemoteAccount $remote): array
    {
        $connection = $remote->connection;
        if ($this->skipReason($connection) !== null) {
            return [0, 0];
        }

        // A sync under way promotes this feed itself, or leaves its rows for
        // the next one; writing them here as well would race it.
        $lock = self::lock($connection);
        if (! $lock->get()) {
            return [0, 0];
        }

        try {
            return $this->promote($connection, [$remote->fresh()]);
        } finally {
            $lock->release();
        }
    }

    /** Why this connection must not sync now, or null. The skip guards in docs/bank-sync-rules.md. */
    public function skipReason(BankConnection $connection): ?string
    {
        $user = $connection->user;

        return match (true) {
            ! config('finuoso.bank_sync.enabled') => 'bank sync is turned off',
            // Served, not offered: a pivot to a new provider must not stop
            // every user's sync at once (the drain). The operator's switch
            // still ends it — without this a provider switched off kept
            // syncing, and once its app credentials were removed too, every
            // sync failed and blamed the user's connection. Nothing on the
            // connection changes, so switching the provider back resumes it.
            ! array_key_exists($connection->provider, $this->providers->served()) => ($this->providers->has($connection->provider)
                ? $this->providers->get($connection->provider)->label()
                : $connection->provider).' is no longer served on this server',
            $connection->status !== BankConnectionStatus::Active => 'the connection is '.$connection->status->label(),
            // A draining connection whose ledgers have all moved has nothing
            // left to feed; syncing it would only spend the owner's provider
            // quota. Limited to draining ones: a connection on the provider
            // offered to its owner still stages history for accounts not
            // linked yet.
            $this->providers->offered($user)?->key() !== $connection->provider
                && ! $connection->remoteAccounts()->whereNotNull('account_id')->exists() => 'its accounts have all moved to another feed',
            $user->isSuspended() => 'the account is suspended',
            // The accounts-off rule: hiding the ledger touches no row, and a
            // feed that kept writing into a hidden ledger would break that.
            ! $user->settings->accounts_enabled => 'Accounts are turned off',
            default => null,
        };
    }

    /**
     * From the tail of the last window (so a pending row is seen to post) or,
     * on a first sync, as far back as the configuration and the provider allow.
     *
     * Back to that same first-sync depth, too, whenever the connection has not
     * yet been asked that far (`fetched_from`): one whose first sync ran under
     * a shorter `initial_history_days`, or before the column existed. Nothing
     * else ever asks for older days — "Import from" offers only what has been
     * fetched — so without this such a connection kept its short history
     * forever. It asks once: that sync records the deeper `fetched_from`, and
     * the next window is the ordinary overlap.
     *
     * Either way, back to the start of any linked feed that has written
     * nothing yet: a handover's start (BankConnector::handoverFrom()) can
     * predate both, and a window that did not reach it lost exactly the days
     * the handover exists to keep. Once that feed writes a row the extension
     * stops asking.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function window(BankConnection $connection, ProviderCapabilities $capabilities, CarbonImmutable $now): array
    {
        $history = self::historyFrom($capabilities, $now);
        $oldest = self::oldestDay($capabilities, $now);
        $from = $connection->last_synced_at === null
            ? $history
            : CarbonImmutable::instance($connection->last_synced_at)->subDays((int) config('finuoso.bank_sync.overlap_days'));

        if ($connection->fetched_from === null || CarbonImmutable::instance($connection->fetched_from)->greaterThan($history)) {
            $from = $from->min($history);
        }

        $unstarted = $connection->remoteAccounts()
            ->whereNotNull('account_id')
            ->whereNotNull('sync_from')
            ->whereDoesntHave('remoteTransactions', fn ($q) => $q->where('state', RemoteTransactionState::Written))
            ->min('sync_from');
        if ($unstarted !== null) {
            $from = $from->min(CarbonImmutable::parse($unstarted)->max($oldest));
        }

        return [$from->startOfDay()->max($oldest), $now];
    }

    /**
     * Where a first sync starts: initial_history_days back, as a whole day,
     * never before oldestDay(). Public so BankConnection::availableFrom()
     * names the same day before that sync has run.
     */
    public static function historyFrom(ProviderCapabilities $capabilities, CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(min((int) config('finuoso.bank_sync.initial_history_days'), $capabilities->maxHistoryDays))
            ->startOfDay()
            ->max(self::oldestDay($capabilities, $now));
    }

    /**
     * The oldest whole day the provider answers for. Not the start of the day
     * maxHistoryDays back: from there to now is that many days *plus* the
     * hours since midnight, and SimpleFIN caps a range that long with a
     * warning, which landed on the connection as its last error.
     */
    private static function oldestDay(ProviderCapabilities $capabilities, CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays($capabilities->maxHistoryDays)->startOfDay()->addDay();
    }

    /**
     * Every chunk of the window the provider will answer, merged; a later answer about the same transaction wins.
     *
     * With a budget, the clock is read before each chunk after the first, so
     * an inline run lasts at most the budget plus one chunk. A first sync is
     * several chunks, and each SimpleFIN request may take 30 seconds, which
     * outlasted nginx's 60-second fastcgi_read_timeout and showed a 504 over a
     * sync that went on to finish.
     */
    private function fetch(BankConnection $connection, CarbonImmutable $from, CarbonImmutable $to, ?int $budgetSeconds = null): FetchResult
    {
        $provider = $connection->provider();
        $step = max(1, $provider->capabilities()->maxWindowDays);
        $accounts = $transactions = $warnings = [];
        $deadline = $budgetSeconds === null ? null : CarbonImmutable::now()->addSeconds($budgetSeconds);

        for ($start = $from; $start->lessThan($to); $start = $end) {
            if ($deadline !== null && $start->greaterThan($from) && CarbonImmutable::now()->greaterThan($deadline)) {
                throw new SyncOutlastedRequest("Stopped before {$start->toDateString()}, past the request's budget.");
            }
            $end = $start->addDays($step)->min($to);
            $chunk = $provider->fetch($connection->credentials ?? [], $start, $end);

            foreach ($chunk->accounts as $account) {
                $accounts[$account->externalId] = $account;
            }
            // Keyed by account *and* id: a provider's id need only be unique
            // within one account (SimpleFIN's demo reuses them across two), and
            // keying on the id alone let one account's rows silently replace
            // another's.
            foreach ($chunk->transactions as $transaction) {
                $transactions[$transaction->accountExternalId."\0".$transaction->externalId] = $transaction;
            }
            array_push($warnings, ...$chunk->warnings);
        }

        return self::screen(new FetchResult(array_values($accounts), array_values($transactions), array_values(array_unique($warnings))));
    }

    /**
     * Drop what the schema cannot hold, so one malformed value is a warning
     * rather than a connection stopped for good: a row whose insert throws
     * rolls back the whole mirror, and the provider sends it again on the next
     * sync. The test is the columns' own limits — an id that fits, a finite
     * amount DECIMAL(12,2) stores, a date a DATE stores — plus the contract's
     * "posted means dated", never plausibility, which is the duplicate tiers'
     * and the owner's business. A balance that does not fit reads as unknown
     * rather than costing the account. Public so BankConnector::discover()
     * screens what it records too.
     */
    public static function screen(FetchResult $result): FetchResult
    {
        $accounts = [];
        foreach ($result->accounts as $account) {
            if (! self::fitsId($account->externalId)) {
                continue;
            }
            $accounts[] = new ProviderAccount(
                externalId: $account->externalId,
                name: $account->name,
                institution: $account->institution,
                currency: $account->currency,
                balance: self::storableAmount($account->balance) ? $account->balance : null,
                availableBalance: self::storableAmount($account->availableBalance) ? $account->availableBalance : null,
                // A TIMESTAMP column, so MySQL's narrower range.
                balanceAsOf: $account->balanceAsOf !== null && $account->balanceAsOf->year >= 1970 && $account->balanceAsOf->year <= 2037
                    ? $account->balanceAsOf
                    : null,
                warning: $account->warning,
                type: $account->type,
            );
        }

        $transactions = array_values(array_filter($result->transactions, fn (ProviderTransaction $t) => self::fitsId($t->externalId)
            && self::fitsId($t->accountExternalId)
            && self::storableAmount($t->amount)
            && ($t->pending || $t->postedOn !== null)
            && self::storableDay($t->postedOn)
            && self::storableDay($t->transactedOn)));

        $warnings = $result->warnings;
        if ($skipped = count($result->accounts) - count($accounts)) {
            $warnings[] = trans_choice('Skipped :count account the bank sent in a form that cannot be stored.|Skipped :count accounts the bank sent in a form that cannot be stored.', $skipped);
        }
        if ($skipped = count($result->transactions) - count($transactions)) {
            $warnings[] = trans_choice('Skipped :count transaction the bank sent in a form that cannot be stored.|Skipped :count transactions the bank sent in a form that cannot be stored.', $skipped);
        }

        return new FetchResult($accounts, $transactions, $warnings);
    }

    private static function fitsId(string $id): bool
    {
        return $id !== '' && mb_strlen($id) <= self::ID_LENGTH;
    }

    private static function storableAmount(?float $amount): bool
    {
        return $amount === null || (is_finite($amount) && abs($amount) < self::AMOUNT_LIMIT);
    }

    private static function storableDay(?CarbonImmutable $day): bool
    {
        return $day === null || ($day->year >= 1000 && $day->year <= 9999);
    }

    /**
     * Record what the provider says about each account, so there is something
     * to link and a balance to open a ledger at. Shared by every sync and by
     * BankConnector::discover(), so an account first listed at connect time is
     * cleaned exactly as a synced one is — a ledger can be named for it before
     * any sync has run.
     *
     * @param  list<ProviderAccount>  $reported  already screen()ed
     * @return Collection<string, RemoteAccount> the connection's remote accounts, by external id
     */
    public function stageAccounts(BankConnection $connection, array $reported): Collection
    {
        $remote = $connection->remoteAccounts()->get()->keyBy('external_id');

        foreach ($reported as $account) {
            $row = $remote[$account->externalId] ?? new RemoteAccount([
                'bank_connection_id' => $connection->id,
                'external_id' => $account->externalId,
            ]);
            $row->forceFill([
                'user_id' => $connection->user_id,
                'name' => self::clean($account->name, 120) ?: 'Account',
                'institution' => self::clean($account->institution, 120) ?: null,
                'currency' => strtoupper(mb_substr($account->currency, 0, 3)) ?: 'USD',
                'balance' => $account->balance,
                'available_balance' => $account->availableBalance,
                'balance_as_of' => $account->balanceAsOf,
                'account_type' => $account->type,
                // Replaced on every report, so a clean one clears it.
                'last_warning' => $account->warning === null ? null : (self::clean($account->warning, 255) ?: null),
            ])->save();
            $remote[$account->externalId] = $row;
        }

        return $remote;
    }

    /**
     * Write what the provider said into staging, deciding nothing about the
     * ledger. Returns the connection's remote accounts and how many pending
     * rows vanished.
     *
     * @return array{list<RemoteAccount>, int}
     */
    private function mirror(BankConnection $connection, FetchResult $result, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now): array
    {
        $remote = $this->stageAccounts($connection, $result->accounts);

        $seen = [];
        foreach ($result->transactions as $reported) {
            $account = $remote[$reported->accountExternalId] ?? null;
            if ($account === null) {
                Log::warning('Bank sync: transaction for an unreported account', ['connection' => $connection->id]);

                continue;
            }
            $seen[$account->id][$reported->externalId] = true;

            $row = RemoteTransaction::query()
                ->where('remote_account_id', $account->id)
                ->where('external_id', $reported->externalId)
                ->first();

            // A decided row is decided: the provider repeating itself — as it
            // does on every overlapping window — changes nothing but when it
            // was last seen. This is what keeps a deleted synced row deleted.
            if ($row !== null && ! $row->state->isOpen() && $row->state !== RemoteTransactionState::Vanished) {
                $row->forceFill(['last_seen_at' => $now])->save();

                continue;
            }

            ($row ?? new RemoteTransaction)->forceFill([
                'user_id' => $connection->user_id,
                'remote_account_id' => $account->id,
                'external_id' => $reported->externalId,
                'posted_on' => $reported->postedOn,
                'transacted_on' => $reported->transactedOn ?? $reported->postedOn,
                'amount' => round($reported->amount, 2),
                'payee' => self::clean($reported->payee, 120) ?: (self::clean($reported->memo, 120) ?: '(no description)'),
                'memo' => self::clean($reported->memo, 255) ?: null,
                'category_hint' => self::clean($reported->categoryHint, 100) ?: null,
                'state' => $reported->pending || $reported->postedOn === null
                    ? RemoteTransactionState::Pending
                    : RemoteTransactionState::Staged,
                'last_seen_at' => $now,
            ])->save();
        }

        return [$remote->values()->all(), $this->vanish($remote->values()->all(), $seen, $from, $to)];
    }

    /**
     * The unlinked-retention rule. A provider reports every account behind a
     * credential — with SimpleFIN, every bank on the user's Bridge, a
     * spouse's or a business account they chose never to link — and staging
     * kept all of it for as long as the connection lived. For a bank account
     * that has never fed a ledger, keep only the last
     * `unlinked_retention_days` of what it has not written: by default the
     * provider's own history depth, so staging holds no more than a first sync
     * would fetch, and linking it later loses nothing a fresh connection could
     * have had. Pending, staged and vanished rows only — nothing such an
     * account holds is Held, Dismissed or Written.
     */
    private function pruneUnlinked(BankConnection $connection, CarbonImmutable $now): void
    {
        $neverFed = $connection->remoteAccounts()
            ->whereNull('account_id')
            ->whereDoesntHave('remoteTransactions', fn ($q) => $q->where('state', RemoteTransactionState::Written))
            ->pluck('id');

        if ($neverFed->isEmpty()) {
            return;
        }

        RemoteTransaction::query()
            ->whereIn('remote_account_id', $neverFed)
            ->whereIn('state', [RemoteTransactionState::Pending, RemoteTransactionState::Staged, RemoteTransactionState::Vanished])
            ->whereDate('transacted_on', '<', self::unlinkedRetentionFloor($now)->toDateString())
            ->delete();
    }

    /** The oldest day staging keeps for a bank account that has never fed a ledger. */
    public static function unlinkedRetentionFloor(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(max(1, (int) config('finuoso.bank_sync.unlinked_retention_days')))->startOfDay();
    }

    /**
     * A pending row the provider has stopped reporting, inside a window it was
     * just asked about, did not post — it was released, or reposted under a new
     * id. It never reached the ledger, so marking it is all there is to do.
     *
     * @param  list<RemoteAccount>  $accounts
     * @param  array<int, array<string, true>>  $seen
     */
    private function vanish(array $accounts, array $seen, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $vanished = 0;
        foreach ($accounts as $account) {
            $vanished += $account->remoteTransactions()
                ->where('state', RemoteTransactionState::Pending)
                ->whereNotIn('external_id', array_keys($seen[$account->id] ?? []))
                // whereDate rather than a bare between: the date cast stores a
                // time part on some drivers, which would drop the window's last day.
                ->where(fn ($q) => $q->whereNull('transacted_on')
                    ->orWhere(fn ($q) => $q->whereDate('transacted_on', '>=', $from->toDateString())
                        ->whereDate('transacted_on', '<=', $to->toDateString())))
                ->update(['state' => RemoteTransactionState::Vanished]);
        }

        return $vanished;
    }

    /**
     * The promotion rule: each linked account's posted, eligible rows go
     * through the same category tiers and the same dedupe tiers a CSV row does.
     * A clean row is written; a row either dedupe tier flags is held for its
     * owner, because neither tier decides (the dedupe rule).
     *
     * @param  list<RemoteAccount>  $accounts
     * @return array{int, int} written, held
     */
    private function promote(BankConnection $connection, array $accounts): array
    {
        $written = $held = 0;

        foreach ($accounts as $remote) {
            $account = $remote->account_id === null ? null : Account::query()->find($remote->account_id);
            // An unlinked feed, or one into a closed account, stays in staging.
            if ($account === null || ! $account->active || (int) $account->user_id !== (int) $connection->user_id) {
                continue;
            }

            $candidates = $remote->remoteTransactions()
                ->where('state', RemoteTransactionState::Staged)
                ->whereNotNull('posted_on')
                ->when($remote->sync_from, fn ($q, $from) => $q->whereDate('posted_on', '>=', $from))
                ->orderBy('posted_on')->orderBy('id')
                ->get();
            if ($candidates->isEmpty()) {
                continue;
            }

            // The ledger already carrying an id means an earlier promotion
            // committed and its staging update did not. The identity is the
            // answer, so that row is simply reconnected.
            $inLedger = Transaction::query()
                ->where('account_id', $account->id)
                ->whereIn('external_id', $candidates->pluck('external_id'))
                ->pluck('id', 'external_id');

            $categories = ImportCategoryResolver::forUser(
                $connection->user_id,
                $candidates->contains(fn (RemoteTransaction $r) => $r->category_hint !== null),
                feedNames: true,
            );
            $duplicates = new DuplicateDetector($account);

            $rows = [];
            $byKey = [];
            foreach ($candidates as $candidate) {
                if (isset($inLedger[$candidate->external_id])) {
                    $candidate->forceFill(['state' => RemoteTransactionState::Written, 'transaction_id' => $inLedger[$candidate->external_id]])->save();

                    continue;
                }

                $date = $candidate->posted_on->toDateString();
                $amount = (float) $candidate->amount;
                $fingerprint = Transaction::fingerprintFor($date, $amount, $candidate->payee);
                $byKey[] = $candidate;
                $rows[] = [
                    'date' => $date,
                    'payee' => $candidate->payee,
                    'memo' => $candidate->memo,
                    'amount' => $amount,
                    'external_id' => $candidate->external_id,
                    ...$categories->resolve($candidate->payee, $candidate->memo, $candidate->category_hint ?? '', $amount),
                    'fingerprint' => $fingerprint,
                    // Which ledger row a flagged row resembles, kept for the
                    // review page (the held-review rule). Asked before the
                    // exact tier records this row as seen.
                    'matched_id' => $duplicates->existingId($fingerprint),
                    'duplicate' => $duplicates->isExactDuplicate($fingerprint),
                    'possible_duplicate' => false,
                    'duplicate_of' => null,
                    'error' => null,
                ];
            }
            $rows = $duplicates->flagNearMatches($rows);

            $clean = [];
            foreach ($rows as $key => $row) {
                if ($row['duplicate'] || $row['possible_duplicate']) {
                    $byKey[$key]->forceFill([
                        'state' => RemoteTransactionState::Held,
                        'matched_transaction_id' => $row['matched_id'] ?? null,
                        'suggested_category_id' => $row['category_id'] ?? $row['suggested_id'],
                        'suggested_via' => $row['category_id'] === null && $row['suggested_id'] !== null ? $row['suggested_via'] : null,
                    ])->save();
                    $held++;

                    continue;
                }
                $clean[$key] = $row;
            }

            // The opening-balance rule: history dated inside the ledger's
            // opening balance lowers the opening rather than moving the balance.
            DB::transaction(function () use ($account, $clean, $byKey, $remote) {
                $this->writer->write(
                    $account,
                    $clean,
                    TransactionSource::Sync,
                    TransactionStatus::Cleared,
                    function (Transaction $transaction, int $key) use ($byKey, $clean) {
                        $byKey[$key]->forceFill([
                            'state' => RemoteTransactionState::Written,
                            'transaction_id' => $transaction->id,
                            'suggested_category_id' => $clean[$key]['category_id'] === null ? $clean[$key]['suggested_id'] : null,
                            'suggested_via' => $clean[$key]['category_id'] === null && $clean[$key]['suggested_id'] !== null ? $clean[$key]['suggested_via'] : null,
                            'resolved_via' => $clean[$key]['resolved_via'] ?? null,
                        ])->save();
                    },
                );
                OpeningBalance::absorb($account, $clean, $remote->sync_from ? CarbonImmutable::instance($remote->sync_from) : null);
            });
            $written += count($clean);
        }

        return [$written, $held];
    }

    /**
     * The sanitizing every adapter would otherwise have to remember: one line,
     * trimmed, capped at the column, and defused the way CSV cells are — a
     * synced payee is exported to CSV like any other. Public for the provider
     * text that reaches a row outside a sync: a grant's label at connect time.
     */
    public static function clean(?string $value, int $length): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        // Defused *before* the cut: the guard prepends a character, so cutting
        // first hands a full-length value back one character over the column.
        return mb_substr(CsvReader::neutralizeFormula($value), 0, $length);
    }

    /**
     * The row-quota rule refusing a sync, at either step: a connection that
     * needs its owner, since the next sync would only be refused again until
     * they make room.
     */
    private function refusedByQuota(BankConnection $connection, ValidationException $e, CarbonImmutable $now): SyncReport
    {
        $message = self::quotaMessage($e);
        $this->recordError($connection, $message, $now, BankConnectionStatus::NeedsAttention);

        return SyncReport::failed($message);
    }

    /** The row-quota rule's own sentence, out of the exception that carries it. */
    public static function quotaMessage(ValidationException $e): string
    {
        return collect($e->errors())->flatten()->first() ?? 'Row limit reached.';
    }

    /**
     * A sync that died of something no provider exception covers — a malformed
     * field, a database error. The job lands in failed_jobs and the operator is
     * alerted either way; this is the owner's half, without which the card went
     * on reading Active over a feed that had stopped. The sentence is fixed:
     * such an exception's own message is a stack trace's first line.
     */
    public function recordUnexpectedFailure(BankConnection $connection): void
    {
        $this->recordError($connection, self::UNEXPECTED_FAILURE, CarbonImmutable::now());
    }

    private function recordError(BankConnection $connection, string $message, CarbonImmutable $now, ?BankConnectionStatus $status = null): void
    {
        $connection->forceFill(array_filter([
            'last_error' => mb_substr($message, 0, 255),
            'last_error_at' => $now,
            'status' => $status,
        ], fn ($value) => $value !== null))->save();

        Log::warning('Bank sync failed', ['connection' => $connection->id, 'provider' => $connection->provider, 'error' => $message]);
    }
}
