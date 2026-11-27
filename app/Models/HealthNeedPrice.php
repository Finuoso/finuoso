<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one plan's network bills for one care need, where it differs from the need's own price. */
class HealthNeedPrice extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['need_id', 'plan_id', 'unit_cost'];

    protected function casts(): array
    {
        return ['unit_cost' => 'decimal:2'];
    }

    public function need(): BelongsTo
    {
        return $this->belongsTo(HealthCareNeed::class, 'need_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(HealthPlan::class, 'plan_id');
    }
}
