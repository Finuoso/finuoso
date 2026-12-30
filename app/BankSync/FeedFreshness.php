<?php

namespace App\BankSync;

use App\Enums\BankConnectionStatus;
use App\Enums\BankFeedStatus;
use App\Models\RemoteAccount;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How one feed stands, and how recently the bank itself reported on the
 * account. The second is the per-account signal: a sync can succeed against a
 * bank that has stopped updating. One class because the Accounts page and
 * `/api/v1/accounts` both state it.
 */
final readonly class FeedFreshness
{
    /**
     * Days without a fresh report from the bank before a linked feed reads as
     * stale. The Bridge refreshes from banks about daily, so three days quiet
     * means the bank has stopped reporting even while every sync succeeds.
     */
    public const STALE_AFTER_DAYS = 3;

    private function __construct(
        public BankFeedStatus $status,
        /** The provider's own date, never past the reader's day. Null before the first report. */
        public ?CarbonInterface $asOf,
        /** An active feed whose bank has gone quiet. A paused one already says why. */
        public bool $stale,
    ) {}

    /** Reads the remote account's `connection`, so load it first over a list. */
    public static function of(RemoteAccount $remote): self
    {
        // By name: inside Eloquent, `connection` is also the database connection.
        $connection = $remote->getRelationValue('connection');
        $status = match (true) {
            $connection->status === BankConnectionStatus::NeedsAttention => BankFeedStatus::Paused,
            $remote->account_id === null => BankFeedStatus::NotLinked,
            default => BankFeedStatus::Active,
        };

        return new self(
            status: $status,
            asOf: $remote->balance_as_of?->copy()->startOfDay()->min(UserClock::today()),
            stale: $status === BankFeedStatus::Active && self::isStale($remote),
        );
    }

    /** The bank has reported before, and not lately. */
    public static function isStale(RemoteAccount $remote): bool
    {
        return $remote->balance_as_of !== null
            && $remote->balance_as_of->lessThan(CarbonImmutable::now()->subDays(self::STALE_AFTER_DAYS));
    }
}
