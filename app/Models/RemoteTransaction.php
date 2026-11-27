<?php

namespace App\Models;

use App\Enums\RemoteTransactionState;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Every transaction a provider has reported, whatever became of it. The row
 * outlives the ledger row it produced, on purpose: its `external_id` is the
 * memory that keeps a deleted synced transaction from coming back on the next
 * sync. See the staging rule in docs/bank-sync-rules.md.
 */
class RemoteTransaction extends Model
{
    use BelongsToUser;

    protected $fillable = [
        'remote_account_id', 'external_id', 'posted_on', 'transacted_on', 'amount', 'payee', 'memo',
        'category_hint', 'suggested_category_id', 'suggested_via', 'resolved_via', 'state', 'transaction_id', 'matched_transaction_id', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'posted_on' => 'date',
            'transacted_on' => 'date',
            'amount' => 'decimal:2',
            'state' => RemoteTransactionState::class,
            'last_seen_at' => 'datetime',
        ];
    }

    public function remoteAccount(): BelongsTo
    {
        return $this->belongsTo(RemoteAccount::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** The ledger row a Held row was flagged against, while that row still exists. The held-review rule. */
    public function matched(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'matched_transaction_id');
    }
}
