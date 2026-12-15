<?php

namespace App\Models;

use App\Enums\PayFrequency;
use App\Models\Concerns\BelongsToUser;
use App\Support\PortfolioAllocation;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * One open-enrollment decision ("2027 Open Enrollment"): the household it
 * covers, the plans on offer and the care expected, plus the tax and payroll
 * facts that turn a premium into what it really costs. See
 * docs/health-insurance-rules.md.
 */
class HealthComparison extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'name', 'plan_year', 'federal_rate_pct', 'state_rate_pct', 'fica_applies',
        'pay_periods', 'hsa_catch_up', 'hsa_allocation', 'note',
    ];

    /**
     * Whether either income tax rate is still unanswered. Null is "not asked
     * yet", not zero: the Overview asks for both until they are set, and the
     * calculator counts an unanswered rate as no saving meanwhile.
     */
    public function taxRatesUnanswered(): bool
    {
        return $this->federal_rate_pct === null || $this->state_rate_pct === null;
    }

    protected function casts(): array
    {
        return [
            'plan_year' => 'integer',
            'federal_rate_pct' => 'decimal:2',
            'state_rate_pct' => 'decimal:2',
            'fica_applies' => 'boolean',
            'pay_periods' => PayFrequency::class,
            'hsa_catch_up' => 'boolean',
            'hsa_allocation' => 'array',
        ];
    }

    /**
     * How the HSA is invested. Null when nobody said, which the outlay chart
     * reads as cash — see the outlay rule in docs/health-insurance-rules.md.
     */
    public function hsaMix(): ?PortfolioAllocation
    {
        return PortfolioAllocation::fromArray($this->hsa_allocation);
    }

    public function members(): HasMany
    {
        return $this->hasMany(HealthMember::class, 'comparison_id')->orderBy('sort_order')->orderBy('id');
    }

    /** The what-if events: care that may or may not happen, priced by the user. */
    public function scenarios(): HasMany
    {
        return $this->hasMany(HealthScenario::class, 'comparison_id')->orderBy('sort_order')->orderBy('id');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(HealthPlan::class, 'comparison_id')->orderBy('sort_order')->orderBy('id');
    }

    /** The stored mixes of plans; "everyone on one plan" is derived, never stored. */
    public function coverageOptions(): HasMany
    {
        return $this->hasMany(HealthCoverageOption::class, 'comparison_id')->orderBy('sort_order')->orderBy('id');
    }

    public function needs(): HasManyThrough
    {
        return $this->hasManyThrough(HealthCareNeed::class, HealthMember::class, 'comparison_id', 'member_id');
    }
}
