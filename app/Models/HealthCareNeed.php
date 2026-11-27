<?php

namespace App\Models;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One kind of care one person expects ("Partner · Specialist visit · $215"),
 * with how many times it happens in a low, a likely and a bad year. The price
 * is the billed (allowed) amount, stated once; each plan's benefits table turns
 * it into what the household pays, and a plan that negotiates a different rate
 * carries its own price in health_need_prices.
 */
class HealthCareNeed extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * Set only on the break-even chart's synthetic "any bill": a bill of $X has
     * no service, so it is charged the plan's deductible and then its own
     * coinsurance, whatever the benefits table says about any one row. A plain
     * property rather than an attribute, so it can never be saved.
     */
    public bool $onHeadlineTerms = false;

    protected $fillable = [
        'member_id', 'name', 'service', 'unit_cost', 'low_count', 'medium_count', 'high_count',
        'sort_order', 'note',
    ];

    protected function casts(): array
    {
        return [
            'service' => HealthService::class,
            'unit_cost' => 'decimal:2',
            'low_count' => 'integer',
            'medium_count' => 'integer',
            'high_count' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(HealthMember::class, 'member_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(HealthNeedPrice::class, 'need_id');
    }

    public function countFor(HealthUsageLevel $level): int
    {
        return (int) $this->{$level->countColumn()};
    }

    /** The billed amount under one plan: its own negotiated price if set, else the need's. */
    public function priceFor(HealthPlan $plan): float
    {
        $override = $this->prices->firstWhere('plan_id', $plan->id);

        return (float) ($override?->unit_cost ?? $this->unit_cost);
    }
}
