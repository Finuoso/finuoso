<?php

namespace App\Http\Controllers\Api;

use App\Enums\CashFlow;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Services\BudgetSummaryService;
use App\Support\Money;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One budget year, line by line: the year's budget, what is tracked against it
 * so far, and what is left. Whole-year figures only (the budget-lines rule in
 * docs/api-rules.md): what a line's budget is *by now* is about to stop being a
 * twelfth a month, and v1 may not change what a published field means.
 */
class BudgetController extends Controller
{
    public function show(BudgetSummaryService $summary, int $year): JsonResponse
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $rows = $summary->ytdComparison($year);

        return response()->json(['data' => [
            'year' => $year,
            'has_budget' => Budget::forUser()->where('year', $year)->exists(),
            'totals' => collect(CashFlow::cases())->mapWithKeys(fn (CashFlow $flow) => [
                Str::snake($flow->name) => $this->figures($rows->where('cash_flow', $flow)),
            ]),
            'lines' => $rows->map(fn (object $row) => [
                'category_id' => $row->category_id,
                'name' => $row->name,
                'group' => $row->group_name,
                'cash_flow' => Str::snake($row->cash_flow->name),
            ] + $this->figures(collect([$row])))->values(),
        ]]);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{budget: string, actual: string, remaining: string}
     */
    private function figures(Collection $rows): array
    {
        $budget = (float) $rows->sum('annual_budget');
        $actual = (float) $rows->sum('actual_ytd');

        return [
            'budget' => Money::plain($budget),
            'actual' => Money::plain($actual),
            'remaining' => Money::plain(round($budget - $actual, 2)),
        ];
    }
}
