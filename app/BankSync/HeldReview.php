<?php

namespace App\BankSync;

use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Import\DuplicateDetector;
use App\Import\ImportCategoryResolver;
use App\Import\LedgerWriter;
use App\Models\Account;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a held bank row's owner can do about it — the held-review rule in
 * docs/bank-sync-rules.md. A dedupe tier flags and never decides (the dedupe
 * rule), so promotion holds a flagged row instead of writing it, and this is
 * where the deciding happens:
 *
 *  - **same**: it *is* the ledger row it resembles. That row takes the bank's
 *    id, so "the id beats the fingerprint" holds from then on and no feed
 *    holds it again;
 *  - **add**: it is a second, genuine transaction. Written exactly as
 *    promotion would have written it;
 *  - **dismiss**: it does not belong in the ledger.
 *
 * Every answer leaves the row decided ("a decided row stays decided"), and
 * every one refuses a row that is not Held, so a double post is inert.
 * A Dismiss and a "the same one" can both be taken back (restore(),
 * unpair()): the row returns to Held and is asked about again. A "different
 * one" is a transaction in the ledger, and deleting it is the ledger's job.
 *
 * The page lists only rows whose bank account feeds an active ledger: a held
 * row is a question about one ledger, and without one there is nothing to
 * compare it with or write it into.
 */
final class HeldReview
{
    /** How many dismissed rows the review page lists per ledger. */
    private const DISMISSED_SHOWN = 50;

    public function __construct(private LedgerWriter $writer) {}

    /**
     * Held rows per ledger, each beside the ledger row it resembles. `match`
     * is a row The same one can pair it with; failing that, `resembles` is
     * the row that most likely caused the hold, shown so its owner can look
     * at it but never offered as a pairing (lookalikes()).
     *
     * @return list<array{account: Account, remote: RemoteAccount, rows: list<array{held: RemoteTransaction, match: ?Transaction, resembles: ?Transaction}>}>
     */
    public function groups(int $userId): array
    {
        $groups = [];
        foreach ($this->feeds($userId) as $remote) {
            $held = $this->heldOn($remote)->get();
            if ($held->isEmpty()) {
                continue;
            }
            $matches = $this->matches($remote->account, $held);
            $lookalikes = $this->lookalikes(
                $remote->account,
                $held->reject(fn (RemoteTransaction $row) => isset($matches[$row->id])),
            );
            $groups[] = [
                'account' => $remote->account,
                'remote' => $remote,
                'rows' => $held->map(fn (RemoteTransaction $row) => [
                    'held' => $row,
                    'match' => $matches[$row->id] ?? null,
                    'resembles' => $lookalikes[$row->id] ?? null,
                ])->all(),
            ];
        }

        return $groups;
    }

