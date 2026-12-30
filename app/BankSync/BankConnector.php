<?php

namespace App\BankSync;

use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderException;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\Enums\AccountType;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Import\DuplicateDetector;
use App\Jobs\RemoveBankCredential;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\RowQuota;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Every change to a connection's life — made, re-authenticated, linked,
 * disconnected — in one place, so the console and the Accounts page cannot
 * disagree about what any of them means. See the reconnect-and-link rule in
 * docs/bank-sync-rules.md.
 *
 * Like the sync engine, it never reads CurrentUser: the owner is always the
 * user or connection it is handed.
 */
class BankConnector
{
    public function __construct(private ProviderRegistry $providers, private BankSyncer $syncer) {}

    /**
     * Named rather than assumed: the input is the shape one provider's
     * connectFlow() collects, so a form rendered before a pivot must be
     * refused rather than handed to the provider that replaced it.
     *
     * `$widgetNonce` is the nonce a widget was opened with, already spent
     * (WidgetNonces::consume()); given one, the adapter proves its answer
     * against it before anything is claimed. The Accounts page always passes
     * one for a widget flow, and the console none — its operator pastes a
     * credential by hand and is the trusted party.
     *
     * @param  string  $provider  the key whose connectFlow() collected $input — must be the one offered to $user
     * @param  array<string, mixed>  $input  what the provider's connectFlow() collected
     *
     * @throws ConnectionRefused
     * @throws ProviderException
     */
    public function connect(User $user, string $provider, array $input, ?string $widgetNonce = null): BankConnection
    {
        $adapter = $this->providers->offered($user);
        if ($adapter === null || $adapter->key() !== $provider) {
            throw new ConnectionRefused("New connections through [{$provider}] are not offered on this server.");
        }

        // The cap is asked *before* the claim, not left to the creating hook:
        // a SimpleFIN setup token works once, and a refusal after claiming it
        // would spend the user's token on a connection that was never saved.
        app(RowQuota::class)->ensureRoom(BankConnection::class, $user->id);

        if ($widgetNonce !== null) {
            $adapter->verifyConnect($input, $widgetNonce);
        }
        $grant = $adapter->claim($input);

        try {
            // The label is provider text — a widget provider may name the
            // institution from its payload — so it is cleaned like any synced name.
            $connection = new BankConnection(['provider' => $provider, 'label' => BankSyncer::clean($grant->label, 120) ?: null]);
            $connection->credentials = $grant->secret;
            $connection->forceFill(['user_id' => $user->id])->save();
        } catch (Throwable $e) {
            // Claimed but never saved: nobody holds the credential now, and a
            // provider that bills per connection would bill it for good.
            RemoveBankCredential::request($provider, $grant->secret);

            throw $e;
        }

        return $connection;
    }

    /**
     * New credentials on the *same* connection, so its remote accounts, their
     * ledger links and every transaction identity carry on. This is the way
     * back from NeedsAttention (a revoked
     * token) — making a second connection instead would leave the ledger
     * links with the dead one.
     *
     * The old credential is not revoked: it is usually dead already, and where
     * it is not (a widget re-authenticating an existing enrollment) revoking it
     * could end the very enrollment just repaired.
     *
     * Asks served(), not offered(): a connection on a provider being retired
     * must stay repairable until its owner has moved its ledgers.
     *
     * A Disconnected connection is refused: disconnecting is for good, its row
     * kept only for its identities, and the connection cap does not count it —
     * reviving one would be a connection made past the cap.
     *
     * `$widgetNonce` as for connect().
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ConnectionRefused
     * @throws ProviderException
     */
    public function reconnect(BankConnection $connection, array $input, ?string $widgetNonce = null): BankConnection
    {
        if ($connection->status === BankConnectionStatus::Disconnected) {
            throw new ConnectionRefused('That connection was disconnected. Connect the bank again instead.');
        }

        $adapter = $this->served($connection->provider);
        if ($widgetNonce !== null) {
            $adapter->verifyConnect($input, $widgetNonce);
        }
        $grant = $adapter->claim($input, $connection->credentials ?? []);

        $connection->credentials = $grant->secret;
        $connection->forceFill([
            'label' => (BankSyncer::clean($grant->label, 120) ?: null) ?? $connection->label,
            'status' => BankConnectionStatus::Active,
            'last_error' => null,
            'last_error_at' => null,
        ])->save();

        return $connection;
    }

