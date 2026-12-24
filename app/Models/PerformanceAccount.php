<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account the investment performance tool follows, or a benchmark the
 * others are compared with (docs/investment-performance-rules.md). A lasting
 * record: what it did is a PerformanceMonth per calendar month. Archiving takes
 * it off the entry tab and keeps every month it has.
 *
 * `strategy` is the user's own label for how the account is run ("index funds",
 * "managed"). It groups nothing and the arithmetic never reads it.
 */
class PerformanceAccount extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'strategy', 'is_benchmark', 'sort_order', 'archived_at'];

    protected function casts(): array
    {
        return [
            'is_benchmark' => 'boolean',
            'sort_order' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function months(): HasMany
    {
        return $this->hasMany(PerformanceMonth::class);
    }

    /**
     * The accounts a year lists: every live one, plus an archived one that still
     * holds a month that year. Archiving must never hide money.
     */
    public function scopeShownIn(Builder $query, int $year): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('archived_at')
            ->orWhereHas('months', fn (Builder $m) => $m->where('year', $year)));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
