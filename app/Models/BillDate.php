<?php

namespace App\Models;

use App\Enums\BillDateStatus;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a bill's due dates that somebody answered or changed. `due_on` is the
 * date on the schedule and never moves: it is what says which date this is.
 * `by_hand` is a match the reader undid, which only they may make again.
 */
class BillDate extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['due_on', 'status', 'moved_to', 'amount', 'paid_on'];

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'status' => BillDateStatus::class,
            'moved_to' => 'date',
            'amount' => 'decimal:2',
            'paid_on' => 'date',
            'by_hand' => 'boolean',
        ];
    }

    /** The transaction that answered it, when one did. Written by BillMatcher. */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