    /**
     * Record the accounts the provider reports, so there is something to link.
     * Costs one provider request; the next sync refreshes the same rows.
     * Screened and cleaned by the sync engine's own steps, so a ledger named
     * for an account before its first sync gets the same name it would after.
     *
     * @return list<string> the provider's warnings
     *
     * @throws ProviderException
     * @throws ValidationException the row-quota rule, refusing a remote account
     */
    public function discover(BankConnection $connection): array
    {
        $now = CarbonImmutable::now();
        $result = BankSyncer::screen($connection->provider()->fetch($connection->credentials ?? [], $now->subDay(), $now));

        $this->syncer->stageAccounts($connection, $result->accounts);

        return $result->warnings;
    }

    /**
     * Record that a step *after* the connection was made failed, on the
     * connection itself. The credential is already saved (and, for SimpleFIN,
     * a setup token works once), so the caller must not report the connect as
     * refused: the failure is the connection's state, shown on the Accounts
     * page, exactly as BankSyncer records it. A refused credential stops the
     * connection, and so does the row quota (nothing changes until its owner
     * makes room); a payment lapse or a transient error leaves it Active so the
     * next sync is the retry.
     */
    public function noteFailure(BankConnection $connection, ProviderException|ValidationException $e): void
    {
        $stops = $e instanceof ValidationException
            || ($e instanceof ProviderAuthFailed && ! $e instanceof ProviderPaymentRequired);
        $message = $e instanceof ValidationException ? BankSyncer::quotaMessage($e) : $e->getMessage();

        $connection->forceFill(array_filter([
            'last_error' => mb_substr($message, 0, 255),
            'last_error_at' => CarbonImmutable::now(),
            'status' => $stops ? BankConnectionStatus::NeedsAttention : null,
        ], fn ($value) => $value !== null))->save();
    }

    /**
     * Point a remote account's feed at a ledger, or at nothing.
     *
     * A ledger is fed by at most one remote account (the unique index says so,
     * and two feeds would fight over every row's identity). A live feed keeps
     * it: linking elsewhere is refused. Two holders give it up, in the same
     * transaction: a feed from a connection that is no longer Active (how a
     * ledger moves from a dead connection to its replacement), and a live feed
     * on a provider that is no longer offered, taken by a feed on the one that
     * is (the drain — one ledger at a time, while the old connection keeps
     * syncing the rest).
     *
     * $takeOver lets the caller release a live feed too, for the one path that
     * has shown its owner what that costs (the confirm dialog); everything else
     * still refuses it.
     *
     * The new feed starts where the old one stopped, not today; see
     * handoverFrom(). An explicit $syncFrom still wins.
     *
     * @throws ConnectionRefused
     */
    public function link(RemoteAccount $remote, ?Account $account, ?CarbonImmutable $syncFrom = null, bool $takeOver = false): void
    {
        if ($account === null) {
            $remote->forceFill(['account_id' => null])->save();

            return;
        }

        if ((int) $account->user_id !== (int) $remote->user_id) {
            throw new ConnectionRefused('That ledger belongs to someone else.');
        }

        DB::transaction(function () use ($remote, $account, $syncFrom, $takeOver) {
            $holder = RemoteAccount::query()
                ->where('account_id', $account->id)
                ->whereKeyNot($remote->id)
                ->with('connection')
                ->lockForUpdate()
                ->first();

            if ($holder !== null) {
                if (! $takeOver && $this->keeps($holder, $remote)) {
                    throw new ConnectionRefused("{$account->name} is already fed by {$holder->name}. Unlink that first.");
                }
                $holder->forceFill(['account_id' => null])->save();
            }

            $remote->forceFill([
                'account_id' => $account->id,
                'sync_from' => ($syncFrom ?? $this->suggestedSyncFrom($remote, $account))->toDateString(),
            ])->save();
        });
    }

