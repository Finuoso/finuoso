<?php

namespace App\Models;

use App\Enums\GivingLineSource;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of the budget lines a giving plan comes out of. `amount` is authoritative
 * and the source and `pct` are the recipe beside it (the pool-recipe rule),
 * except for the rest or a share of the plan, which move with the plan and store
 * no amount.
 */
class GivingPlanLine extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['giving_plan_id', 'category_id', 'source', 'pct', 'amount'];

    protected function casts(): array
    {
        return [
            'source' => GivingLineSource::class,
            'pct' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(GivingPlan::class, 'giving_plan_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
