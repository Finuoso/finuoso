<?php

namespace App\Models;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one cause gets in one year: a dollar amount with a cadence, or a
 * percentage of that year's pool. The annual figure is never stored — it is
 * GivingPlanCalculator's, because a percentage row moves whenever the pool does.
 *
 * `category_id` is the budget line it comes out of that year, null for the plan's
 * main line, and `off_line` keeps it on none. Read both through
 * GivingLines::lineFor(), never on their own.
 */
class GivingAllocation extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['giving_cause_id', 'year', 'mode', 'value', 'cadence', 'category_id', 'off_line'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'mode' => GivingAllocationMode::class,
            'value' => 'decimal:2',
            'cadence' => GivingCadence::class,
            'off_line' => 'boolean',
        ];
    }

    public function cause(): BelongsTo
    {
        return $this->belongsTo(GivingCause::class, 'giving_cause_id');
    }
}
