<?php

namespace App\Models;

use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One year's giving pool. `pool_amount` is authoritative and every reader takes
 * it; `pool_source` and `pool_derivation` are the recipe that produced it, kept
 * beside the figure rather than in front of it (the savings-goal derived-target
 * rule), so a change to the budget never silently moves what a user decided to
 * give. `lines` are the budget lines it is reconciled against (the lines rule).
 * The table's own `category_id` is what held the one line before 0.6. Nothing
 * reads it; it stays for a rollback until 0.7.0 (ROADMAP.md).
 *
 * `pool_derivation` holds, for an income share: `pct`, `base` (GivingIncomeBase)
 * and `gross` (the typed figure, when that is the base). A plan set another way
 * holds the last two alone when one of its lines is a share of income.
 */
class GivingPlan extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['year', 'pool_amount', 'pool_source', 'pool_derivation'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'pool_amount' => 'decimal:2',
            'pool_source' => GivingPoolSource::class,
            'pool_derivation' => 'array',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GivingPlanLine::class)->orderBy('id');
    }

    /** @return list<int> the budget lines the plan comes out of */
    public function lineIds(): array
    {
        return $this->lines->pluck('category_id')->all();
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