    /**
     * A new ledger for a bank account the user has no ledger for yet, ready to
     * be linked. Named for the bank account (made unique among the owner's
     * ledgers), typed as the provider says or else from its name, and opened at the bank's reported
     * balance on the day the bank read it, less $carrying, the written rows
     * moving in with the feed from the ledger it leaves. Not linked here —
     * link() does that, so the two share one rule about who may hold a ledger.
     *
     * The history the feed writes next is dated inside that balance, so the
     * opening-balance rule (OpeningBalance) takes it back out as it lands.
     * Subtracting the staged rows here instead was right only once the
     * connection had synced: a fresh connection fetches its history after the
     * link, so the ledger opened at the bank's balance and then took up to 90
     * days on top of it.
     */
    public function createLedgerFor(RemoteAccount $remote, float $carrying = 0.0): Account
    {
        $today = UserClock::today()->toImmutable();
        $readOn = $remote->balance_as_of === null ? $today : CarbonImmutable::parse($remote->balance_as_of->toDateString())->min($today);

        $base = mb_substr(trim($remote->name) ?: 'Bank account', 0, 60);
        $name = $base;
        for ($n = 2; Account::query()->where('user_id', $remote->user_id)->where('name', $name)->exists(); $n++) {
            $suffix = " ({$n})";
            $name = mb_substr($base, 0, 60 - mb_strlen($suffix)).$suffix;
        }

        $account = new Account([
            'name' => $name,
            'type' => $remote->account_type ?? AccountType::guessFromName($remote->name),
            'institution' => $remote->institution === null ? null : mb_substr($remote->institution, 0, 60),
            'starting_balance' => round(((float) $remote->balance) - $carrying, 2),
            'started_on' => $readOn->toDateString(),
            'balance_as_of' => $readOn->toDateString(),
            'active' => true,
            'show_in_menu' => true,
        ]);
        $account->forceFill(['user_id' => $remote->user_id])->save();

        return $account;
    }

    /**
     * Which written rows would travel with a feed from $from to $to ($to null
     * when the target is a ledger not made yet, so nothing there can collide).
     * Only rows this feed wrote and nobody has since re-sourced. A linked row
     * goes with the rest, since each side is its own bank's record, unless its
     * other side is already in the target: a transfer cannot be between a
     * ledger and itself. Anything the target already holds — the same bank id,
     * the same fingerprint, or a same-amount row within the near-match window —
     * stays, by the same two dedupe tiers the importers use.
     */
    public function planMove(RemoteAccount $remote, ?Account $from, ?Account $to): MovePlan
    {
        if ($from === null) {
            return new MovePlan;
        }

        $rows = Transaction::query()
            ->where('account_id', $from->id)
            ->where('source', TransactionSource::Sync)
            ->whereIn('id', RemoteTransaction::query()
                ->where('remote_account_id', $remote->id)
                ->where('state', RemoteTransactionState::Written)
                ->whereNotNull('transaction_id')
                ->select('transaction_id'))
            ->orderBy('date')->orderBy('id')
            ->get(['id', 'date', 'amount', 'fingerprint', 'external_id', 'transfer_id']);

        $linked = $rows->pluck('transfer_id')->filter();
        $inTarget = $to === null || $linked->isEmpty()
            ? collect()
            : $to->transactions()->whereIn('id', $linked)->pluck('id')->flip();
        $candidates = $rows->reject(fn (Transaction $t) => $inTarget->has($t->transfer_id))->values();
        $transfers = $rows->count() - $candidates->count();

        $keep = $candidates;
        $duplicates = 0;
        if ($to !== null && $to->id !== $from->id && $candidates->isNotEmpty()) {
            // The exact tier is asked against the target alone, not through
            // DuplicateDetector::isExactDuplicate(): that one also flags a repeat
            // inside the batch, which for a file is a doubled row, but here two
            // identical rows are two real bank transactions with their own ids,
            // and the second would be stranded in the old ledger.
            $ids = $to->transactions()->whereNotNull('external_id')->pluck('external_id')->flip();
            $prints = $to->transactions()->whereNotNull('fingerprint')->pluck('fingerprint')->flip();
            $batch = $candidates->map(fn (Transaction $t) => [
                'date' => $t->date->toDateString(),
                'amount' => (float) $t->amount,
                'fingerprint' => $t->fingerprint,
                'error' => null,
                'duplicate' => isset($ids[$t->external_id]) || isset($prints[$t->fingerprint]),
                'possible_duplicate' => false,
                'duplicate_of' => null,
            ])->all();
            $batch = (new DuplicateDetector($to))->flagNearMatches($batch);

            $keep = $candidates->reject(fn (Transaction $t, int $i) => $batch[$i]['duplicate'] || $batch[$i]['possible_duplicate'])->values();
            $duplicates = $candidates->count() - $keep->count();
        }

        return new MovePlan(
            ids: $keep->pluck('id')->map(fn ($id) => (int) $id)->all(),
            sum: round((float) $keep->sum(fn (Transaction $t) => (float) $t->amount), 2),
            written: $rows->count(),
            transfers: $transfers,
            duplicates: $duplicates,
        );
    }

