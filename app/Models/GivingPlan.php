<?php

namespace App\Models;

use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One year's giving pool. `pool_amount` is authoritative and every reader takes
 * it; `pool_source` and `pool_derivation` are the recipe that produced it, kept
 * beside the figure rather than in front of it (the savings-goal derived-target
 * rule), so a change to the budget never silently moves what a user decided to
 * give. `category_id` is the budget line the plan is reconciled against.
 *
 * `pool_derivation` holds, for an income share: `pct`, `base` (GivingIncomeBase)
 * and `gross` (the typed figure, when that is the base).
 */
class GivingPlan extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['year', 'pool_amount', 'pool_source', 'pool_derivation', 'category_id'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'pool_amount' => 'decimal:2',
            'pool_source' => GivingPoolSource::class,
            'pool_derivation' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function pct(): ?float
    {
        $pct = $this->pool_derivation['pct'] ?? null;

        return $pct === null ? null : (float) $pct;
    }

    public function incomeBase(): GivingIncomeBase
    {
        return GivingIncomeBase::tryFrom($this->pool_derivation['base'] ?? '') ?? GivingIncomeBase::Budget;
    }

    public function gross(): ?float
    {
        $gross = $this->pool_derivation['gross'] ?? null;

        return $gross === null ? null : (float) $gross;
    }
}
