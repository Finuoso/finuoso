<?php

namespace App\Models;

use App\Enums\PayoffStrategy;
use App\Enums\RolloverScope;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * The user's single debt-advisor row: the **current course**, which is today's
 * debts run at these settings. It is the debt advisor's one implicit scenario,
 * the layer insurance spends a whole table on.
 *
 * It carries every knob a named plan carries — strategy and monthly pool
 * included — because App\Services\DebtPlanApplier transplants a plan onto it,
 * and a destination missing two of the source's fields would quietly drop
 * them. It briefly held an `active_plan_id` pointer instead; that pointed at a
 * plan and changed no number, so it went when applying arrived.
 */
class DebtPlanSetting extends Model
{
    use BelongsToUser;

    /** Where "high interest" starts until the reader says otherwise. */
    public const DEFAULT_HIGH_RATE = 8.0;

    protected $fillable = [
        'strategy', 'monthly_pool', 'extra_payment', 'rollover', 'min_cascade_apr', 'high_interest_apr',
    ];

    // In step with the migration's column defaults, the settings rule's
    // standing obligation — a user who has never opened the page needs no row.
    protected $attributes = [
        'strategy' => 'avalanche',
        'monthly_pool' => null,
        'extra_payment' => 0,
        'rollover' => true,
        'min_cascade_apr' => 0,
    ];

    protected function casts(): array
    {
        return [
            'strategy' => PayoffStrategy::class,
            'monthly_pool' => 'decimal:2',
            'extra_payment' => 'decimal:2',
            'rollover' => 'boolean',
            'min_cascade_apr' => 'decimal:4',
            'high_interest_apr' => 'decimal:4',
        ];
    }

    /**
     * The rate at and above which a debt counts as high-interest, for this
     * reader. One figure for the whole app: where finished payments go, which
     * debts a promo card waits behind, and the savings advice
     * (EmergencyLadder). Never set, it is the APR limit they had already saved,
     * so adding the column moved nobody's projection.
     */
    public function highInterestApr(): float
    {
        if ((float) $this->high_interest_apr > 0) {
            return (float) $this->high_interest_apr;
        }

        $gate = (float) $this->min_cascade_apr;

        return $gate > 0 ? $gate : self::DEFAULT_HIGH_RATE;
    }

    /** The signed-in reader's rate, for a caller holding no settings row. */
    public static function highInterestRate(): float
    {
        return (self::forUser()->first() ?? new self)->highInterestApr();
    }

    public function scope(): RolloverScope
    {
        return RolloverScope::of((bool) $this->rollover, (float) $this->min_cascade_apr);
    }

    /** Take a choice and a rate together, so the limit in force is always the reader's rate. */
    public function choose(RolloverScope $scope, float $rate): static
    {
        return $this->fill($scope->columns($rate) + ['high_interest_apr' => $rate]);
    }

    /**
     * The absolute monthly figure this course spends on debt, or null to let
     * the committed payments plus `extra_payment` decide. DebtPlan::pool() is
     * the same method on the other side of the transplant.
     */
    public function pool(): ?float
    {
        return $this->monthly_pool === null ? null : (float) $this->monthly_pool;
    }

    /**
     * What this course actually spends each month: the stored pool, floored
     * where the engine floors it.
     *
     * DebtPayoffCalculator::simulate() silently raises a pool under
     * $committedTotal to it — every debt's own minimum or pay-by requirement has
     * to be paid whatever the field says — so a screen printing the stored value
     * un-corrected shows a number that is not the one being run. Two of them do:
     * the Overview's "Monthly amount for debt" field, which is where this rule
     * was written, and the Debts tab's budget card, which has to compare that
     * figure against the budget. Hence one definition rather than a second
     * ternary that agrees with the first until one of them is edited.
     */
    public function effectivePool(float $committedTotal): float
    {
        $stored = $this->pool();

        return $stored === null || $stored < $committedTotal ? $committedTotal : $stored;
    }
}
