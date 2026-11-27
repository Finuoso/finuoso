<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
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
        'balance', 'available_balance', 'balance_as_of', 'account_id', 'sync_from', 'last_warning',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'available_balance' => 'decimal:2',
            'balance_as_of' => 'datetime',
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

    public function remoteTransactions(): HasMany
    {
        return $this->hasMany(RemoteTransaction::class);
    }
}
