<?php

namespace App\Http\Controllers;

use App\Enums\GivingCadence;
use App\Enums\GivingCauseKind;
use App\Giving\GivingPlanCalculator;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingYear;
use App\Models\GivingPlan;
use App\Support\YearParam;
use Illuminate\View\View;

/**
 * The giving tool's two read pages — docs/giving-rules.md. The Overview says how
 * the year's giving stands against its plan; Causes is where it is split.
 *
 * The year is *read* from the budget's remembered year and never written to it:
 * giving is planned against a budget year, but a visit here must not move the
 * year the planner, worksheet and report open on (the remembered-year rule).
 */
class GivingController extends Controller
{
    public function index(GivingPoolAdvisor $advisor, GivingPlanCalculator $calculator, ?int $year = null): View
    {
        $year = $this->year($year);
        $giving = GivingYear::load($year);
        $plan = $giving->plan;
        $category = $plan?->category;

        $budgetAmount = $category ? $advisor->budgetAmount($category, $year) : null;

        return view('giving.index', [
            'giving' => $giving,
            'years' => GivingYear::years($year),
            'drift' => $plan ? $advisor->drift($plan) : null,
            'budgetAmount' => $budgetAmount,
            'budgetItemized' => $category ? $advisor->isItemized($category, $year) : false,
            'hasPreviousPlan' => $this->hasPlan($year - 1),
            'fit' => $plan && $giving->summary->over() > 0
                ? $calculator->scaledToFit((float) $plan->pool_amount, $giving->allocations->values())
                : [],
        ]);
    }

    public function causes(GivingPlanCalculator $calculator, int $year): View
    {
        $year = $this->year($year);
        $giving = GivingYear::load($year);

        return view('giving.causes', [
            'giving' => $giving,
            'years' => GivingYear::years($year),
            'kinds' => GivingCauseKind::cases(),
            'cadences' => GivingCadence::cases(),
            'hasPreviousPlan' => $this->hasPlan($year - 1),
            'fit' => $giving->plan && $giving->summary->over() > 0
                ? $calculator->scaledToFit((float) $giving->plan->pool_amount, $giving->allocations->values())
                : [],
        ]);
    }

    private function year(?int $year): int
    {
        return $year === null ? YearParam::resolve(null) : YearParam::clamp($year);
    }

    private function hasPlan(int $year): bool
    {
        return GivingPlan::forUser()->where('year', $year)->exists();
    }
}
