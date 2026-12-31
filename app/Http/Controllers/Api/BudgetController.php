<?php

namespace App\Http\Controllers\Api;

use App\Enums\CashFlow;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Services\BudgetByMonth;
use App\Services\BudgetSummaryService;
use App\Support\BudgetMonths;
use App\Support\Money;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One budget year, line by line: the year's budget, what is tracked against it
 * so far, and what is left, with the budget laid over its months (the
 * budget-lines rule in docs/api-rules.md).
 */
class BudgetController extends Controller
{
    public function show(BudgetSummaryService $summary, BudgetByMonth $byMonth, int $year): JsonResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $rows = $summary->ytdComparison($year);
        $months = $byMonth->forYear($year, $rows->pluck('annual_budget', 'category_id'));

        return response()->json(['data' => [
            'year' => $year,
            'has_budget' => Budget::forUser()->where('year', $year)->exists(),
            'totals' => collect(CashFlow::cases())->mapWithKeys(fn (CashFlow $flow) => [
                Str::snake($flow->name) => $this->figures($rows->where('cash_flow', $flow), $months),
            ]),
            'lines' => $rows->map(fn (object $row) => [
                'category_id' => $row->category_id,
                'name' => $row->name,
                'group' => $row->group_name,
                'cash_flow' => Str::snake($row->cash_flow->name),
            ] + $this->figures(collect([$row]), $months))->values(),
        ]]);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{budget: string, actual: string, remaining: string, budget_by_month: list<string>}
     */
    private function figures(Collection $rows, BudgetMonths $months): array
    {
        $budget = (float) $rows->sum('annual_budget');
        $actual = (float) $rows->sum('actual_ytd');
        $cents = $rows->map(fn (object $row) => $months->cents($row->category_id));

        return [
            'budget' => Money::plain($budget),
            'actual' => Money::plain($actual),
            'remaining' => Money::plain(round($budget - $actual, 2)),
            // January first, adding up to `budget`.
            'budget_by_month' => array_map(
                fn (int $month) => Money::plain(round((float) $cents->sum(fn (array $line) => $line[$month]), 2)), range(1, 12),
            ),
        ];
    }
}
