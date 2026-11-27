<?php

namespace App\Models;

use App\Enums\InsurancePolicyType;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsurancePolicy extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'plan_id', 'name', 'insured_id', 'type', 'coverage_amount',
        'start_year', 'end_year', 'annual_increase_pct', 'coverage_as_of_year',
        'annual_premium', 'note',
    ];

    protected function casts(): array
    {
        return [
            'type' => InsurancePolicyType::class,
            'coverage_amount' => 'decimal:2',
            'start_year' => 'integer',
            'end_year' => 'integer',
            'annual_increase_pct' => 'decimal:4',
            'coverage_as_of_year' => 'integer',
            'annual_premium' => 'decimal:2',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InsurancePolicyPlan::class, 'plan_id');
    }

    /** The person this policy pays out on — the link a scenario matches against. */
    public function insured(): BelongsTo
    {
        return $this->belongsTo(InsuredPerson::class, 'insured_id');
    }

    public function isWholeLife(): bool
    {
        return $this->type === InsurancePolicyType::WholeLife;
    }

    /** Term years are inclusive on both ends; a null end year never expires. */
    public function coversYear(int $year): bool
    {
        return $year >= $this->start_year
            && ($this->end_year === null || $year <= $this->end_year);
    }

    /**
     * Death benefit in force for one year. Term coverage is level; whole-life
     * coverage compounds by the expected annual increase from the year the
     * stored amount was locked in (coverage_as_of_year), staying flat for
     * years at or before it.
     */
    public function coverageForYear(int $year): float
    {
        if (! $this->coversYear($year)) {
            return 0.0;
        }

        $amount = (float) $this->coverage_amount;
        if (! $this->isWholeLife() || $this->annual_increase_pct === null) {
            return $amount;
        }

        $asOf = $this->coverage_as_of_year ?? $this->start_year;

        return round($amount * (1 + (float) $this->annual_increase_pct / 100) ** max(0, $year - $asOf), 2);
    }

    /**
     * Whole-life coverage is locked in annually by the carrier, so a stored
     * amount from an earlier year is a projection, not a statement value.
     */
    public function coverageIsStale(int $currentYear): bool
    {
        return $this->isWholeLife()
            && $this->coverage_as_of_year !== null
            && $this->coverage_as_of_year < $currentYear;
    }
}
