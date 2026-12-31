<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\PayrollPart;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\BudgetMonths;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class BudgetSummaryService
{
    /**
     * Per-group and per-cash-flow budget totals for a year in one query
     * (replaces the repeated SUM() queries in legacy budget.php/insert.php).
     *
     * A group name is only unique *within* a cash flow — "Other" may exist in
     * both Cash In and Cash Out — so `groups` is nested under the cash flow
     * rather than keyed by name alone, which silently dropped one of the two.
     *
     * @return array{groups: array<int, array<string, float>>, cashFlows: array<int, float>}
     */
    public function totalsForYear(int $year): array
    {
        $rows = Category::forUser()
            ->leftJoin('budgets', function ($join) use ($year) {
                $join->on('budgets.category_id', '=', 'categories.id')
                    ->where('budgets.year', '=', $year);
            })
            ->groupBy('categories.cash_flow', 'categories.group_name')
            ->selectRaw('categories.cash_flow, categories.group_name, SUM(COALESCE(budgets.amount, 0)) as total')
            ->get();

        // Collection::groupBy unwraps the backed enum to its value, so both maps
        // come back keyed by the same int the views and payloads look up with.
        $byFlow = $rows->groupBy('cash_flow');

        return [
            'groups' => $byFlow->map(
                fn (Collection $group) => $group
                    ->mapWithKeys(fn ($r) => [$r->group_name => (float) $r->total])->all()
            )->all(),
            'cashFlows' => $byFlow->map(fn (Collection $group) => (float) $group->sum('total'))->all(),
        ];
    }

    /**
     * YTD budget-vs-actual per category. Budget is annual, actuals monthly:
     * the annual amount is prorated by elapsed months (the in-progress month
     * counts, matching how people check mid-month spending). `expected_ytd` is
     * that even proration whatever bills the line holds, because the client API
     * published it as such; overMonths() is what a page judges a line by.
     *
     * @return Collection<int, object{category_id:int, name:string, group_name:string,
     *   cash_flow:CashFlow, payroll_part:?PayrollPart, annual_budget:float, expected_ytd:float, actual_ytd:float}>
     */
    public function ytdComparison(int $year, ?Carbon $today = null): Collection
    {
        $today ??= UserClock::today();
        $monthsElapsed = $this->monthsElapsed($year, $today);

        $actuals = TrackingEntry::forUser()
            ->where('year', $year)->where('month', '<=', $monthsElapsed)
            ->groupBy('category_id')
            ->selectRaw('category_id, SUM(amount) as total')
            ->pluck('total', 'category_id');

        return Category::forUser()
            ->leftJoin('budgets', function ($join) use ($year) {
                $join->on('budgets.category_id', '=', 'categories.id')
                    ->where('budgets.year', '=', $year);
            })
            ->select('categories.id as category_id', 'budgets.amount', 'categories.name', 'categories.group_name', 'categories.cash_flow', 'categories.payroll_part')
            ->orderBy('categories.cash_flow')->orderBy('categories.group_name')
            ->orderBy('categories.sort_order')->orderBy('categories.name')
            ->get()
            ->map(fn ($row) => (object) [
                'category_id' => $row->category_id,
                'name' => $row->name,
                'group_name' => $row->group_name,
                'cash_flow' => $row->cash_flow,
                'payroll_part' => $row->payroll_part,
                'annual_budget' => (float) ($row->amount ?? 0),
                'expected_ytd' => round((float) ($row->amount ?? 0) * $monthsElapsed / 12, 2),
                'actual_ytd' => (float) ($actuals[$row->category_id] ?? 0),
            ]);
    }

    /**
     * The months of $year, up to the current one, that hold any tracking entry,
     * ascending. A month counts as tracked when it holds an entry, never because
     * the calendar passed it: the count BudgetProjectionService and
     * BudgetAccuracyService measure by, so the dashboard's "through N months"
     * agrees with the Forecast and Plan Accuracy reports.
     *
     * @return list<int>
     */
    public function trackedMonths(int $year, ?Carbon $today = null): array
    {
        return TrackingEntry::forUser()
            ->where('year', $year)->where('month', '<=', $this->monthsElapsed($year, $today))
            ->distinct()->orderBy('month')->pluck('month')
            ->map(fn ($month) => (int) $month)->all();
    }

    /**
     * ytdComparison()'s rows with each line's budget-to-date re-weighed to the
     * budget of the months given, normally those that carry tracking rather than
     * the calendar months elapsed. The calendar version read five tracked months
     * in December as five months of spending against twelve of budget, so the
     * dashboard showed 41% and its over-budget list could not see a line
     * spending at twice its pace. Actuals are unchanged, since every entry in an
     * elapsed month is in a tracked month.
     *
     * Copies, never the rows handed in, because a caller keeps both readings.
     *
     * @param  Collection<int, object>  $ytd
     * @param  array<int, int>  $months
     * @return Collection<int, object>
     */
    public function overMonths(Collection $ytd, BudgetMonths $budget, array $months): Collection
    {
        return $ytd->map(fn ($row) => (object) ([
            'expected_ytd' => round($budget->over($row->category_id, $months), 2),
        ] + (array) $row));
    }

    public function monthsElapsed(int $year, ?Carbon $today = null): int
    {
        $today ??= UserClock::today();

        if ($year < $today->year) {
            return 12;
        }

        return $year > $today->year ? 0 : $today->month;
    }
}
