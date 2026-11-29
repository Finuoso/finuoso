<?php

namespace App\Http\Controllers;

use App\BudgetPlanning\BudgetWalkthrough;
use App\Services\BudgetFocusService;
use App\Services\BudgetMonthReviewService;
use App\Services\BudgetPlannerReportService;
use App\Services\BudgetSummaryService;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The budget review walk-through: a tracked month through Month in Review,
 * Where to Focus and the Next-Year Planner, a screen each, then what to do.
 *
 * One GET action for every screen. The flow writes nothing, so it has no
 * state to post: `step` and `month` in the query are the whole of it, which
 * makes each screen an address and leaves the browser's Back working beside
 * the flow's own. See BudgetWalkthrough and docs/wizard-rules.md.
 */
class BudgetWalkthroughController extends Controller
{
    public function show(
        Request $request,
        BudgetMonthReviewService $months,
        BudgetFocusService $focus,
        BudgetPlannerReportService $planner,
        BudgetSummaryService $summary,
        int $year,
    ): View|RedirectResponse {
        $year = YearParam::resolve($year);
        $month = $request->integer('month');

        $walk = new BudgetWalkthrough($months, $focus, $planner, $summary, $year, $month >= 1 && $month <= 12 ? $month : null);

        if (! $walk->ready()) {
            // Nothing tracked for the year: the review has nothing to read, and
            // Month in Review already says so and where to go.
            return redirect()->route('reports.budget.month', $year);
        }

        $step = $walk->steps->fromRequest($request);
        $stop = $step->payload();

        return view(match (true) {
            $step->isIntro() => 'reports.walkthrough.intro',
            $step->isReview() => 'reports.walkthrough.wrap-up',
            default => 'reports.walkthrough.'.$stop->value,
        }, [
            'walk' => $walk,
            'step' => $step,
            'report' => $stop === null ? null : $walk->report($stop),
            'reports' => $step->isReview() ? $walk->reports() : [],
        ]);
    }
}
