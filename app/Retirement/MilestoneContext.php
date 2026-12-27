<?php

namespace App\Retirement;

use App\Enums\MilestoneAnchor;
use App\Models\RetirementPlan;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Carbon;

/**
 * What a milestone needs to know beyond its own params.
 *
 * The App\DebtPlanning\PlanContext analogue, and it exists for the same reason:
 * a handler needs the surrounding facts without every signature growing a
 * fourth and fifth positional argument. What it carries is different, because
 * the two models differ in exactly one way — a debt action happens at month 0
 * and a milestone happens at a month it had to be told about.
 *
 * It carries no state: ProjectionState is already apply()'s first argument and
 * is mutated as the walk runs, so a copy held here would go stale immediately —
 * the same reasoning PlanContext gives for carrying no debts.
 *
 * resolveMonth() lives here rather than on the timeline because a milestone's
 * params may name a *second* date of their own (an income stream that ends),
 * and one anchor must mean one thing whoever is asking.
 */
final class MilestoneContext
{
    public function __construct(
        public readonly Carbon $today,
        public readonly RetirementPlan $plan,
        public readonly RetirementAssumptions $assumptions,
        /** Months from today at which this milestone fires. */
        public readonly int $month = 0,
    ) {}

    /** The same context, positioned at another month. */
    public function at(int $month): self
    {
        return new self($this->today, $this->plan, $this->assumptions, $month);
    }

    /**
     * Months from today to the point an anchor and offset name.
     *
     * Floored at zero: a milestone whose date has already passed fires on the
     * first month of the projection, which is what makes the trajectory reflect
     * a shift the reader has already made rather than pretending it is pending.
     * The caller decides what to do about a month past the horizon — the
     * timeline drops those, since a change after the last year on the chart can
     * change nothing on it.
     *
     * A year means its **January**. Counting whole years from today instead put
     * "in 2030" in December 2030 for anyone looking in December.
     */
    public function resolveMonth(MilestoneAnchor $anchor, int $offset): int
    {
        return max(0, match ($anchor) {
            MilestoneAnchor::Age => RetirementAssumptions::monthsToAge($this->plan, $offset, $this->today),
            MilestoneAnchor::Year => ($offset - $this->today->year) * 12 - ($this->today->month - 1),
            MilestoneAnchor::Retirement => $this->assumptions->monthsToRetirement + $offset * 12,
        });
    }

    /** True when this milestone fires on the far side of the retirement date. */
    public function isDrawdown(): bool
    {
        return $this->month > $this->assumptions->monthsToRetirement;
    }

    /** Annual spend growth as a fraction — the inflation the plan assumes. */
    public function spendGrowth(): float
    {
        return $this->assumptions->spendGrowthPct / 100;
    }

    /**
     * What one of today's dollars is worth at this milestone's month.
     *
     * Every figure a milestone takes is entered in today's money, exactly as
     * the retirement spend figure is, so this is the one conversion and every
     * handler that needs it uses this rather than its own pow().
     */
    public function inflator(): float
    {
        $growth = $this->spendGrowth();

        return $growth <= -1 ? 1.0 : pow(1 + $growth, $this->month / 12);
    }
}
