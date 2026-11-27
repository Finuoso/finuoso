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

    protected $fillable = ['category_id', 'year', 'amount', 'note'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount' => 'decimal:2',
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
