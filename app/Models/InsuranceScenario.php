<?php

namespace App\Models;

use App\Enums\InsuranceLineItemKind;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InsuranceScenario extends Model
{
    use BelongsToUser, HasFactory;

    /** The column's own default, so a scenario not yet saved projects the same. */
    protected $attributes = ['payout_return_pct' => '4.00'];

    protected $fillable = ['name', 'insured_id', 'start_year', 'end_year', 'payout_return_pct', 'policy_plan_id', 'note'];

    protected function casts(): array
    {
        return [
            'start_year' => 'integer',
            'end_year' => 'integer',
            'payout_return_pct' => 'decimal:2',
        ];
    }

    public function lineItems(): HasMany
    {
        return $this->hasMany(InsuranceLineItem::class, 'scenario_id')
            ->orderBy('kind')->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Where a new row of this kind goes: the end of its section. The grid groups
     * by kind, so a position only means something within one. Queried without
     * lineItems()'s ORDER BY, which strict MySQL refuses beside an aggregate.
     */
    public function nextLineItemPosition(InsuranceLineItemKind $kind): int
    {
        $last = InsuranceLineItem::query()
            ->where('scenario_id', $this->id)
            ->where('kind', $kind->value)
            ->max('sort_order');

        return $last === null ? 0 : (int) $last + 1;
    }

    /** The policy plan whose coverage this scenario is compared against. */
    public function policyPlan(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicyPlan::class, 'policy_plan_id');
    }

    /** Whose death this scenario models, and so whose policies count for it. */
    public function insured(): BelongsTo
    {
        return $this->belongsTo(InsuredPerson::class, 'insured_id');
    }

    /**
     * Coverage in force for the projection: the active plan's policies on this
     * scenario's insured. A policy on somebody else pays out on their death, not
     * this one, so it is not coverage here — and with no insured assigned there
     * is nothing to match, hence nothing in force.
     *
     * @return Collection<int, InsurancePolicy>
     */
    public function policies(): Collection
    {
        if ($this->insured_id === null) {
            return new Collection;
        }

        return $this->policyPlan?->policies->where('insured_id', $this->insured_id)->values()
            ?? new Collection;
    }

    /** @return list<int> */
    public function years(): array
    {
        return range($this->start_year, $this->end_year);
    }
}
