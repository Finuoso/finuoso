<?php

namespace App\BankSync;

use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\RemoteAccount;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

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
        return self::compare($account, self::feed($account));
    }

    /**
     * The ledger header's sentence when a feed's bank disagrees with the cleared
     * balance, or null (the drift-notice rule in docs/bank-sync-rules.md). Said
     * only when nothing ordinary explains the difference, since a notice that is
     * often wrong is one nobody reads: some banks count pending charges in the
     * balance they report, and some report a balance older than their newest rows.
     */
    public static function driftNote(Account $account): ?string
    {
        $feed = self::feed($account);
        if ($feed === null || self::unfinished($feed)) {
            return null;
        }
        $at = self::compare($account, $feed);
        if ($at->reported === null) {
            return null;
        }

        $cents = fn (float $amount) => (int) round($amount * 100);
        $drift = $cents($at->reported) - $cents($at->cleared);
        $later = $cents($at->later);
        $pending = $cents((float) $feed->remoteTransactions()->where('state', RemoteTransactionState::Pending)->sum('amount'));
        if (in_array($drift, [0, $later, $pending, $later + $pending], true)) {
            return null;
        }

        // As the dialog asks for it: what is owed reads positive, and more owed is more.
        $owed = $account->type->isLiability() && $at->reported <= 0;

        return sprintf(
            'Your bank said %s%s on %s, %s %s than Cleared that day.',
            $owed ? 'you owe ' : '',
            Number::currency(abs($at->reported) * ($owed || $at->reported >= 0 ? 1 : -1)),
            $at->day->format('M j'),
            Number::currency(abs($drift) / 100),
            ($drift > 0) === $owed ? 'less' : 'more',
        );
    }

    /** The feed writing into this ledger, or null while bank sync is off. */
    private static function feed(Account $account): ?RemoteAccount
    {
        return config('finuoso.bank_sync.enabled')
            ? RemoteAccount::query()->where('account_id', $account->id)->with('connection')
                ->withCount(['remoteTransactions as held_count' => fn ($q) => $q->where('state', RemoteTransactionState::Held)])
                ->first()
            : null;
    }

    /**
     * Whether the bank's balance is here and some of the rows behind it may not
     * be: a first sync still gathering history, a last sync that failed or came
     * back with a warning, or rows staged and not yet written.
     */
    private static function unfinished(RemoteAccount $feed): bool
    {
        return $feed->connection->last_synced_at === null
            || $feed->connection->last_error !== null
            || $feed->remoteTransactions()->where('state', RemoteTransactionState::Staged)
                ->when($feed->sync_from, fn ($q, $from) => $q->whereDate('posted_on', '>=', $from))
                ->exists();
    }

    private static function compare(Account $account, ?RemoteAccount $feed): self
    {
        $today = UserClock::today()->toImmutable();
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
