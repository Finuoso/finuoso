<?php

namespace App\Giving;

use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlan;
use App\Support\UserClock;
use Illuminate\Support\Collection;

/**
 * One user's year of giving, loaded once: the plan (if any), the causes the
 * year lists, their allocations, and the summary worked out from them. Every
 * page and the autosave endpoint read through this, so "what the page showed"
 * and "what the save answered with" are one query and one calculation.
 */
final class GivingYear
{
    /**
     * @param  Collection<int, GivingCause>  $causes
     * @param  Collection<int, GivingAllocation>  $allocations  keyed by cause id
     */
    private function __construct(
        public readonly int $year,
        public readonly ?GivingPlan $plan,
        public readonly Collection $causes,
        public readonly Collection $allocations,
        public readonly GivingSummary $summary,
    ) {}

    public static function load(int $year): self
    {
        $plan = GivingPlan::forUser()->where('year', $year)->with('category')->first();

        $causes = GivingCause::forUser()->shownIn($year)
            ->orderBy('sort_order')->orderBy('name')->get();

        $allocations = GivingAllocation::forUser()->where('year', $year)->get()->keyBy('giving_cause_id');

        $summary = app(GivingPlanCalculator::class)->summarize(
            $plan ? (float) $plan->pool_amount : null,
            $allocations->values(),
        );

        return new self($year, $plan, $causes, $allocations, $summary);
    }

    public function allocationFor(GivingCause $cause): ?GivingAllocation
    {
        return $this->allocations->get($cause->id);
    }

    /** Years the switcher offers: every year with a plan, this one, and the current year. */
    public static function years(int $year): array
    {
        return GivingPlan::forUser()->pluck('year')
            ->push($year, (int) UserClock::today()->year)
            ->unique()->sort()->values()->all();
    }
}
