<?php

namespace App\Models;

use App\Enums\FsaKind;
use App\Enums\HealthPlanType;
use App\Enums\HealthPremiumPeriod;
use App\Models\Concerns\BelongsToUser;
use App\Support\HealthBenefits;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan on offer, entered from its Summary of Benefits and Coverage: the
 * premium at each coverage tier (App\Enums\HealthCoverageTier), the in-network deductible and out-of-pocket figures the estimate
 * runs on, the out-of-network figures it captures but does not yet compute,
 * the accounts the employer offers beside it, and a benefits table saying what
 * the plan does with each kind of care.
 */
class HealthPlan extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'comparison_id', 'sponsor_member_id', 'name', 'plan_type', 'premium_per_period',
        'premium_employee_spouse', 'premium_employee_children', 'premium_family', 'spousal_surcharge_per_period',
        'premium_period', 'premium_pre_tax', 'hsa_eligible',
        'deductible_individual', 'deductible_family', 'deductible_embedded', 'deductible_embedded_individual',
        'oop_max_individual', 'oop_max_family', 'coinsurance_pct',
        'oon_deductible_individual', 'oon_deductible_family',
        'oon_oop_max_individual', 'oon_oop_max_family', 'oon_coinsurance_pct',
        'hsa_employee', 'hsa_employer', 'hsa_via_payroll',
        'fsa_kind', 'fsa_election', 'fsa_employer', 'fsa_carryover', 'hra_amount',
        'benefits', 'sort_order', 'note',
    ];

    /** Matches the column default, so a plan not yet saved reads per paycheck too. */
    protected $attributes = [
        'premium_period' => 'paycheck',
    ];

    protected function casts(): array
    {
        return [
            'plan_type' => HealthPlanType::class,
            'premium_period' => HealthPremiumPeriod::class,
            'premium_per_period' => 'decimal:2',
            'premium_employee_spouse' => 'decimal:2',
            'premium_employee_children' => 'decimal:2',
            'premium_family' => 'decimal:2',
            'spousal_surcharge_per_period' => 'decimal:2',
            'premium_pre_tax' => 'boolean',
            'hsa_eligible' => 'boolean',
            'deductible_individual' => 'decimal:2',
            'deductible_family' => 'decimal:2',
            'deductible_embedded' => 'boolean',
            'deductible_embedded_individual' => 'decimal:2',
            'oop_max_individual' => 'decimal:2',
            'oop_max_family' => 'decimal:2',
            'coinsurance_pct' => 'decimal:2',
            'oon_deductible_individual' => 'decimal:2',
            'oon_deductible_family' => 'decimal:2',
            'oon_oop_max_individual' => 'decimal:2',
            'oon_oop_max_family' => 'decimal:2',
            'oon_coinsurance_pct' => 'decimal:2',
            'hsa_employee' => 'decimal:2',
            'hsa_employer' => 'decimal:2',
            'hsa_via_payroll' => 'boolean',
            'fsa_kind' => FsaKind::class,
            'fsa_election' => 'decimal:2',
            'fsa_employer' => 'decimal:2',
            'fsa_carryover' => 'decimal:2',
            'hra_amount' => 'decimal:2',
            'benefits' => 'array',
            'sort_order' => 'integer',
        ];
    }

    public function comparison(): BelongsTo
    {
        return $this->belongsTo(HealthComparison::class, 'comparison_id');
    }

    /**
     * The person whose employer offers this plan, or null for a plan anyone
     * may enroll in. An employer plan covers anybody only if it covers them —
     * see the coverage-option rule in docs/health-insurance-rules.md.
     */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(HealthMember::class, 'sponsor_member_id');
    }

    /** True when any premium beyond the one figure was entered. */
    public function hasPremiumTiers(): bool
    {
        return $this->premium_employee_spouse !== null || $this->premium_employee_children !== null || $this->premium_family !== null;
    }

    /**
     * Each person's deductible under family coverage when it is embedded: the
     * plan's own stated figure where it has one apart from the self-only
     * deductible, otherwise the self-only deductible itself.
     */
    public function embeddedDeductible(): float
    {
        return (float) ($this->deductible_embedded_individual ?? $this->deductible_individual);
    }

    /** The benefits table as a value object; a missing row reads as its default. */
    public function costShares(): HealthBenefits
    {
        return HealthBenefits::fromArray($this->benefits);
    }

    public function hasHsa(): bool
    {
        return (float) $this->hsa_employee > 0 || (float) $this->hsa_employer > 0;
    }

    public function hasFsa(): bool
    {
        return ($this->fsa_kind ?? FsaKind::None) !== FsaKind::None
            && ((float) $this->fsa_election > 0 || (float) $this->fsa_employer > 0);
    }
}
