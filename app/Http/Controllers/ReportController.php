<?php

namespace App\Http\Controllers;

use App\Enums\BudgetReport;
use App\Enums\CashFlow;
use App\Models\Category;
use App\Services\BudgetAccuracyService;
use App\Services\BudgetCategoryReportService;
use App\Services\BudgetFocusService;
use App\Services\BudgetForecastService;
use App\Services\BudgetMonthReviewService;
use App\Services\BudgetPlannerReportService;
use App\Services\BudgetReportCsvService;
use App\Services\BudgetReportService;
use App\Services\BudgetSeasonalityService;
use App\Services\YearNavigationService;
use App\Support\Csv\CsvWriter;
use App\Support\UserClock;
use App\Support\ViewPreference;
use App\Support\YearParam;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function budget(
        Request $request,
        BudgetReportService $report,
        YearNavigationService $years,
        ?int $year = null,
    ): View {
        // The selected year is the vantage point for everything that compares
        // two years — the summary, the per-year table, the category chart and
        // the movers. Totals by Year and the savings-rate trend list every
        // tracked year instead of comparing, so they stay on the calendar;
        // BudgetReportService holds both anchors.
        $year = YearParam::resolve($year);
        // The View menu's unit, which now governs only the category figures
        // below the summary — the per-year table, Totals by Year, Category by
        // Year and Biggest Movers.
        $display = ViewPreference::get('report.amount_display');
        // Each gauge's own unit. Neither is passed to the service: it computes
        // every view either way, and the browser reads the choice off the select.
        $gaugeView = ViewPreference::get('report.gauge_view');
        $cashGaugeView = ViewPreference::get('report.cash_gauge_view');

        $page = $report->multiYear($year, $display);
        $summary = $report->summary($year);

        // The per-category chart's picker needs real Category models —
        // <x-category-options> reads $category->id and ->cash_flow.
        $categories = Category::forUser()->ordered()->get();

        // Default the chart to the busiest expense category rather than the
        // first alphabetical one, which is as likely as not an all-zero chart.
        // The same ranking seeds every chart the reader adds after the first:
        // the browser opens each on the busiest category not already on screen.
        $activity = fn (object $row): float => array_sum($row->actuals) + abs($row->current_actual);
        $rankedChartCategories = ($page['sections'][CashFlow::Expense->value] ?? collect())
            ->flatten(1)->sortByDesc($activity)->pluck('category_id')->values()->all();
        $defaultChartCategory = $rankedChartCategories[0] ?? $categories->first()?->id;

        // A link naming one category — the Category Detail report's "Compare on
        // the Summary" — opens Category by Year on it. Only one of the reader's
        // own: anything else is ignored rather than refused, the same as a
        // stale localStorage id. The server draws the first card on it so the
        // section does not jump, and the browser adds it to the reader's cards.
        $requested = $request->integer('category') ?: null;
        $requestedChartCategory = $requested !== null && $categories->contains('id', $requested) ? $requested : null;
        if ($requestedChartCategory !== null) {
            $defaultChartCategory = $requestedChartCategory;
        }

        return view('reports.budget', [
            'year' => $year,
            'display' => $display,
            'gaugeView' => $gaugeView,
            'cashGaugeView' => $cashGaugeView,
            'savingsRateBasis' => ViewPreference::get('report.savings_rate_basis'),
            'summary' => $summary,
            ...$page,
            'categories' => $categories,
            'defaultChartCategory' => $defaultChartCategory,
            'chartPayload' => [
                'unit' => $display->value,
                'unitLabel' => $display->label(),
                'summary' => $summary,
                'stacked' => $page['stacked'],
                // The stacked chart spans every tracked year, so the one bar it
                // has to mark as in-progress is the calendar's, not the report's.
                'calendarYear' => $page['calendarYear'],
                'category' => [
                    ...$page['categoryChart'],
                    'year' => $year,
                    'calendarYear' => $page['calendarYear'],
                    'nextBudgetYear' => $page['nextBudgetYear'],
                    'pastYears' => $page['pastYears'],
                    'defaultId' => $defaultChartCategory,
                    'rankedIds' => $rankedChartCategories,
                    'requestedId' => $requestedChartCategory,
                ],
                'savingsRate' => $page['savingsRate'],
            ],
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ]);
    }

    /**
     * The CSV half of the report's Export modal. The PDF half is not here and
     * never will be: the page's five charts are drawn in the browser by
     * report-charts.js, so nothing rendered on the server can contain them —
     * see the report export rule in docs/budget-planner-rules.md.
     *
     * Takes the reader's display unit exactly as budget() does, so the file is
     * an export of the page in front of them rather than a second opinion about
     * it. The gauge views are not read here because both gauges export every
     * view they carry.
     */
    public function exportCsv(Request $request, BudgetReportCsvService $csv, int $year): StreamedResponse
    {
        $year = YearParam::clamp($year);
        // Which report the Export button was pressed on. An unknown name is the
        // Summary rather than a 404: the file is still an honest export of a page.
        $report = BudgetReport::tryFrom((string) $request->query('report')) ?? BudgetReport::Summary;

        if ($report === BudgetReport::Focus) {
            return CsvWriter::downloadRows("finuoso-budget-focus-{$year}.csv", $csv->exportFocus($year));
        }

        if ($report === BudgetReport::Forecast) {
            return CsvWriter::downloadRows("finuoso-budget-forecast-{$year}.csv", $csv->exportForecast($year));
        }

        if ($report === BudgetReport::Month) {
            $month = $request->integer('month') ?: null;
            $rows = $csv->exportMonth($year, $month);

            return CsvWriter::downloadRows("finuoso-budget-month-{$year}.csv", $rows);
        }

        if ($report === BudgetReport::Accuracy) {
            return CsvWriter::downloadRows("finuoso-budget-accuracy-{$year}.csv", $csv->exportAccuracy($year));
        }

        if ($report === BudgetReport::Seasonality) {
            return CsvWriter::downloadRows("finuoso-budget-seasonality-{$year}.csv", $csv->exportSeasonality($year));
        }

        if ($report === BudgetReport::Category) {
            $rows = $csv->exportCategory($year, $request->integer('category') ?: null);

            return CsvWriter::downloadRows("finuoso-budget-category-{$year}.csv", $rows);
        }

        if ($report === BudgetReport::Planner) {
            return CsvWriter::downloadRows("finuoso-budget-planner-{$year}.csv", $csv->exportPlanner($year));
        }

        $display = ViewPreference::get('report.amount_display');

        return CsvWriter::downloadRows(
            "finuoso-budget-report-{$year}.csv",
            $csv->export($year, $display),
        );
    }

    /**
     * Where to Focus: the spending lines that account for the year's overage,
     * ranked by dollars. Its own route and render rather than a section of the
     * Summary — see App\Enums\BudgetReport.
     */
    public function focus(BudgetFocusService $focus, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);

        return view('reports.focus', [
            'year' => $year,
            'calendarYear' => (int) UserClock::today()->year,
            'focus' => $focus->report($year),
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ]);
    }

    /**
     * The Year-End Forecast: where the year lands and what is left over when
     * it does.
     */
    public function forecast(BudgetForecastService $forecast, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);

        return view('reports.forecast', [
            'year' => $year,
            'calendarYear' => (int) UserClock::today()->year,
            'forecast' => $forecast->report($year),
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ]);
    }

    /**
     * The Next-Year Planner: what each line's own history says next year's
     * budget should be. Read from $year, it plans $year + 1.
     */
    public function planner(BudgetPlannerReportService $planner, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);

        return view('reports.planner', [
            'year' => $year,
            'calendarYear' => (int) UserClock::today()->year,
            'plan' => $planner->report($year),
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ]);
    }

    /**
     * Month in Review: one month against a twelfth of its budget, the months
     * before it and the same month last year. The month is a query parameter
     * rather than a path segment so the route keeps the year as its only
     * parameter, which is what the year band and the report selector pass.
     */
    public function month(Request $request, BudgetMonthReviewService $review, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);
        $month = $request->integer('month');

        return view('reports.month', [
            'review' => $review->report($year, $month >= 1 && $month <= 12 ? $month : null),
        ] + $this->reportFrame($years, $year));
    }

    /** Plan Accuracy: how well past budgets predicted the years they were written for. */
    public function accuracy(BudgetAccuracyService $accuracy, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);

        return view('reports.accuracy', ['accuracy' => $accuracy->report($year)] + $this->reportFrame($years, $year));
    }

    /** Seasonality: which months each line lands in, averaged over the tracked years. */
    public function seasonality(BudgetSeasonalityService $seasonality, YearNavigationService $years, int $year): View
    {
        $year = YearParam::resolve($year);

        return view('reports.seasonality', ['seasonality' => $seasonality->report($year)] + $this->reportFrame($years, $year));
    }

    /**
     * Category Detail: one line month by month against its budget, its history,
     * what it is made of and who it was paid to. The category is a path
     * segment, read from ?category= too so an older link still lands; an id
     * that is not the reader's own falls back to the busiest spending line
     * rather than a 404.
     */
    public function category(Request $request, BudgetCategoryReportService $detail, YearNavigationService $years, int $year, ?int $category = null): View
    {
        $year = YearParam::resolve($year);
        $category = $detail->resolveCategory($category ?? ($request->integer('category') ?: null), $year);
        $categories = Category::forUser()->ordered()->get();

        return view('reports.category', [
            'detail' => $category !== null ? $detail->report($year, $category) : null,
            'categories' => $categories,
            // Carried across a year move by the band and the arrows, so the year
            // changes and the line stays put. route() writes it into the path.
            'carry' => $category !== null ? ['category' => $category->id] : [],
        ] + $this->reportFrame($years, $year));
    }

    /**
     * What every report page needs for its year band.
     *
     * @return array<string, mixed>
     */
    private function reportFrame(YearNavigationService $years, int $year): array
    {
        return [
            'year' => $year,
            'calendarYear' => (int) UserClock::today()->year,
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ];
    }
}
