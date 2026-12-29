<?php

namespace App\BankSync;

use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\RemoteAccount;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The opening-balance rule (docs/bank-sync-rules.md): a ledger's starting
 * balance was stated for the end of `balance_as_of`, so a feed row dated on or
 * before that day is already inside it. Writing one lowers the opening by the
 * row's amount instead of moving the balance, and `started_on`, where the
 * history begins, moves back past it. `balance_as_of` never moves here, so the
 * next batch is judged by the same day. The ledger's CSV import passes its rows
 * through here too (docs/csv-import-rules.md); a row typed by hand does not.
 * A row taken in is marked `in_opening`, and deleting or correcting it settles
 * the starting balance again, from Transaction's own hooks.
 *
 * Why: `Account::currentBalance()` is the opening plus every row, and
 * `started_on` bounds nothing. A ledger opened at today's balance (the first-run
 * setup, the Accounts page, or a new ledger made from a bank account before its
 * history had arrived) took up to 90 days of history on top of a balance that
 * already held it. Done as the rows are written rather than when the feed is
 * linked, because a fresh connection fetches its history only after the link.
 */
final class OpeningBalance
{
    /** Whether a row dated $date (Y-m-d) is already inside this ledger's starting balance. */
    public static function covers(Account $account, string $date): bool
    {
        return $date <= $account->balanceStatedOn()->toDateString();
    }

    /**
     * @param  array<int|string, Transaction>  $written  rows a feed or a file has just put into $account
     * @param  ?RemoteAccount  $feed  the feed that wrote them. The opening moves back past its own start (`sync_from`). Null for a file.
     */
    public static function absorb(Account $account, array $written, ?RemoteAccount $feed = null): void
    {
        DB::transaction(function () use ($account, $written, $feed) {
            $ledger = Account::query()->lockForUpdate()->find($account->id);
            if ($ledger === null || $written === []) {
                return;
            }

            $startedOn = CarbonImmutable::instance($ledger->started_on);
            // A row the bank posts after the feed's first sync and dates before
            // it was in no balance yet, so it counts.
            $late = $feed !== null && ! self::firstSync($feed, $ledger, count($written));
            $inside = collect($written)->filter(fn (Transaction $row) => self::covers($ledger, $row->date->toDateString())
                && (! $late || $row->date->toDateString() <= $startedOn->toDateString()));
            if ($inside->isEmpty()) {
                return;
            }

            $first = CarbonImmutable::instance($inside->min('date'));
            if ($feed?->sync_from !== null) {
                $first = $first->min(CarbonImmutable::instance($feed->sync_from));
            }

            // Marked so that undoing a row can undo this too (release(), settle()).
            foreach ($inside->pluck('id')->chunk(500) as $ids) {
                Transaction::query()->whereKey($ids)->update(['in_opening' => true]);
            }

            $ledger->forceFill([
                'starting_balance' => round((float) $ledger->starting_balance - $inside->sum(fn (Transaction $row) => (float) $row->amount), 2),
                'started_on' => $startedOn->min($first->subDay())->toDateString(),
                // Written even though it does not move: a null reads as
                // `started_on`, which is moving.
                'balance_as_of' => $ledger->balanceStatedOn()->toDateString(),
            ])->save();
            $account->setRawAttributes($ledger->getAttributes(), true);
        });
    }

    /**
     * Rows about to be deleted from $account: what the marked ones took out of
     * the starting balance goes back, so today's balance stays where it is. The
     * ledger's lock comes first and the marks are cleared behind it, so a second
     * press of Delete finds nothing left to give back.
     *
     * @param  Builder<Transaction>  $rows
     */
    public static function release(int $accountId, Builder $rows): void
    {
        DB::transaction(function () use ($accountId, $rows) {
            $ledger = Account::query()->lockForUpdate()->find($accountId);
            $marked = (clone $rows)->where('account_id', $accountId)->where('in_opening', true);
            $sum = (float) (clone $marked)->lockForUpdate()->sum('amount');
            if ($ledger === null || $marked->update(['in_opening' => false]) === 0) {
                return;
            }

            $ledger->update(['starting_balance' => round((float) $ledger->starting_balance + $sum, 2)]);
        });
    }

    /**
     * A row about to be saved with another amount, date or ledger. A marked one
     * still dated inside the starting balance changes that balance by the
     * difference; one that has left it gives its amount back and counts from
     * then on like any other row.
     */
    public static function settle(Transaction $edited): void
    {
        DB::transaction(function () use ($edited) {
            $accountId = (int) $edited->getOriginal('account_id');
            $ledger = Account::query()->lockForUpdate()->find($accountId);
            $stored = Transaction::query()->whereKey($edited->id)->where('in_opening', true)->lockForUpdate()->first();
            if ($ledger === null || $stored === null) {
                return;
            }

            $date = CarbonImmutable::instance($edited->date);
            if ((int) $edited->account_id !== $accountId || ! self::covers($ledger, $date->toDateString())) {
                self::release($accountId, Transaction::query()->whereKey($edited->id));

                return;
            }

            $ledger->update([
                'starting_balance' => round((float) $ledger->starting_balance + (float) $stored->amount - (float) $edited->amount, 2),
                'started_on' => CarbonImmutable::instance($ledger->started_on)->min($date->subDay())->toDateString(),
            ]);
        });
    }

    /**
     * The owner has stated the starting balance again, so it is the figure they
     * typed and every row counts on top of it: no row is taken out of it now.
     */
    public static function restate(Account $account): void
    {
        $account->transactions()->where('in_opening', true)->update(['in_opening' => false]);
    }

    /**
     * The owner has said what the bank shows at the end of $day. The starting
     * balance becomes whatever makes the cleared rows add up to it, and
     * `started_on` stays, since the history has not moved. Those rows are then
     * inside the figure, so they are marked and the rest are not: deleting a
     * doubled one later, or importing a missing one, leaves the figure alone.
     */
    public static function stateFromBank(Account $account, float $balance, CarbonImmutable $day): void
    {
        DB::transaction(function () use ($account, $balance, $day) {
            $ledger = Account::query()->lockForUpdate()->findOrFail($account->id);
            $inside = fn () => $ledger->transactions()
                ->where('status', TransactionStatus::Cleared)
                ->whereDate('date', '<=', $day->toDateString());

            self::restate($ledger);
            $sum = (float) $inside()->sum('amount');
            $inside()->update(['in_opening' => true]);

            $ledger->update([
                'starting_balance' => round($balance - $sum, 2),
                'started_on' => CarbonImmutable::instance($ledger->started_on)->min($day)->toDateString(),
                'balance_as_of' => $day->toDateString(),
            ]);
            $account->setRawAttributes($ledger->getAttributes(), true);
        });
    }

    /**
     * Whether the batch of $batch rows this feed has just written belongs to its
     * first sync into the ledger: history, rather than news. True until the
     * connection has finished a sync, since a provider still gathering history
     * sends it over several (the history rule), and for a feed linked later,
     * while it has written nothing here before. A written row whose transaction
     * is gone was deleted by its owner, and still counts as written.
     */
    private static function firstSync(RemoteAccount $feed, Account $ledger, int $batch): bool
    {
        return $feed->connection->last_synced_at === null
            || $feed->remoteTransactions()
                ->where('state', RemoteTransactionState::Written)
                ->where(fn ($q) => $q->whereNull('transaction_id')
                    ->orWhereHas('transaction', fn ($q) => $q
                        ->where('account_id', $ledger->id)
                        ->where('source', TransactionSource::Sync)))
                ->count() <= $batch;
    }
}
