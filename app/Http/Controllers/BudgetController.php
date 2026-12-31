<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Services\BudgetSummaryService;
use App\Services\BudgetVarianceService;
use App\Services\YearNavigationService;
use App\Support\CurrentUser;
use App\Support\TakeHomePay;
use App\Support\ViewPreference;
use App\Support\YearParam;
use Illuminate\View\View;

class BudgetController extends Controller
{
    public function index(
        YearNavigationService $years,
        BudgetSummaryService $summary,
        BudgetVarianceService $variance,
        ?int $year = null,
    ): View {
        $year = YearParam::resolve($year);

        $budgets = Budget::forUser()->where('year', $year)
            ->withCount('items')
            ->get()->keyBy('category_id');

        // Last year's figure, for the optional Previous Year column. Always
        // loaded, never conditional on the preference: the column is rendered and
        // CSS decides whether it shows, so a toggle costs no round trip and the
        // query is one indexed pluck either way.
        $prevAmounts = Budget::forUser()->where('year', $year - 1)->pluck('amount', 'category_id');

        // What was actually tracked against that budget — the column's second
        // figure. A category with no tracked rows that year is absent from this
        // collection entirely (not zero), the "not tracked yet" convention
        // BudgetVarianceService's own $entries lookup already follows.
        // number_format normalizes the raw SUM to a fixed 2-decimal string, since
        // it bypasses Budget's decimal:2 cast and MySQL/SQLite otherwise disagree
        // on how many decimal places a driver-native SUM comes back with.
        $prevActuals = TrackingEntry::forUser()->where('year', $year - 1)
            ->selectRaw('category_id, SUM(amount) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id')
            ->map(fn ($total) => number_format((float) $total, 2, '.', ''));

        // Every category appears, budgeted or not, ordered as the legacy
        // planner did: cash flow, then group
        $allCategories = Category::forUser()->ordered()->get();
        $categories = $allCategories
            ->groupBy(fn (Category $c) => $c->cash_flow->value)
            ->map(fn ($byFlow) => $byFlow->groupBy('group_name'));

        // Colors the actual figure against the budget it was tracked to, per
        // category — null wherever there's nothing tracked yet or nothing
        // unfavorable to flag. Computed once here rather than in the view: the
        // judgment belongs with BudgetVarianceService's thresholds, not Blade.
        $prevLevels = $allCategories->mapWithKeys(function (Category $c) use ($prevAmounts, $prevActuals, $variance) {
            if (! $prevActuals->has($c->id)) {
                return [$c->id => null];
            }

            return [$c->id => $variance->annualLevel(
                (float) ($prevAmounts[$c->id] ?? 0),
                (float) $prevActuals[$c->id],
                $c->cash_flow,
            )];
        });

        return view('budget.index', [
            'year' => $year,
            'categories' => $categories,
            'budgets' => $budgets,
            'prevAmounts' => $prevAmounts,
            'prevActuals' => $prevActuals,
            'prevLevels' => $prevLevels,
            'viewPrefs' => ViewPreference::all(),
            'totals' => $summary->totalsForYear($year),
            'takeHomePay' => TakeHomePay::budgeted($year),
            'budgetExists' => $years->budgetExistsFor($year),
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
            'amountDisplay' => CurrentUser::budgetAmountDisplay(),
            // The itemize popup's "Suggest from ledger" reads the ledger, so it is
            // not rendered at all with Accounts off — and its endpoint 404s anyway.
            'accountsEnabled' => CurrentUser::accountsEnabled(),
            'hasBills' => Bill::forUser()->exists(),
        ]);
    }
}
