<?php

namespace App\Models;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'group_name', 'cash_flow', 'show_as', 'sort_order'];

    // sort_order has no validation rule in Store/UpdateCategoryRequest, so
    // $request->validated() never carries a user-supplied value for it — it's
    // only ever set by controller code computing it explicitly (category
    // creation, the drag-reorder endpoint), same as DashboardWidget::sort_order.

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('cash_flow')->orderBy('group_name')->orderBy('sort_order')->orderBy('name');
    }

    /**
     * The categories a funding link may name — everything except Cash In. See
     * CashFlow::leavesBudget(); linking an income category would count the same
     * dollars twice on both sides of the arithmetic.
     */
    public function scopeMoneyOut(Builder $query): Builder
    {
        return $query->whereIn(
            'cash_flow',
            array_map(
                fn (CashFlow $flow) => $flow->value,
                array_filter(CashFlow::cases(), fn (CashFlow $flow) => $flow->leavesBudget()),
            ),
        );
    }

    protected function casts(): array
    {
        return [
            'cash_flow' => CashFlow::class,
            'show_as' => SpendingStyle::class,
        ];
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function trackingEntries(): HasMany
    {
        return $this->hasMany(TrackingEntry::class);
    }
}
