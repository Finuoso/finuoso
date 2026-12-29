<?php

namespace App\BankSync;

use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\RemoteAccount;
use App\Support\UserClock;
use Carbon\CarbonImmutable;

/**
 * What a ledger says beside what its owner's bank says, for the ledger's
 * "Doesn't match your bank?" dialog (the set-from-bank rule in
 * docs/bank-sync-rules.md). The figure to compare is the *cleared* one, since a
 * bank has not seen an uncleared row, and the day is the one the bank's figure
 * is true at.
 *
 * That day is today, except on a ledger a feed writes into. There it is the day
 * the feed last read the balance: a purchase the bank shows today and the next
 * sync brings would otherwise be inside the figure and then counted again.
 */
final readonly class BankBalance
{
    public function __construct(
        public CarbonImmutable $day,
        /** The starting balance and every cleared row dated on or before the day. */
        public float $cleared,
        /** Cleared rows dated after the day: on the page's Cleared figure, not in the bank's. */
        public float $later = 0.0,
        /** Rows dated on or before the day that are not cleared, so not compared. */
        public int $uncleared = 0,
        /** What the feed last reported, on a ledger one writes into. */
        public ?float $reported = null,
        /** Rows from the bank waiting on the review page: in its figure, not in the ledger. */
        public int $held = 0,
        /** A feed writes here and has not read the balance lately, so there is no day to compare on. */
        public bool $needsSync = false,
    ) {}

    public static function for(Account $account): self
    {
        $today = UserClock::today()->toImmutable();
        $feed = config('finuoso.bank_sync.enabled')
            ? RemoteAccount::query()->where('account_id', $account->id)->with('connection')
                ->withCount(['remoteTransactions as held_count' => fn ($q) => $q->where('state', RemoteTransactionState::Held)])
                ->first()
            : null;
        $read = self::readOn($feed, $today);
        $day = $read ?? $today;

        $rows = fn () => $account->transactions()->whereDate('date', '<=', $day->toDateString());
        $cleared = round((float) $account->starting_balance
            + (float) $rows()->where('status', TransactionStatus::Cleared)->sum('amount'), 2);

        return new self(
            day: $day,
            cleared: $cleared,
            later: round($account->clearedBalance() - $cleared, 2),
            uncleared: $rows()->where('status', '!=', TransactionStatus::Cleared)->count(),
            reported: $read === null ? null : (float) $feed->balance,
            held: (int) ($feed->held_count ?? 0),
            needsSync: $feed !== null && $read === null,
        );
    }

    /** The day a working feed last read this balance, or null when it has not lately. */
    private static function readOn(?RemoteAccount $feed, CarbonImmutable $today): ?CarbonImmutable
    {
        if ($feed === null || $feed->balance === null || $feed->balance_as_of === null
            || $feed->connection->status !== BankConnectionStatus::Active
            || $feed->balance_as_of->lessThan(CarbonImmutable::now()->subDays(ConnectionsPanel::STALE_AFTER_DAYS))) {
            return null;
        }

        return CarbonImmutable::parse($feed->balance_as_of->toDateString())->min($today);
    }
}
