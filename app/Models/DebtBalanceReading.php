<?php

namespace App\Models;

use App\Enums\BalanceReadingKind;
use App\Models\Concerns\BelongsToUser;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A debt's balance on one day. Written by explicit callers rather than a model
 * hook, because only the writer knows whether the reader reported the figure
 * or the app moved it — see BalanceReadingKind and the progress rule in
 * docs/debt-rules.md.
 */
class DebtBalanceReading extends Model
{
    use BelongsToUser;

    protected $fillable = ['debt_account_id', 'balance', 'read_on', 'kind'];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'read_on' => 'date',
            'kind' => BalanceReadingKind::class,
        ];
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(DebtAccount::class, 'debt_account_id');
    }

    /**
     * Record the debt's current balance as today's reading, replacing any
     * earlier one from the same day.
     *
     * forceFill for the owner: `user_id` is out of $fillable (see
     * BelongsToUser), and a plan apply or a close-out writes for the debt's
     * owner, who is not necessarily resolvable as the signed-in user.
     */
    public static function record(DebtAccount $debt, BalanceReadingKind $kind, ?Carbon $today = null): void
    {
        $day = ($today ?? UserClock::today())->toDateString();

        // whereDate rather than firstOrNew's equality: the date cast stores a
        // time part on some drivers, so `read_on = '2026-10-19'` misses the row
        // it wrote and the unique index refuses the second insert.
        $reading = static::query()
            ->where('debt_account_id', $debt->id)
            ->whereDate('read_on', $day)
            ->first() ?? new static(['debt_account_id' => $debt->id]);

        $reading->forceFill([
            'read_on' => $day,
            'user_id' => $debt->user_id,
            'balance' => round((float) $debt->balance, 2),
            'kind' => $kind,
        ])->save();
    }
}