    /**
     * The ledger holding this feed's newest written row — derived from the
     * staging rows' transaction links, so it needs no column of its own. Null
     * when the feed has written nothing that is still in a ledger.
     */
    public function lastWrittenLedger(RemoteAccount $remote): ?Account
    {
        $accountId = Transaction::query()
            ->whereIn('id', RemoteTransaction::query()
                ->where('remote_account_id', $remote->id)
                ->where('state', RemoteTransactionState::Written)
                ->whereNotNull('transaction_id')
                ->select('transaction_id'))
            ->orderByDesc('date')->orderByDesc('id')
            ->value('account_id');

        return $accountId === null ? null : Account::query()->find($accountId);
    }

    /**
     * How many rows this feed wrote whose ledger transaction has since been
     * deleted: Written, but pointing at nothing. "A decided row stays
     * decided" keeps them from coming back on their own; reset() is the
     * owner's way to overrule that.
     */
    public function resettable(RemoteAccount $remote): int
    {
        return $this->deletedWritten($remote)->count();
    }

    /**
     * Return those rows to staging, so the next link writes them again from
     * its import date through the duplicate tiers, as a deleted ledger's rows
     * are (Account::deleting). Rows still in a ledger are left alone: putting
     * them back would only write them twice.
     */
    public function reset(RemoteAccount $remote): int
    {
        return $this->deletedWritten($remote)->update(['state' => RemoteTransactionState::Staged]);
    }

    private function deletedWritten(RemoteAccount $remote): Builder
    {
        return RemoteTransaction::query()
            ->where('remote_account_id', $remote->id)
            ->where('state', RemoteTransactionState::Written)
            ->whereNull('transaction_id');
    }

    /**
     * Re-point the planned rows at their new ledger. Bypasses model events on
     * purpose: nothing a fingerprint reads changes. The plan is worked out
     * before the link's transaction opens, so the update restates what a
     * plan may hold — the target owner's synced rows — rather than trusting
     * the ids alone. The confirm says the old ledger's balance changes by what
     * leaves it, so the opening-balance rule's mark is dropped rather than
     * settled: the new ledger's starting balance never took these rows in.
     */
    public function moveWrittenRows(MovePlan $plan, Account $to): int
    {
        foreach (array_chunk($plan->ids, 500) as $chunk) {
            Transaction::query()
                ->whereIn('id', $chunk)
                ->where('user_id', $to->user_id)
                ->where('source', TransactionSource::Sync)
                ->update(['account_id' => $to->id, 'in_opening' => false]);
        }

        return $plan->movable();
    }

