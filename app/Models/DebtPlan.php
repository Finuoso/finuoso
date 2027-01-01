<?php

namespace App\Models;

use App\Enums\PayoffStrategy;
use App\Enums\RolloverScope;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One named answer to "what should I do about my debts".
 *
 * A plan is settings plus an ordered list of actions applied to the user's real
 * debts before the payoff is simulated — see App\Services\DebtPlanProjector.
 * Which plan is *real* is not stored here but on the user's single
 * debt_plan_settings row, so the plan list stays a library of candidates and
 * exactly one of them (or none — the "Current course" baseline) is in force.
 */
class DebtPlan extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'name', 'strategy', 'monthly_pool', 'extra_payment', 'applied_at',
        'rollover', 'min_cascade_apr', 'note',
    ];

    protected function casts(): array
    {
        return [
            'strategy' => PayoffStrategy::class,
            'monthly_pool' => 'decimal:2',
            'applied_at' => 'datetime',
            'extra_payment' => 'decimal:2',
            'rollover' => 'boolean',
            'min_cascade_apr' => 'decimal:4',
        ];
    }

    public function actions(): HasMany
    {
        return $this->hasMany(DebtPlanAction::class, 'plan_id')->orderBy('sort_order');
    }

    /**
     * The plan's *own* absolute pool, or null when it did not name one.
     * Kept as one accessor because every caller has to make the same choice
     * and a pool and an extra payment must never be summed.
     *
     * Almost nothing wants this directly: null means "follow the current
     * course", which is effectivePool()'s job to resolve.
     */
    public function pool(): ?float
    {
        return $this->monthly_pool === null ? null : (float) $this->monthly_pool;
    }

    /**
     * What this plan is actually paid each month: its own amount when it named
     * one, otherwise the current course's.
     *
     * A blank field means *follow my current course*, not "pay the minimums".
     * It used to mean the latter by accident — null fell through to
     * DebtPayoffCalculator's `$committedTotal + $extra`, which was the
     * extra-over-minimums model this app retired on 2026-08-20 — so a plan
     * left blank was projected against a payment its owner had not chosen and
     * compared, in the same table, against a baseline running at a much larger
     * one. See the plan-payment-inheritance rule in docs/debt-rules.md.
     *
     * Still nullable: a blank plan over a blank course names no figure at all,
     * and the calculator's own committed floor is the right answer there.
     *
     * One definition rather than a ternary per call site, for the reason
     * DebtPlanSetting::effectivePool() gives — the sites agree only until one
     * of them is edited, and here they include DebtPlanApplier's transplant,
     * where disagreeing would wipe the course's own amount.
     */
    public function effectivePool(DebtPlanSetting $settings): ?float
    {
        return $this->pool() ?? $settings->pool();
    }

    public function scope(): RolloverScope
    {
        return RolloverScope::of((bool) $this->rollover, (float) $this->min_cascade_apr);
    }
}