    /**
     * How many rows wait on each ledger, for the ledger header and the nudge.
     *
     * @return array<int, int> ledger id => held rows
     */
    public function counts(int $userId): array
    {
        return RemoteTransaction::query()
            ->where('remote_transactions.user_id', $userId)
            ->where('state', RemoteTransactionState::Held)
            ->join('remote_accounts', 'remote_accounts.id', '=', 'remote_transactions.remote_account_id')
            ->join('accounts', 'accounts.id', '=', 'remote_accounts.account_id')
            ->where('accounts.active', true)
            ->groupBy('remote_accounts.account_id')
            ->selectRaw('remote_accounts.account_id as account_id, count(*) as total')
            ->pluck('total', 'account_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** Held rows that cannot be reviewed because their bank account feeds no active ledger. */
    public function unreachable(int $userId): int
    {
        $held = RemoteTransaction::query()->where('user_id', $userId)->where('state', RemoteTransactionState::Held)->count();

        return $held - array_sum($this->counts($userId));
    }

    /** It is a second, genuine transaction: write it as promotion would have. */
    public function add(RemoteTransaction $held): void
    {
        $account = $this->ledgerOf($held);
        $this->write($account, collect([$held]));
    }

    /** Every held row on one ledger, added in one write. Returns how many. */
    public function addAll(Account $account): int
    {
        return $this->write($account, $this->heldInto($account));
    }

    /** It does not belong in the ledger. */
    public function dismiss(RemoteTransaction $held): void
    {
        $this->ensureHeld($held);
        $held->forceFill(['state' => RemoteTransactionState::Dismissed])->save();
    }

    /** Every held row on one ledger, dismissed. Returns how many. */
    public function dismissAll(Account $account): int
    {
        $rows = $this->heldInto($account);
        RemoteTransaction::query()->whereKey($rows->pluck('id')->all())
            ->where('state', RemoteTransactionState::Held)
            ->update(['state' => RemoteTransactionState::Dismissed]);

        return $rows->count();
    }

    /**
     * Rows their owner dismissed, per ledger, newest first — so a Dismiss
     * pressed by mistake, or a Dismiss all that took a genuine transaction
     * with the repeats, can be seen and taken back. Without this list a
     * dismissed row was simply absent: no sync offers a decided row again,
     * and the ledger's balance drifted from the bank's with nothing saying
     * why. Capped per ledger; a dismissed row older than the cap is reached
     * by Restore all.
     *
     * @return list<array{account: Account, remote: RemoteAccount, rows: list<RemoteTransaction>, total: int}>
     */
    public function dismissed(int $userId): array
    {
        $groups = [];
        foreach ($this->feeds($userId) as $remote) {
            $query = $remote->remoteTransactions()->where('state', RemoteTransactionState::Dismissed);
            $total = (clone $query)->count();
            if ($total === 0) {
                continue;
            }
            $groups[] = [
                'account' => $remote->account,
                'remote' => $remote,
                'rows' => $query->orderByDesc('posted_on')->orderByDesc('id')->limit(self::DISMISSED_SHOWN)->get()->all(),
                'total' => $total,
            ];
        }

        return $groups;
    }

    /**
     * Take a Dismiss back: the row is Held again and waits on the review
     * page. Deliberately not written straight to the ledger — it was held
     * because it resembles something, and that question is still open.
     */
    public function restore(RemoteTransaction $dismissed): void
    {
        $restored = RemoteTransaction::query()->whereKey($dismissed->id)
            ->where('state', RemoteTransactionState::Dismissed)
            ->update(['state' => RemoteTransactionState::Held]);
        if ($restored === 0) {
            throw $this->refused('That transaction is not dismissed.');
        }
    }

    /** Every dismissed row on one ledger, held again. Returns how many. */
    public function restoreAll(Account $account): int
    {
        return RemoteTransaction::query()
            ->where('user_id', $account->user_id)
            ->where('state', RemoteTransactionState::Dismissed)
            ->whereIn('remote_account_id', RemoteAccount::query()->where('account_id', $account->id)->select('id'))
            ->update(['state' => RemoteTransactionState::Held]);
    }

    /**
     * It is the ledger row it resembles. That row takes the bank's id — the
     * one write to a transaction here, and a query update on purpose: the
     * fingerprint reads date, amount and payee, none of which moves, so there
     * is nothing for the saving hook to recompute (the bulk-edit rule's
     * reason). The ledger row keeps its own source, payee and category; only
     * its identity is settled.
     */
    public function same(RemoteTransaction $held, Transaction $existing): void
    {
        $account = $this->ledgerOf($held);

        if ((int) $existing->account_id !== (int) $account->id) {
            throw $this->refused('That transaction is not in the ledger this bank account feeds.');
        }
        if (Money::plain($existing->amount) !== Money::plain($held->amount)) {
            throw $this->refused('Those two amounts differ, so they are not the same transaction.');
        }
        if ($existing->external_id !== null && $existing->external_id !== $held->external_id) {
            throw $this->refused('That transaction is already paired with another row from the bank.');
        }

        DB::transaction(function () use ($held, $existing, $account) {
            $this->ensureHeld($held, lock: true);

            $holder = Transaction::query()->where('account_id', $account->id)->where('external_id', $held->external_id)->value('id');
            if ($holder !== null && (int) $holder !== (int) $existing->id) {
                throw $this->refused('Another transaction in this ledger already carries that bank row.');
            }
            if ($existing->external_id === null) {
                Transaction::query()->whereKey($existing->id)->update(['external_id' => $held->external_id]);
            }
            $held->forceFill([
                'state' => RemoteTransactionState::Written,
                'transaction_id' => $existing->id,
            ])->save();
        });
    }

    /**
     * Rows answered "the same one", per ledger, newest first, so a wrong
     * pairing can be seen and taken back (unpair()). A pairing is a Written
     * bank row whose ledger row the sync did not write. That is the one
     * thing same() leaves behind, and the only way such a row exists, since
     * promotion and "a different one" both write `source = Sync`. Capped per
     * ledger like the Dismissed list.
     *
     * @return list<array{account: Account, remote: RemoteAccount, rows: list<RemoteTransaction>, total: int}>
     */
    public function paired(int $userId): array
    {
        $groups = [];
        foreach ($this->feeds($userId) as $remote) {
            $query = $remote->remoteTransactions()
                ->where('state', RemoteTransactionState::Written)
                ->whereHas('transaction', fn ($q) => $q->where('source', '!=', TransactionSource::Sync));
            $total = (clone $query)->count();
            if ($total === 0) {
                continue;
            }
            $groups[] = [
                'account' => $remote->account,
                'remote' => $remote,
                'rows' => $query->with('transaction')->orderByDesc('updated_at')->orderByDesc('id')->limit(self::DISMISSED_SHOWN)->get()->all(),
                'total' => $total,
            ];
        }

        return $groups;
    }

    /**
     * Take back a wrong "the same one": the ledger row gives up the bank's id
     * and the bank row is Held again, beside the row it was paired with, so
     * the question is asked afresh. Like restore(), nothing is written to the
     * ledger here. The ledger row's other fields were never touched by the
     * pairing, so clearing the id is the whole undo, and it is a query update
     * for the reason same() gives (the fingerprint does not read the id).
     * Refused for a row the sync wrote itself: that is a transaction in the
     * ledger, and deleting it is the ledger's business.
     */
    public function unpair(RemoteTransaction $written): void
    {
        DB::transaction(function () use ($written) {
            $row = RemoteTransaction::query()->whereKey($written->id)->lockForUpdate()->first();
            $existing = $row?->transaction_id !== null ? Transaction::query()->find($row->transaction_id) : null;
            if ($row === null || $row->state !== RemoteTransactionState::Written || $existing === null) {
                throw $this->refused('That transaction is not paired with a ledger row.');
            }
            if ($existing->source === TransactionSource::Sync) {
                throw $this->refused('The sync wrote that transaction itself. Delete it from the ledger instead.');
            }

            if ($existing->external_id === $row->external_id) {
                Transaction::query()->whereKey($existing->id)->update(['external_id' => null]);
            }
            $row->forceFill([
                'state' => RemoteTransactionState::Held,
                'transaction_id' => null,
                'matched_transaction_id' => $existing->id,
            ])->save();
        });
    }

    /**
     * @param  Collection<int, RemoteTransaction>  $rows
     */
    private function write(Account $account, Collection $rows): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($account, $rows) {
            $rows = RemoteTransaction::query()->whereKey($rows->pluck('id')->all())
                ->where('state', RemoteTransactionState::Held)
                ->orderBy('posted_on')->orderBy('id')
                ->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw $this->refused('That transaction has already been decided.');
            }

            // The id beats the fingerprint: a ledger row already carrying this
            // bank id is the answer, and is reconnected rather than doubled.
            $inLedger = Transaction::query()
                ->where('account_id', $account->id)
                ->whereIn('external_id', $rows->pluck('external_id'))
                ->pluck('id', 'external_id');

            $categories = ImportCategoryResolver::forUser(
                (int) $account->user_id,
                $rows->contains(fn (RemoteTransaction $r) => $r->category_hint !== null),
                feedNames: true,
            );

            $batch = [];
            $byKey = [];
            foreach ($rows as $row) {
                if (isset($inLedger[$row->external_id])) {
                    $row->forceFill(['state' => RemoteTransactionState::Written, 'transaction_id' => $inLedger[$row->external_id]])->save();

                    continue;
                }
                $amount = (float) $row->amount;
                $byKey[$row->id] = $row;
                $batch[$row->id] = [
                    'date' => $row->posted_on->toDateString(),
                    'payee' => $row->payee,
                    'memo' => $row->memo,
                    'amount' => $amount,
                    'external_id' => $row->external_id,
                    ...$categories->resolve($row->payee, $row->memo, $row->category_hint ?? '', $amount),
                ];
            }

            $this->writer->write(
                $account,
                $batch,
                TransactionSource::Sync,
                TransactionStatus::Cleared,
                function (Transaction $transaction, int|string $key) use ($byKey, $batch) {
                    $byKey[$key]->forceFill([
                        'state' => RemoteTransactionState::Written,
                        'transaction_id' => $transaction->id,
                        'suggested_category_id' => $batch[$key]['category_id'] === null ? $batch[$key]['suggested_id'] : null,
                        'suggested_via' => $batch[$key]['category_id'] === null && $batch[$key]['suggested_id'] !== null ? $batch[$key]['suggested_via'] : null,
                        'resolved_via' => $batch[$key]['resolved_via'] ?? null,
                    ])->save();
                },
            );
            // The opening-balance rule, as for a row the sync writes itself.
            $feedFrom = RemoteAccount::query()->whereKey($rows->first()->remote_account_id)->value('sync_from');
            OpeningBalance::absorb($account, $batch, $feedFrom === null ? null : CarbonImmutable::parse($feedFrom));

            return $rows->count();
        });
    }

    /**
     * The ledger row each held row resembles: the one recorded when it was
     * held while that row is still in this ledger, and otherwise the dedupe
     * rule's own near match worked out again — same amount, within the window,
     * nearest first, each ledger row claimed once. A row the bank has already
     * paired with something else is never offered.
     *
     * @param  Collection<int, RemoteTransaction>  $held
     * @return array<int, Transaction> held row id => ledger row
     */
    private function matches(Account $account, Collection $held): array
    {
        $recorded = Transaction::query()
            ->where('account_id', $account->id)
            ->whereKey($held->pluck('matched_transaction_id')->filter()->all())
            ->get()->keyBy('id');

        $matches = [];
        $claimed = [];
        foreach ($held as $row) {
            $existing = $recorded->get($row->matched_transaction_id);
            if ($existing !== null && $this->pairable($existing, $row)) {
                $matches[$row->id] = $existing;
                $claimed[$existing->id] = true;
            }
        }

        $rest = $held->reject(fn (RemoteTransaction $row) => isset($matches[$row->id]));
        if ($rest->isEmpty()) {
            return $matches;
        }

        $window = DuplicateDetector::NEAR_MATCH_DAYS;
        $pool = Transaction::query()
            ->where('account_id', $account->id)
            ->whereBetween('date', [
                $rest->min('posted_on')->subDays($window)->toDateString(),
                $rest->max('posted_on')->addDays($window)->toDateString(),
            ])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Transaction $t) => Money::plain($t->amount));

        $pairs = [];
        foreach ($rest as $row) {
            foreach ($pool->get(Money::plain($row->amount), []) as $existing) {
                $distance = (int) abs($row->posted_on->diffInDays($existing->date));
                if ($distance <= $window && $this->pairable($existing, $row)) {
                    $pairs[] = [$distance, $row, $existing];
                }
            }
        }
        usort($pairs, fn (array $a, array $b) => [$a[0], $a[1]->id, $a[2]->id] <=> [$b[0], $b[1]->id, $b[2]->id]);
        foreach ($pairs as [, $row, $existing]) {
            if (isset($claimed[$existing->id]) || isset($matches[$row->id])) {
                continue;
            }
            $claimed[$existing->id] = true;
            $matches[$row->id] = $existing;
        }

        return $matches;
    }

    /**
     * For a held row with nothing to pair, the ledger row it most likely was
     * held against: same amount within the near-match window, the exact
     * tier's fingerprint first, then the nearest date. Mostly this is a
     * repeat within one sync, whose twin was written with its own bank id, so
     * pairable() refuses it; otherwise a row another held row claimed. It is a
     * pointer for the reader, not an answer, so nothing is claimed and
     * pairable() is not asked.
     *
     * @param  Collection<int, RemoteTransaction>  $unmatched
     * @return array<int, Transaction> held row id => ledger row
     */
    private function lookalikes(Account $account, Collection $unmatched): array
    {
        if ($unmatched->isEmpty()) {
            return [];
        }

        $window = DuplicateDetector::NEAR_MATCH_DAYS;
        $pool = Transaction::query()
            ->where('account_id', $account->id)
            ->whereBetween('date', [
                $unmatched->min('posted_on')->subDays($window)->toDateString(),
                $unmatched->max('posted_on')->addDays($window)->toDateString(),
            ])
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Transaction $t) => Money::plain($t->amount));

        $lookalikes = [];
        foreach ($unmatched as $row) {
            $fingerprint = Transaction::fingerprintFor($row->posted_on->toDateString(), (float) $row->amount, $row->payee);
            $best = null;
            foreach ($pool->get(Money::plain($row->amount), []) as $existing) {
                $distance = (int) abs($row->posted_on->diffInDays($existing->date));
                if ($distance > $window) {
                    continue;
                }
                $rank = [$existing->fingerprint === $fingerprint ? 0 : 1, $distance, $existing->id];
                if ($best === null || $rank < $best[0]) {
                    $best = [$rank, $existing];
                }
            }
            if ($best !== null) {
                $lookalikes[$row->id] = $best[1];
            }
        }

        return $lookalikes;
    }

    private function pairable(Transaction $existing, RemoteTransaction $held): bool
    {
        return $existing->external_id === null || $existing->external_id === $held->external_id;
    }

    /** @return Collection<int, RemoteAccount> each with its active ledger loaded */
    private function feeds(int $userId): Collection
    {
        return RemoteAccount::query()
            ->where('user_id', $userId)
            ->whereNotNull('account_id')
            ->with('account')
            ->get()
            ->filter(fn (RemoteAccount $remote) => $remote->account !== null
                && $remote->account->active
                && (int) $remote->account->user_id === $userId)
            ->sortBy(fn (RemoteAccount $remote) => $remote->account->name)
            ->values();
    }

    private function heldOn(RemoteAccount $remote)
    {
        return $remote->remoteTransactions()
            ->where('state', RemoteTransactionState::Held)
            ->orderByDesc('posted_on')->orderByDesc('id');
    }

    /** @return Collection<int, RemoteTransaction> */
    private function heldInto(Account $account): Collection
    {
        return RemoteTransaction::query()
            ->where('user_id', $account->user_id)
            ->where('state', RemoteTransactionState::Held)
            ->whereIn('remote_account_id', RemoteAccount::query()->where('account_id', $account->id)->select('id'))
            ->get();
    }

    private function ledgerOf(RemoteTransaction $held): Account
    {
        $this->ensureHeld($held);
        $account = $held->remoteAccount?->account;
        if ($account === null || ! $account->active || (int) $account->user_id !== (int) $held->user_id) {
            throw $this->refused('That bank account does not feed a ledger right now. Link it on the Accounts page first.');
        }

        return $account;
    }

    private function ensureHeld(RemoteTransaction $held, bool $lock = false): void
    {
        $state = $lock
            ? RemoteTransaction::query()->whereKey($held->id)->lockForUpdate()->value('state')
            : $held->state;
        if ($state !== RemoteTransactionState::Held) {
            throw $this->refused('That transaction has already been decided.');
        }
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['bank' => $message]);
    }
}
