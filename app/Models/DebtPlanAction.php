<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move a plan makes to the debts before they are simulated — transfer this
 * balance, throw this lump sum at that card, refinance this rate.
 *
 * `type` names a class in App\DebtPlanning\Actions and `params` is that class's
 * own shape, validated by its rules() and read only by its apply(). Nothing
 * else in the app looks inside the JSON, which is what lets a new action kind
 * ship without a migration.
 */
class DebtPlanAction extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['plan_id', 'type', 'sort_order', 'params', 'note'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DebtPlan::class, 'plan_id');
    }
}