    /**
     * What saving this change would do, for the confirm dialog. $target is a
     * ledger, the word "new", or null for unlinked. Only a change to a feed
     * that is already linked, one that takes a ledger from another live feed,
     * or one that could reset deleted rows needs confirming; a first link to a
     * free ledger is the ordinary path and asks nothing.
     */
    public function previewLink(RemoteAccount $remote, Account|string|null $target, ?CarbonImmutable $syncFrom): LinkImpact
    {
        $current = $remote->account_id === null ? null : Account::query()->find($remote->account_id);
        $creating = $target === 'new';
        $targetAccount = $target instanceof Account ? $target : null;
        $linked = $current !== null;
        // Where the rows that could move live: the linked ledger, or — for a feed
        // unlinked earlier — the ledger it last wrote into, so unlinking first and
        // linking elsewhere second does not lose the offer.
        $source = $current ?? $this->lastWrittenLedger($remote);

        $changesLedger = $creating || ($targetAccount?->id !== $current?->id);
        $unlinking = $linked && $target === null;

        $holder = $targetAccount === null ? null : RemoteAccount::query()
            ->where('account_id', $targetAccount->id)->whereKeyNot($remote->id)->with('connection')->first();
        $takeOverFrom = $holder !== null && $this->keeps($holder, $remote)
            ? $holder->name.' ('.($holder->connection->label ?? $holder->connection->provider).')'
            : null;

        $currentFrom = $remote->sync_from ? CarbonImmutable::instance($remote->sync_from) : null;
        $dateChanged = $syncFrom !== null && ($currentFrom === null || ! $syncFrom->isSameDay($currentFrom));

        $effective = $syncFrom ?? $this->suggestedStart($remote, $targetAccount)[0];
        $stagedToWrite = $target === null ? 0 : $remote->remoteTransactions()
            ->where('state', RemoteTransactionState::Staged)->whereNotNull('posted_on')
            ->whereDate('posted_on', '>=', $effective->toDateString())->count();

        $move = $source !== null && $target !== null && ($creating || $source->id !== $targetAccount?->id)
            ? $this->planMove($remote, $source, $targetAccount)
            : new MovePlan;

        // Only "Not linked / Reset" offers a reset, so only it counts one.
        $resettable = $target === null ? $this->resettable($remote) : 0;

        return new LinkImpact(
            needsConfirm: ($linked && ($unlinking || $changesLedger || $dateChanged)) || $takeOverFrom !== null || $move->movable() > 0 || $resettable > 0,
            currentlyLinked: $linked,
            resettable: $resettable,
            unlinking: $unlinking,
            changesLedger: $changesLedger,
            creating: $creating,
            fromLedger: $source?->name,
            toLedger: $creating ? null : $targetAccount?->name,
            move: $move,
            takeOverFrom: $takeOverFrom,
            stagedToWrite: $stagedToWrite,
            currentFrom: $currentFrom?->toDateString(),
            newFrom: $syncFrom?->toDateString(),
            dateChanged: $dateChanged,
        );
    }

    /**
     * Where a feed into this ledger should start: its own start if it already
     * feeds this ledger, the handover date if another feed has written into
     * it, otherwise the feed's own start, otherwise today — what the ledger
     * holds before the day it is linked is left alone. Public so the console
     * and the Accounts page offer the same default.
     *
     * The first case is not a shortcut. Re-saving a link unchanged used to
     * recompute the handover from the feed's *own* rows, moving its start
     * back by the near-match window and writing days from before the date its
     * owner chose.
     */
    public function suggestedSyncFrom(RemoteAccount $remote, Account $account): CarbonImmutable
    {
        return $this->suggestedStart($remote, $account)[0];
    }

    /**
     * suggestedSyncFrom() and which of its cases answered — 'current' (the
     * feed's own start), 'handover' (where the ledger's last feed stopped),
     * 'everything' or 'today' — so the Accounts page can say why a date is the
     * default.
     *
     * A null $account is a ledger not made yet. No feed has written into it
     * and nothing else is in it, so it takes everything the connection has
     * received (BankConnection::availableFrom()), unless the feed already has
     * a start of its own — a feed moving into it carries on from there. An
     * existing ledger no feed has written into is read for what it already
     * holds (ownHistoryStart()): 'clear' when nothing in it falls inside what
     * the bank has sent, 'ledger' where its own rows leave off otherwise.
     *
     * @return array{0: CarbonImmutable, 1: 'current'|'handover'|'everything'|'clear'|'ledger'}
     */
    public function suggestedStart(RemoteAccount $remote, ?Account $account): array
    {
        if ($account !== null && (int) $remote->account_id === (int) $account->id && $remote->sync_from !== null) {
            return [CarbonImmutable::instance($remote->sync_from), 'current'];
        }

        $handover = $account === null ? null : $this->handoverFrom($account);

        return match (true) {
            $handover !== null => [$handover, 'handover'],
            $remote->sync_from !== null => [CarbonImmutable::instance($remote->sync_from), 'current'],
            $account === null => [$remote->availableFrom(), 'everything'],
            default => $this->ownHistoryStart($remote, $account),
        };
    }

