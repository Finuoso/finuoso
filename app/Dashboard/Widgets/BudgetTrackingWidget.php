<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Enums\CashFlow;
use App\Enums\PayrollPart;
use App\Models\DashboardWidget;
use App\Services\BudgetByMonth;
use App\Services\BudgetSummaryService;
use App\Support\BudgetMonths;
use App\Support\CurrentUser;
use App\Support\TrackingStart;
use App\Support\UserClock;
use Illuminate\Support\Collection;

class BudgetTrackingWidget extends WidgetType
{
    public function __construct(private BudgetSummaryService $summary, private BudgetByMonth $byMonth) {}

    public function key(): string
    {
        return 'budget-tracking';
    }

    public function label(): string
    {
        return 'Tracking to Budget';
    }

    public function description(): string
    {
        return 'Year-to-date spending and income against your budget, with the most over-budget categories.';
    }

    /**
     * Three readings of one query, because two audiences hold different promises.
     *
     * `budget` is what the widget draws: the year measured over the months that
     * carry tracking, against the budget of those months
     * (BudgetSummaryService::overMonths()), the way the Forecast and Plan
     * Accuracy reports measure it, plus the earlier months the
     * calendar has passed with nothing tracked, so the widget can name the gap
     * rather than count it as $0 spent.
     *
     * `calendar` is the same figures prorated by calendar months elapsed, which
     * is what `/api/v1/glance` and `financial_snapshot` have always published as
     * `months_elapsed` and `expense_expected`. The API compatibility rule
     * (docs/api-rules.md) forbids a change of meaning under the same name, so
     * GlanceSnapshot keeps those names on this block.
     *
     * `tracked` is the tracked months at an even twelfth each, published as
     * `…_tracked` before bills gave a line's months different budgets, and kept
     * for the same reason. `budget` goes out beside both as `…_by_month`.
     */
    public function data(DashboardWidget $widget): array
    {
        $year = (int) UserClock::today()->year;
        $ytd = $this->summary->ytdComparison($year);

        if ($ytd->isEmpty()) {
            return ['budget' => null, 'calendar' => null, 'tracked' => null];
        }

        $elapsed = $this->summary->monthsElapsed($year);
        $tracked = $this->summary->trackedMonths($year);
        $annual = $ytd->pluck('annual_budget', 'category_id');

        // Earlier months only: the month in progress is supposed to be half
        // empty (TrackLastMonthRule's reasoning), so it is never called missing.
        // Nor is a month from before the account existed (TrackingStart).
        $user = CurrentUser::get();
        $untracked = array_values(array_filter(
            array_diff(range(1, max(0, $elapsed - 1)), $tracked),
            fn (int $month) => TrackingStart::expects($user, $year, $month),
        ));

        return [
            'budget' => $this->figures($year, $this->summary->overMonths($ytd, $this->byMonth->forYear($year, $annual), $tracked), count($tracked)) + [
                'untracked_months' => $untracked,
            ],
            'calendar' => $this->figures($year, $ytd, $elapsed),
            'tracked' => $this->figures($year, $this->summary->overMonths($ytd, BudgetMonths::even($annual), $tracked), count($tracked)),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array<string, mixed>
     */
    private function figures(int $year, Collection $rows, int $months): array
    {
        $expenses = $rows->where('cash_flow', CashFlow::Expense);
        $income = $rows->where('cash_flow', CashFlow::Income);

        return [
            'year' => $year,
            'months' => $months,
            'expense_actual' => round($expenses->sum('actual_ytd'), 2),
            'expense_expected' => round($expenses->sum('expected_ytd'), 2),
            'income_actual' => round($income->sum('actual_ytd'), 2),
            'income_expected' => round($income->sum('expected_ytd'), 2),
            // Without paycheck tax, as Where to Focus lists them.
            'top_over_budget' => $expenses
                ->reject(fn ($row) => $row->payroll_part === PayrollPart::Tax)
                ->filter(fn ($row) => $row->expected_ytd > 0 && $row->actual_ytd > $row->expected_ytd)
                ->sortByDesc(fn ($row) => $row->actual_ytd / $row->expected_ytd)
                ->take(3)
                ->values(),
        ];
    }
}
