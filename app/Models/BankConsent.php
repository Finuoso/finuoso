<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's agreement to how Finuoso uses their bank data, written before a
 * connection is made or repaired (App\BankSync\BankConsentTerms). A record,
 * edited once at most, when it is withdrawn: nothing fills it from a request,
 * and `user_id` is set by the writer, since a row the quota could refuse would
 * block the connect it records. The consent rule in docs/bank-sync-rules.md.
 */
class BankConsent extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * Mark these agreements withdrawn, now: the person stopped. Called by every
     * way a connection ends (BankConnector::disconnect(), LedgerDataPurger,
     * anonymizeFor()), before the connection's row goes, since its delete
     * nulls the link. An agreement already withdrawn keeps its first date.
     *
     * @param  Builder<self>  $consents
     */
    public static function withdraw(Builder $consents): int
    {
        return $consents->whereNull('withdrawn_at')->update(['withdrawn_at' => now(), 'updated_at' => now()]);
    }

    /**
     * What a closed account leaves behind: which wording was agreed to, for which
     * provider, when, and when it ended. The address and browser go. They say who
     * agreed only beside an account, and with the account gone they are personal
     * data kept for nothing: Plaid's addendum asks for records of the consent and
     * its version, not of the person's device, and names no period to keep them.
     * The erased-identity half of the consent rule in docs/bank-sync-rules.md.
     */
    public static function anonymizeFor(int $userId): void
    {
        self::withdraw(self::query()->where('user_id', $userId));
        self::query()->where('user_id', $userId)->update(['ip_address' => null, 'user_agent' => null]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }
}
