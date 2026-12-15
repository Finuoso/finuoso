<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\PortfolioAllocation;
use App\Support\RetirementSpendDerivation;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The user's retirement *situation* — one row, enforced by a unique user_id.
 *
 * Despite the name this is not one of the named strategies; those are
 * RetirementStrategy. This is the analogue of DebtPlanSetting: the single
 * implicit course every proposal is measured against, holding the facts that
 * belong to the person rather than to any one plan — when they were born, when
 * they mean to stop, how long the money has to last, and what they expect to
 * spend once it starts coming out.
 *
 * The name is historical and deliberately left alone: renaming the table would
 * ripple into InsuranceNeedsProjector, which reaches this model through
 * RetirementProjector for the retirement_total and retirement_income links, for
 * no gain the docblock cannot buy more cheaply.
 *
 * Spend lives here rather than on a strategy on purpose. What retirement costs
 * is a fact about the life being planned, not about the investment mix chosen
 * to fund it; putting a copy on each strategy would make two strategies
 * incomparable for a reason that has nothing to do with either.
 */
class RetirementPlan extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * Planning to the median is planning to run out half the time, so the
     * default sits well past it.
     */
    public const DEFAULT_LIFE_EXPECTANCY = 90;

    protected $fillable = [
        'birth_date', 'target_retirement_age', 'life_expectancy',
        'target_amount', 'retirement_spend_monthly', 'spend_growth_pct', 'spend_derivation',
        'post_retirement_allocation', 'retirement_tax_rate_pct',
    ];

    /** The column's default, so a plan not yet saved is taxed the same way. */
    protected $attributes = ['retirement_tax_rate_pct' => '15.00'];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'target_retirement_age' => 'integer',
            'life_expectancy' => 'integer',
            'target_amount' => 'decimal:2',
            'retirement_spend_monthly' => 'decimal:2',
            'spend_growth_pct' => 'decimal:4',
            'spend_derivation' => 'array',
            'post_retirement_allocation' => 'array',
            'retirement_tax_rate_pct' => 'decimal:2',
        ];
    }

    /**
     * What the pot moves into at retirement, or null to keep holding whatever
     * the accounts hold today.
     *
     * A fact on the situation, like the spend figure beside it and for the same
     * reason: how the money is invested once it starts coming out belongs to the
     * life being planned rather than to any one proposal, so every course
     * inherits it. A strategy that means to change it says so on its own row.
     *
     * One allocation for the whole pot rather than one per account, because the
     * accounts merge into a single pot at the retirement date — which is also
     * why AllocationShift does nothing after it.
     *
     * **Null is the ordinary state and means "no change at retirement"**, which
     * is exactly what the app assumed before this column existed. Same
     * null-is-the-provenance distinction as hasTargetOverride() and
     * annualSpend() below.
     */
    protected function drawdownMix(): Attribute
    {
        return Attribute::get(fn () => PortfolioAllocation::fromArray($this->post_retirement_allocation));
    }

    /**
     * Whether the user is holding themselves to a figure of their own rather
     * than to the pot the drawdown needs.
     *
     * Null is the ordinary state and means *work it out from what I plan to
     * spend*. It is the same null-is-not-zero distinction annualSpend() draws
     * one method down, for the same reason: an absent answer and a stated one
     * are different facts, and a non-nullable column can only express the
     * second. See the derived-target rule in docs/retirement-rules.md.
     */
    public function hasTargetOverride(): bool
    {
        return $this->target_amount !== null;
    }

    /**
     * Annual retirement spend, or null when it has never been estimated.
     *
     * Null and zero are different answers and both are reachable, which is why
     * this returns one accessor rather than letting callers cast the column:
     * null draws no drawdown at all and lights a nudge, while a deliberate 0
     * draws a pot that is never touched.
     */
    public function annualSpend(): ?float
    {
        return $this->retirement_spend_monthly === null
            ? null
            : (float) $this->retirement_spend_monthly * 12;
    }

    /**
     * How the spend figure was arrived at, as a tolerant value object. Always
     * returns one — an absent or unreadable blob reads as an empty derivation
     * rather than throwing, since a blob written by an older release must never
     * break the page that renders it.
     */
    public function spendDerivation(): RetirementSpendDerivation
    {
        return RetirementSpendDerivation::fromArray($this->spend_derivation ?? []);
    }
}
