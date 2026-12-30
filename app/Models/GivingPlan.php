<?php

namespace App\Models;

use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One year's giving pool. `pool_amount` is authoritative and every reader takes
 * it; `pool_source` and `pool_derivation` are the recipe that produced it, kept
 * beside the figure rather than in front of it (the savings-goal derived-target
 * rule), so a change to the budget never silently moves what a user decided to
 * give. `category_id` is the main budget line the plan is reconciled against, and
 * `lines` holds any others (the lines rule).
 *
 * `pool_derivation` holds, for an income share: `pct`, `base` (GivingIncomeBase)
 * and `gross` (the typed figure, when that is the base). A plan set another way
 * holds the last two alone when one of its lines is a share of income.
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

    public function lines(): HasMany
    {
        return $this->hasMany(GivingPlanLine::class)->orderBy('id');
    }

    /** The main line's own setting, or null while it takes whatever the others leave. */
    public function mainSetting(): ?GivingPlanLine
    {
        return $this->category_id === null ? null : $this->lines->firstWhere('category_id', $this->category_id);
    }

    /** @return Collection<int, GivingPlanLine> */
    public function extraLines(): Collection
    {
        return $this->lines->filter(fn (GivingPlanLine $line) => $line->category_id !== $this->category_id)->values();
    }

    /** @return list<int> every budget line the plan covers, the main one first */
    public function lineIds(): array
    {
        return array_values(array_filter([$this->category_id, ...$this->extraLines()->pluck('category_id')]));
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
