<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\YearNavigationService;
use App\Support\BudgetYearDeletionImpact;
use App\Support\TrackingCoverage;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Ports legacy create_budget.php + api/get_budget_years.php +
 * check_year.php: discover years with data and create a new budget year.
 *
 * Also home to /budget/manage, since this controller already owns every write
 * that creates or destroys a whole year. See the Manage Budgets rule.
 */
class BudgetYearController extends Controller
{
    /**
     * The Manage Budgets screen: one card per budget year, reached from the
     * divider + "Manage Budgets" item at the foot of <x-year-nav>'s year picker.
     *
     * The only place a budget year is created or deleted. There is no edit — a
     * year is not a record, only the key `budgets` rows are grouped under, so
     * there is nothing to rename. Reset Budget on the planner is the nearest
     * thing and stays there, where the year it acts on is the one on screen.
     */
    public function manage(YearNavigationService $years): View
    {
        return view('budget.manage', [
            'years' => $years->totalsByYear(),
            'trackedCounts' => $years->trackedCountsByYear(),
            'coverage' => TrackingCoverage::byYear(),
            'categoryCount' => Category::forUser()->count(),
            'latestYear' => $years->latestBudgetYear(),
            'minYear' => YearParam::MIN,
            'maxYear' => YearParam::max(),
        ]);
    }

    public function index(YearNavigationService $years): JsonResponse
    {
        $list = $years->yearsWithBudget();

        return response()->json([
            'years' => $list,
            'latest' => $list[0] ?? null,
            // What a reset would destroy, per year — see budgetCountsByYear.
            'counts' => $years->budgetCountsByYear(),
        ]);
    }

    public function store(Request $request, YearNavigationService $years, int $year): JsonResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $validated = $request->validate([
            'option' => ['required', 'in:copy_latest,copy_year,blank'],
            'source_year' => ['required_if:option,copy_year', 'nullable', 'integer'],
            'reset' => ['sometimes', 'boolean'],
            'purge' => ['sometimes', 'boolean'],
        ]);

        $reset = $validated['reset'] ?? false;
        $purge = $reset && ($validated['purge'] ?? false);

        if (! $reset && $years->budgetExistsFor($year)) {
            return response()->json(['success' => false, 'error' => "Budget already exists for {$year}"], 422);
        }

        $success = DB::transaction(function () use ($years, $validated, $year, $purge) {
            if ($purge) {
                $years->purgeYear($year);
            }

            return match ($validated['option']) {
                'copy_latest' => ($latest = $years->latestBudgetYear()) !== null
                    && $years->copyBudgetFromYear($latest, $year),
                'copy_year' => $years->copyBudgetFromYear((int) $validated['source_year'], $year),
                'blank' => $years->createBlankBudget($year),
            };
        });

        if (! $success) {
            return response()->json(['success' => false, 'error' => 'No source year data available to copy'], 422);
        }

        return response()->json(['success' => true]);
    }

    /** What deleting the year would destroy, and what it would leave behind. */
    public function deletionImpact(int $year): JsonResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        return response()->json(BudgetYearDeletionImpact::make($year));
    }

    /**
     * Remove a budget year outright — the undo Reset Budget never offered, for a
     * year created by mistake.
     *
     * purgeYear() is already exactly the right scope: it deletes `budgets` rows,
     * `budget_items` follow by the DB cascade, and tracking_entries has no
     * foreign key to either and is untouched. That last part is deliberate and
     * is what the confirmation quotes — see BudgetYearDeletionImpact.
     */
    public function destroy(YearNavigationService $years, int $year): JsonResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
        abort_unless($years->budgetExistsFor($year), 404);

        $years->purgeYear($year);

        return response()->json(['success' => true]);
    }
}
