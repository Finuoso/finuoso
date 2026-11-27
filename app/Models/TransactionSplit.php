<?php

namespace App\Models;

use App\Support\RowQuota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionSplit extends Model
{
    use HasFactory;

    protected $fillable = ['transaction_id', 'category_id', 'amount', 'memo', 'sort_order'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /**
     * The row-quota rule, asked here because this model has no user_id and so
     * no BelongsToUser hook to ask for it. The owner is read off the parent
     * transaction rather than the session, so a seeder, a factory or a console
     * command writing for someone is counted against the right account.
     */
    protected static function booted(): void
    {
        static::creating(function (self $row) {
            $owner = Transaction::query()->withoutGlobalScopes()->whereKey($row->transaction_id)->value('user_id');

            if ($owner === null) {
                return; // an orphan fails on its own foreign key; nothing to count against
            }

            $quota = app(RowQuota::class);
            $quota->ensureRoom(static::class, (int) $owner);
            $quota->record(static::class, (int) $owner);
        });
    }

    public static function quotaQuery(int $userId): Builder
    {
        return static::query()->whereIn(
            'transaction_id',
            Transaction::query()->withoutGlobalScopes()->where('user_id', $userId)->select('id'),
        );
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * No user_id of its own — ownership is transitive through the parent
     * transaction. Scoping through it here gives implicit route-model binding
     * the same "tampered id -> 404" property BelongsToUser gives every other
     * model (mirrors BudgetItem::resolveRouteBinding()).
     */
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->whereHas('transaction', fn ($q) => $q->forUser())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->first();
    }
}
