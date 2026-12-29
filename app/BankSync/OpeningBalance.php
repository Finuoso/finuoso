<?php

namespace App\BankSync;

use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\RemoteAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The opening-balance rule (docs/bank-sync-rules.md): a ledger's starting
 * balance was stated for the end of `balance_as_of`, so a feed row dated on or
 * before that day is already inside it. Writing one lowers the opening by the
 * row's amount instead of moving the balance, and `started_on`, where the
 * history begins, moves back past it. `balance_as_of` never moves here, so the
 * next batch is judged by the same day. The ledger's CSV import passes its rows
 * through here too (docs/csv-import-rules.md); a row typed by hand does not.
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
     * @param  array<int|string, array{date: string, amount: float|string}>  $rows  rows a feed or a file has just put into $account
     * @param  ?RemoteAccount  $feed  the feed that wrote them. The opening moves back past its own start (`sync_from`). Null for a file.
     */
    public static function absorb(Account $account, array $rows, ?RemoteAccount $feed = null): void
    {
        DB::transaction(function () use ($account, $rows, $feed) {
            $ledger = Account::query()->lockForUpdate()->find($account->id);
            if ($ledger === null || $rows === []) {
                return;
            }

            $startedOn = CarbonImmutable::instance($ledger->started_on);
            $inside = $feed === null || self::firstSync($feed, $ledger, count($rows))
                ? $rows
                // A row the bank posts after the feed's first sync and dates
                // before it was in no balance yet, so it counts.
                : array_filter($rows, fn (array $row) => $row['date'] <= $startedOn->toDateString());
            $inside = array_filter($inside, fn (array $row) => self::covers($ledger, $row['date']));
            if ($inside === []) {
                return;
            }

            $first = CarbonImmutable::parse(min(array_column($inside, 'date')));
            if ($feed?->sync_from !== null) {
                $first = $first->min(CarbonImmutable::instance($feed->sync_from));
            }

            $ledger->forceFill([
                'starting_balance' => round((float) $ledger->starting_balance - array_sum(array_column($inside, 'amount')), 2),
                'started_on' => $startedOn->min($first->subDay())->toDateString(),
                // Written even though it does not move: a null reads as
                // `started_on`, which is moving.
                'balance_as_of' => $ledger->balanceStatedOn()->toDateString(),
            ])->save();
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
