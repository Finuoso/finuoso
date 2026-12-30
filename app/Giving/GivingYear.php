<?php

namespace App\Giving;

use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlan;
use App\Support\UserClock;
use Illuminate\Support\Collection;

/**
 * One user's year of giving, loaded once: the plan (if any), the causes the
 * year lists, their allocations, and the summary and budget lines worked out from them. Every
 * page and the autosave endpoint read through this, so "what the page showed"
 * and "what the save answered with" are one query and one calculation.
 */
final class GivingYear
{
    public const OFF_LINE = 'none';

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
        public readonly GivingLines $lines,
    ) {}

    public static function load(int $year): self
    {
        $plan = GivingPlan::forUser()->where('year', $year)->with(['category', 'lines.category'])->first();

        $causes = GivingCause::forUser()->shownIn($year)
            ->orderBy('sort_order')->orderBy('name')->get();

        $allocations = GivingAllocation::forUser()->where('year', $year)->get()->keyBy('giving_cause_id');

        $calculator = app(GivingPlanCalculator::class);

        return new self(
            $year, $plan, $causes, $allocations,
            $calculator->summarize($plan ? (float) $plan->pool_amount : null, $allocations->values()),
            $calculator->lines($plan, $allocations->values()),
        );
    }

    public function allocationFor(GivingCause $cause): ?GivingAllocation
    {
        return $this->allocations->get($cause->id);
    }

    /** The Comes out of picker's value for a cause: a category id, or OFF_LINE. */
    public function lineChoice(GivingCause $cause): string
    {
        $line = $this->lines->lineFor($this->allocationFor($cause));

        return $line === null ? self::OFF_LINE : (string) $line->category->id;
    }

    /**
     * Whether the picker offers "Not on a line": when the plan has money there,
     * or a cause already is, so a choice made earlier is never hidden.
     */
    public function offersOffLine(): bool
    {
        return $this->lines->offLine > 0 || $this->lines->offLineUsed > 0
            || $this->allocations->contains(fn (GivingAllocation $a) => $a->off_line);
    }

    /** Years the switcher offers: every year with a plan, this one, and the current year. */
    public static function years(int $year): array
    {
        return GivingPlan::forUser()->pluck('year')
            ->push($year, (int) UserClock::today()->year)
            ->unique()->sort()->values()->all();
    }
}
