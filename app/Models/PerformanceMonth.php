<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one account did in one calendar month. `ending_balance` is the figure the
 * statement shows; contributions and withdrawals are the money the user moved
 * in and out. `fees` are recorded for the reader and are already inside the
 * ending balance, so the return never subtracts them a second time.
 *
 * A null `starting_balance` means "where the previous month ended" (the
 * carried-balance rule); PerformanceCalculator resolves it.
 */
class PerformanceMonth extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'performance_account_id', 'year', 'month',
        'starting_balance', 'contributions', 'fees', 'withdrawals', 'ending_balance',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'starting_balance' => 'decimal:2',
            'contributions' => 'decimal:2',
            'fees' => 'decimal:2',
            'withdrawals' => 'decimal:2',
            'ending_balance' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PerformanceAccount::class, 'performance_account_id');
    }
}
