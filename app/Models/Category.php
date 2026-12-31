<?php

namespace App\Models;

use App\Enums\CashFlow;
use App\Enums\PayrollPart;
use App\Enums\SpendingStyle;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'group_name', 'cash_flow', 'show_as', 'irregular', 'payroll_part', 'sort_order'];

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

    /**
     * The categories a debt may name as the line that pays it: expenses, which
     * is where every sample category for a loan or a card sits. Narrower than
     * moneyOut(), whose transfers are savings and retirement contributions.
     *
     * A line some debt already names stays in whatever its section, or editing
     * a debt linked before this rule would quietly unlink it.
     */
    public function scopePaysDebt(Builder $query): Builder
    {
        return $query->where(fn (Builder $either) => $either
            ->where('cash_flow', CashFlow::Expense)
            ->orWhereIn('id', DebtAccount::forUser()->whereNotNull('category_id')->select('category_id')));
    }

    protected function casts(): array
    {
        return [
            'cash_flow' => CashFlow::class,
            'show_as' => SpendingStyle::class,
            'irregular' => 'boolean',
            'payroll_part' => PayrollPart::class,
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
