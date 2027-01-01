<?php

namespace App\Support;

use App\Enums\GoalTargetSource;
use App\Enums\LadderStage;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\SavingsGoal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The emergency-fund ladder: the balanced approach to expensive debt, read off
 * the reader's own goals and debts.
 *
 * 1. Keep a modest **cushion** (the user's own figure, or a month of the fund's
 *    expenses if they chose to hold one) before paying extra on the debt.
 * 2. With the cushion in place, money above it is a candidate for the debt.
 * 3. Once no expensive debt is left, build the fund to its full target.
 *
 * **The emergency fund is the goal whose target is months of expenses.** That
 * column is queryable for exactly this (docs/savings-goal-rules.md, the
 * derived-target rule). A fund typed as a flat figure is invisible here and
 * reads as NoFund, which the emergency-cushion nudge says out loud rather than
 * guessing from a goal's name.
 *
 * **What changes, and what does not.** Before this, every dollar inside a
 * goal's target was never offered to a debt, and only money past a target was.
 * In the Payoff stage the line that protects the fund moves down from its full
 * target to its cushion, so the money between the two becomes a *suggestion*.
 * Every other goal keeps the old line. PaymentTier and the offer analyzer are
 * untouched: they still band that money as savings a goal is counting on, and
 * still never recommend a drawdown. A nudge suggests, the analyzer does not.
 *
 * One reading per evaluation. The three rules that read it each build their
 * own (guidance rules hold no state), from collections they already load.
 */
final readonly class EmergencyLadder
{
    /**
     * The high-rate line, shared by every rule that asks "is this debt
     * expensive". It is the reader's own (the finished-payments rule in
     * docs/debt-rules.md), so the savings advice and the debt advisor cannot
     * call the same debt two different things.
     */
    public static function highRate(): float
    {
        return DebtPlanSetting::highInterestRate();
    }

    /**
     * @param  Collection<int, SavingsGoal>  $goals  every open goal
     * @param  Collection<int, SavingsGoal>  $funds  the emergency funds among them
     * @param  Collection<int, DebtAccount>  $expensiveDebts  costliest first
     */
    private function __construct(
        public LadderStage $stage,
        public Collection $goals,
        public Collection $funds,
        public Collection $expensiveDebts,
        public float $saved,
        public ?float $floor,
        public float $target,
    ) {}

    /**
     * @param  Collection<int, SavingsGoal>|null  $goals  open goals; read for the current user when null
     * @param  Collection<int, DebtAccount>|null  $debts  open debts; read for the current user when null
     */
    public static function read(?Collection $goals = null, ?Collection $debts = null, ?Carbon $today = null): self
    {
        $today ??= UserClock::today();
        $goals ??= SavingsGoal::forUser()->open()->with('accounts')->get();
        $debts ??= DebtAccount::forUser()->open()->get();

        $rate = self::highRate();

        $funds = $goals->filter(fn (SavingsGoal $goal) => self::isFund($goal))->values();

        $expensive = $debts
            ->filter(fn (DebtAccount $debt) => (float) $debt->balance > 0
                && ! $debt->regular_payment_only
                && $debt->currentApr($today) >= $rate)
            ->sortByDesc(fn (DebtAccount $debt) => $debt->currentApr($today))
            ->values();

        $saved = round($funds->sum(fn (SavingsGoal $goal) => $goal->currentAmount()), 2);
        $target = round($funds->sum(fn (SavingsGoal $goal) => (float) $goal->target_amount), 2);

        $floors = $funds->map(fn (SavingsGoal $goal) => self::floorOf($goal));
        $floor = $funds->isEmpty() || $floors->contains(null) ? null : round($floors->sum(), 2);

        $stage = match (true) {
            $funds->isEmpty() => LadderStage::NoFund,
            $expensive->isEmpty() => LadderStage::Reserve,
            $floor === null => LadderStage::Unsized,
            self::cents($saved) < self::cents($floor) => LadderStage::Cushion,
            default => LadderStage::Payoff,
        };

        return new self($stage, $goals, $funds, $expensive, $saved, $floor, $target);
    }

    public static function isFund(SavingsGoal $goal): bool
    {
        return $goal->target_source === GoalTargetSource::MonthsOfExpenses;
    }

    /**
     * What this fund keeps back while expensive debt is paid down: the cushion,
     * or a month of its expenses if the user chose to hold one and that is the
     * larger. Never more than the fund's own target, and null until a cushion
     * has been chosen.
     */
    public static function floorOf(SavingsGoal $goal): ?float
    {
        $recipe = $goal->targetDerivation();
        $cushion = $recipe->cushion();

        if ($cushion === null) {
            return null;
        }

        $floor = $recipe->holdsMonth() ? max($cushion, $recipe->basis) : $cushion;

        return round(min($floor, (float) $goal->target_amount), 2);
    }

    /** The costliest open debt at or above the high-rate line, or null. */
    public function debt(): ?DebtAccount
    {
        return $this->expensiveDebts->first();
    }

    /** How far the fund is below its cushion — the Cushion stage's number. */
    public function shortfall(): float
    {
        return $this->floor === null ? 0.0 : round(max(0.0, $this->floor - $this->saved), 2);
    }

    /**
     * What one goal could put toward an expensive debt without undoing the
     * ladder. The fund gives what is above its cushion in the Payoff stage and
     * nothing in the Cushion stage; everything else gives only what is past
     * its target, the line PaymentTier draws.
     */
    public function spareIn(SavingsGoal $goal): float
    {
        if (! self::isFund($goal)) {
            return $goal->pastTargetAmount();
        }

        return match ($this->stage) {
            LadderStage::Payoff => round(max(0.0, $goal->currentAmount() - (self::floorOf($goal) ?? 0.0)), 2),
            LadderStage::Cushion => 0.0,
            default => $goal->pastTargetAmount(),
        };
    }

    /** What the emergency funds could give. */
    public function fundSpare(): float
    {
        return round($this->funds->sum(fn (SavingsGoal $goal) => $this->spareIn($goal)), 2);
    }

    /** What every other goal holds past its target — the part no goal is counting on. */
    public function otherSpare(): float
    {
        return round($this->goals
            ->reject(fn (SavingsGoal $goal) => self::isFund($goal))
            ->sum(fn (SavingsGoal $goal) => $goal->pastTargetAmount()), 2);
    }

    /** Everything that could go toward an expensive debt at this stage. */
    public function spare(): float
    {
        return round($this->fundSpare() + $this->otherSpare(), 2);
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
