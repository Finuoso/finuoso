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
     * UserAccountDeleter), before the connection's row goes, since its delete
     * nulls the link. An agreement already withdrawn keeps its first date.
     *
     * @param  Builder<self>  $consents
     */
    public static function withdraw(Builder $consents): int
    {
        return $consents->whereNull('withdrawn_at')->update(['withdrawn_at' => now(), 'updated_at' => now()]);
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
