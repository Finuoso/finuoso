<?php

namespace App\Models;

use App\BankSync\BankSyncer;
use App\Enums\AccountType;
use App\Enums\RemoteTransactionState;
use App\Models\Concerns\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account as a provider reports it, and — once its owner links it — the
 * ledger account it feeds. `sync_from` is the first day the feed may write:
 * history before it is left to whatever the ledger already holds, so linking
 * an account with a year of imported CSV does not re-fight that year.
 */
class RemoteAccount extends Model
{
    use BelongsToUser;

    protected $fillable = [
        'bank_connection_id', 'external_id', 'name', 'institution', 'currency',
        'balance', 'available_balance', 'balance_as_of', 'account_type', 'account_id', 'sync_from', 'last_warning',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'available_balance' => 'decimal:2',
            'balance_as_of' => 'datetime',
            'account_type' => AccountType::class,
            'sync_from' => 'date',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Whether this bank account has never fed a ledger: not linked, and nothing
     * of it ever written. Only such an account's staging is held to the
     * unlinked-retention window (BankSyncer::pruneUnlinked()).
     */
    public function neverFed(): bool
    {
        return $this->account_id === null
            && ! $this->remoteTransactions()->where('state', RemoteTransactionState::Written)->exists();
    }

    /**
     * The oldest day "Import from" may offer for this bank account: what the
     * connection has received, and for one that has never fed a ledger no
     * older than the retention window — the rows before it were pruned.
     */
    public function availableFrom(): CarbonImmutable
    {
        // The relation by name: inside the model, $this->connection is
        // Eloquent's own database-connection property, not this relation.
        $floor = $this->getRelationValue('connection')->availableFrom();

        return $this->neverFed() ? $floor->max(BankSyncer::unlinkedRetentionFloor(CarbonImmutable::now())) : $floor;
    }

    public function remoteTransactions(): HasMany
    {
        return $this->hasMany(RemoteTransaction::class);
    }
}
