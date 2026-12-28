<?php

namespace App\BankSync;

use App\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The opening-balance rule (docs/bank-sync-rules.md): a ledger's starting
 * balance is its balance at the end of `started_on`, so a feed row dated on or
 * before that day is already inside it. Writing one lowers the opening by the
 * row's amount instead of moving the balance, and the opening date moves back
 * to the day before the feed's first day, after which nothing a feed writes is
 * inside it any more. The ledger's CSV import passes its rows through here too
 * (docs/csv-import-rules.md); a row typed by hand does not.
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
        return $date <= CarbonImmutable::instance($account->started_on)->toDateString();
    }

    /**
     * @param  iterable<array{date: string, amount: float|string}>  $rows  rows a feed or a file has just put into $account
     * @param  ?CarbonImmutable  $feedFrom  the feed's own start (`sync_from`): the opening moves back past it, so a row the bank posts later is never mistaken for history. A file has none.
     */
    public static function absorb(Account $account, iterable $rows, ?CarbonImmutable $feedFrom = null): void
    {
        DB::transaction(function () use ($account, $rows, $feedFrom) {
            $ledger = Account::query()->lockForUpdate()->find($account->id);
            if ($ledger === null) {
                return;
            }

            $sum = 0.0;
            $oldest = null;
            foreach ($rows as $row) {
                if (! self::covers($ledger, $row['date'])) {
                    continue;
                }
                $sum += (float) $row['amount'];
                $oldest = $oldest === null || $row['date'] < $oldest ? $row['date'] : $oldest;
            }
            if ($oldest === null) {
                return;
            }

            $first = CarbonImmutable::parse($oldest);
            if ($feedFrom !== null && $feedFrom->lessThan($first)) {
                $first = $feedFrom;
            }

            $ledger->forceFill([
                'starting_balance' => round((float) $ledger->starting_balance - $sum, 2),
                'started_on' => $first->subDay()->toDateString(),
            ])->save();
            $account->setRawAttributes($ledger->getAttributes(), true);
        });
    }
}
