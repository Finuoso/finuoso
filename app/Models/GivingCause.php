<?php

namespace App\Models;

use App\Enums\GivingCauseKind;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who or what a user gives to. A lasting record: what it gets is a per-year
 * GivingAllocation, so a cause given to every year is entered once. Archiving
 * takes it off the list for years it has nothing in, and keeps every year it does.
 */
class GivingCause extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'kind', 'note', 'sort_order', 'archived_at'];

    protected function casts(): array
    {
        return [
            'kind' => GivingCauseKind::class,
            'sort_order' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(GivingAllocation::class);
    }

    /**
     * The causes a year's grid lists: every live one, plus an archived one that
     * still holds an amount that year — archiving must never hide money.
     */
    public function scopeShownIn(Builder $query, int $year): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('archived_at')
            ->orWhereHas('allocations', fn (Builder $a) => $a->where('year', $year)));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