    /**
     * Where a first feed into a ledger that already holds rows of its own —
     * typed, or imported from a CSV — should start. Starting today, which is
     * what this used to answer without looking, threw away everything the bank
     * had already sent even when the ledger was empty, or its imports had
     * stopped weeks earlier. So the ledger's own rows inside the window the
     * bank can supply decide it: none there, and everything received repeats
     * nothing ('clear'); some, and the feed picks up where the newest leaves
     * off, less the near-match window ('ledger') — the handover arithmetic,
     * since the rows in that overlap meet the duplicate tiers and are held,
     * never written twice. Never before the oldest day received.
     *
     * @return array{0: CarbonImmutable, 1: 'clear'|'ledger'}
     */
    private function ownHistoryStart(RemoteAccount $remote, Account $account): array
    {
        $floor = $remote->availableFrom();
        $newest = Transaction::query()
            ->where('account_id', $account->id)
            ->where('source', '!=', TransactionSource::Sync)
            ->where('date', '>=', $floor->toDateString())
            ->max('date');

        return $newest === null
            ? [$floor, 'clear']
            : [$this->pickUpAfter($newest)->max($floor), 'ledger'];
    }

    /**
     * The day after $newest less the near-match window, and never later than
     * today: SimpleFIN's demo bridge dates rows days ahead, and a start in the
     * future would skip today's.
     */
    private function pickUpAfter(string $newest): CarbonImmutable
    {
        return CarbonImmutable::parse($newest)->addDay()->subDays(DuplicateDetector::NEAR_MATCH_DAYS)->startOfDay()->min(UserClock::today()->toImmutable());
    }

    /**
     * The handover rule: a ledger moving to a new feed picks up from the day
     * after the newest row a feed wrote into it, less the near-match window.
     * Starting "today" instead lost every day between the old feed's last
     * sync and the link — for a connection that sat in NeedsAttention for a
     * month, a month of transactions. The overlap is safe because those rows
     * meet the duplicate tiers (App\Import\DuplicateDetector) and are held
     * rather than written twice: another provider's id never matches, but the
     * same amount within the window does. Never later than today
     * (pickUpAfter()).
     */
    public function handoverFrom(Account $account): ?CarbonImmutable
    {
        $newest = Transaction::query()
            ->where('account_id', $account->id)
            ->where('source', TransactionSource::Sync)
            ->max('date');

        return $newest === null ? null : $this->pickUpAfter($newest);
    }

    /**
     * Whether the feed holding a ledger keeps it against $remote: it does while
     * its connection is Active, unless it is on a provider no longer offered
     * to its owner and $remote is on the one that is. Public so a ledger picker offers
     * exactly the ledgers link() will accept.
     */
    public function keeps(RemoteAccount $holder, RemoteAccount $remote): bool
    {
        if ($holder->connection->status !== BankConnectionStatus::Active) {
            return false;
        }

        $remote->loadMissing('connection.user');
        $offered = $this->providers->offered($remote->connection->user)?->key();

        return $offered === null
            || $holder->connection->provider === $offered
            || $remote->connection->provider !== $offered;
    }

    /**
     * Stop a connection for good: it stops syncing, its ledger links are
     * released for a replacement to take, its credential is wiped here and
     * removed at the provider where the provider allows it (queued and retried).
     *
     * The connection, its bank accounts and its **written** rows stay, as the
     * record of what it brought in. Every row it never wrote — staged, pending,
     * held, dismissed, vanished — is deleted: a disconnected connection is
     * never reconnected, so nothing could ever promote, review or restore one,
     * and keeping them kept a copy of the bank's transactions (an unlinked
     * account's included) with no purpose left. The written rows do not guard
     * a new connection to the same accounts either, whose staging identity is
     * its own; the handover start is what bounds a rewrite there.
     */
    public function disconnect(BankConnection $connection): void
    {
        $secret = $connection->credentials ?? [];

        DB::transaction(function () use ($connection) {
            RemoteTransaction::query()
                ->whereIn('remote_account_id', $connection->remoteAccounts()->select('id'))
                ->where('state', '!=', RemoteTransactionState::Written)
                ->delete();
            $connection->remoteAccounts()->update(['account_id' => null]);
            $connection->credentials = [];
            $connection->forceFill(['status' => BankConnectionStatus::Disconnected])->save();
            // Disconnect is how a person stops (the consent's "How to stop").
            BankConsent::withdraw(BankConsent::query()->where('bank_connection_id', $connection->id));
        });

        // After the commit: an outbound call that fails must not undo the
        // disconnect, and one that succeeds must not happen for a rollback.
        $connection->removeAtProvider($secret);
    }

    /** @throws ConnectionRefused */
    private function served(string $provider): Contracts\BankDataProvider
    {
        return $this->providers->served()[$provider]
            ?? throw new ConnectionRefused("Bank sync through [{$provider}] is no longer served on this server.");
    }
}
