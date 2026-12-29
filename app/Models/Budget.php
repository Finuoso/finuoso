<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Budget extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['category_id', 'year', 'amount', 'note', 'placeholder'];

    /**
     * Placeholder rule: the first change to a figure, by any writer, makes it
     * the reader's own. Only the amount counts: a note says nothing about
     * whether the figure is still a guess. A write that sets `placeholder`
     * itself (the first-run setup) is left as it asked.
     */
    protected static function booted(): void
    {
        static::saving(function (Budget $budget) {
            if ($budget->exists && $budget->placeholder && $budget->isDirty('amount') && ! $budget->isDirty('placeholder')) {
                $budget->placeholder = false;
            }
        });
    }

    /**
     * Whether {year} holds only the first-run setup's untouched placeholders:
     * at least one row, none an ordinary figure and none itemized. Such a year
     * may be planned by the next-year wizard as if it had no budget (the
     * placeholder rule).
     */
    public static function isPlaceholderYear(int $year): bool
    {
        $rows = static::forUser()->where('year', $year);

        return (clone $rows)->exists()
            && (clone $rows)->where('placeholder', false)->doesntExist()
            && (clone $rows)->has('items')->doesntExist();
    }

    /** Whether the next-year wizard may write {year}: no budget yet, or only placeholders. */
    public static function canBePlanned(int $year): bool
    {
        return static::forUser()->where('year', $year)->doesntExist() || static::isPlaceholderYear($year);
    }

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount' => 'decimal:2',
            'placeholder' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BudgetItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Auto-rollup rule: a budget with items has a derived amount. Call inside
     * the same transaction as any item mutation.
     */
    public function syncAmountFromItems(): void
    {
        if ($this->items()->exists()) {
            $this->update(['amount' => $this->items()->sum('amount')]);
        }
    }

    public function isItemized(): bool
    {
        return $this->items()->exists();
    }
}
