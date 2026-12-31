<?php

namespace App\Services;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Enums\ReportCashGaugeView;
use App\Enums\ReportGaugeView;
use App\Support\Money;
use App\Support\UserClock;
use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The budget report as a CSV.
 *
 * The report is not one grid, so this file is not one table: it is a sequence of
 * blocks, each opening with its own heading row and its own column row, separated
 * by a blank line — the shape TrackingCsvService already uses for its section
 * headings, widened. That is why it streams through CsvWriter::downloadRows()
 * rather than ::download(): a single leading header would have nothing to describe.
 *
 * Every figure comes from the two public BudgetReportService methods the report
 * controller itself calls, with the same arguments. Recomputing any of it here
 * would let the file drift from the page it claims to be an export of, and the
 * scaling rule alone (budgets ÷ 12, actuals ÷ tracked months, ratios never) is
 * enough surface for that to happen quietly.
 *
 * Amounts therefore arrive **already scaled** to the reader's
 * `report.amount_display`, which is why the file names its unit in the second
 * row: the same category can legitimately read 24000.00 or 2000.00 depending on
 * a preference that is nowhere else in the file. The two exceptions are the
 * page's own and are preserved: the monthly over/under block is per-month
 * whatever the unit says, and savings rates are ratios that never scale.
 *
 * Cells go through Money::plain() — a CSV cell is the plain form, never the
 * <x-money> component. Blank means untracked and stays blank, never 0.00, the
 * same distinction the grid draws with an em dash.
 */
class BudgetReportCsvService
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public function __construct(
        private BudgetReportService $report,
        private BudgetFocusService $focus,
        private BudgetPlannerReportService $planner,
        private BudgetForecastService $forecast,
        private BudgetAccuracyService $accuracy,
        private BudgetSeasonalityService $seasonality,
        private BudgetMonthReviewService $monthReview,
        private BudgetCategoryReportService $categoryReport,
    ) {}

    /**
     * Category Detail: one line month by month against its share of the
     * budget, then its top payees when the ledger is on. Takes the category the
     * page resolved, so a stale id exports the same fallback the page showed.
     *
     * @return Generator<int, list<string>>
     */
    public function exportCategory(int $year, ?int $categoryId = null, ?Carbon $today = null): Generator
    {
        $category = $this->categoryReport->resolveCategory($categoryId, $year, $today);

        if ($category === null) {
            yield ["Finuoso — Category Detail {$year}"];
            yield ['There are no categories'];

            return;
        }

        $page = $this->categoryReport->report($year, $category, $today);
        $money = fn (?float $value): string => $value === null ? '' : Money::plain($value);

        yield ["Finuoso — Category Detail, {$category->name} {$year}"];
        yield ['Group', $category->group_name];
        yield ['Annual budget', $page['budget'] > 0 ? Money::plain($page['budget']) : ''];

        yield [];
        yield ['Month', 'Budget', 'Actual', 'Difference', 'Actual to date', 'Budget to date'];
        foreach ($page['months'] as $row) {
            yield [
                self::MONTHS[$row->month - 1], $money($row->budget), $money($row->actual),
                $money($row->diff), $money($row->cum_actual), $money($row->cum_budget),
            ];
        }

        if ($page['payees'] !== null) {
            yield [];
            yield ['Top payees'];
            yield ['Payee', 'Total', 'Transactions', 'Last on'];
            foreach ($page['payees']['rows'] as $payee) {
                yield [$payee->name, Money::plain($payee->total), (string) $payee->count, $payee->last_on];
            }
        }
    }

    /**
     * Month in Review: every line of one month beside that month of its budget,
     * its recent average and the same month last year.
     *
     * @return Generator<int, list<string>>
     */
    public function exportMonth(int $year, ?int $month = null, ?Carbon $today = null): Generator
    {
        $review = $this->monthReview->report($year, $month, $today);
        $money = fn (?float $value): string => $value === null ? '' : Money::plain($value);

        if ($review['state'] !== 'ready') {
            yield ["Finuoso — Month in Review {$year}"];
            yield ['Nothing is tracked'];

            return;
        }

        $name = self::MONTHS[$review['month'] - 1];
        yield ["Finuoso — Month in Review, {$name} {$year}"];
        if ($review['missing'] !== []) {
            yield [($review['underWay'] ? 'No entry yet in ' : 'No entry in ').$name.' (counted as 0)', implode('; ', $review['missing'])];
        }
        yield ['Recent average over', implode(', ', array_map(
            fn (array $at) => self::MONTHS[$at[1] - 1].' '.$at[0], array_reverse($review['trailing']),
        ))];

        $columns = ['actual', 'budget', 'recent', 'last_year'];
        $shown = fn (string $column): bool => match ($column) {
            'recent' => $review['trailing'] !== [],
            'last_year' => $review['hasLastYear'],
            default => true,
        };

        foreach (CashFlow::cases() as $flow) {
            if (! isset($review['sections'][$flow->value])) {
                continue;
            }

            yield [];
            yield [$flow->sectionHeading()];
            yield ['Category', 'Group', $name, 'Budget', 'Difference', 'Recent average', $name.' '.($year - 1)];

            foreach ($review['sections'][$flow->value] as $row) {
                yield [
                    $row->name, $row->group_name, $row->entered ? Money::plain($row->actual) : '',
                    $row->budget > 0 ? Money::plain($row->budget) : '',
                    $money($row->vs_budget), $money($row->recent), $money($row->last_year),
                ];
            }

            yield [
                $flow->totalLabel(), '',
                Money::plain($review['totals']['actual'][$flow->value]),
                Money::plain($review['totals']['budget'][$flow->value]),
                '',
                $shown('recent') ? Money::plain($review['totals']['recent'][$flow->value]) : '',
                $shown('last_year') ? Money::plain($review['totals']['last_year'][$flow->value]) : '',
            ];
        }

        yield [];
        yield ['Left over (in, less out, less transfers)', '', $money($review['left']['actual']), $money($review['left']['budget']), '',
            $money($review['left']['recent']), $money($review['left']['last_year'])];
    }

    /**
     * Plan Accuracy: each year's summary, then every line's budget, actual and
     * difference per year. Budgets are the share for the months that year
     * tracked, as on the page.
     *
     * @return Generator<int, list<string>>
     */
    public function exportAccuracy(int $year, ?Carbon $today = null): Generator
    {
        $accuracy = $this->accuracy->report($year, $today);
        $years = $accuracy['years'];

        yield ["Finuoso — Plan Accuracy through {$year}"];

        if ($years === []) {
            yield ['No year has both a budget and tracking'];

            return;
        }

        yield [];
        yield ['Year by year'];
        yield ['Year', 'Months tracked', CashFlow::Expense->totalLabel().' budget', 'Actual', 'Budgeted lines', 'On plan',
            'Typical miss %', 'Unbudgeted spending', 'Left over planned', 'Left over actual'];

        foreach ($accuracy['summaries'] as $summary) {
            yield [
                (string) $summary['year'], (string) $summary['trackedMonths'],
                Money::plain($summary['budget'][CashFlow::Expense->value]),
                Money::plain($summary['actual'][CashFlow::Expense->value]),
                (string) $summary['lines'], (string) $summary['onPlan'],
                $summary['typicalMiss'] === null ? '' : (string) $summary['typicalMiss'],
                Money::plain($summary['unbudgeted']),
                Money::plain($summary['leftPlanned']), Money::plain($summary['leftActual']),
            ];
        }

        $header = ['Category', 'Group'];
        foreach ($years as $y) {
            array_push($header, "{$y} budget", "{$y} actual", "{$y} difference");
        }
        $header[] = 'Record';

        foreach (CashFlow::cases() as $flow) {
            if (! isset($accuracy['sections'][$flow->value])) {
                continue;
            }

            yield [];
            yield [$flow->sectionHeading()];
            yield $header;

            foreach ($accuracy['sections'][$flow->value] as $group) {
                foreach ($group['rows'] as $row) {
                    $line = [$row->name, $row->group_name];
                    foreach ($years as $y) {
                        $cell = $row->cells[$y];
                        array_push($line, ...($cell === null ? ['', '', ''] : [
                            Money::plain($cell->budget), Money::plain($cell->actual), Money::plain($cell->diff),
                        ]));
                    }
                    $line[] = $row->tendency ?? '';

                    yield $line;
                }
            }
        }
    }

    /**
     * Seasonality: every line's average for each month of the year, to the
     * cent. A month no year has tracked is left out of the file, as it is on
     * the page.
     *
     * @return Generator<int, list<string>>
     */
    public function exportSeasonality(int $year, ?Carbon $today = null): Generator
    {
        $seasonality = $this->seasonality->report($year, $today);

        yield ["Finuoso — Seasonality through {$year}"];

        if ($seasonality['state'] !== 'ready') {
            yield ['Nothing is tracked'];

            return;
        }

        yield ['Years averaged', implode(', ', $seasonality['years'])];

        $months = array_keys($seasonality['coverage']);
        $header = ['Category', 'Group', ...array_map(fn (int $m) => self::MONTHS[$m - 1], $months), 'Average month', 'Average month of budget', 'Seasonal'];

        yield ['Years behind each month', '', ...array_map('strval', array_values($seasonality['coverage']))];

        foreach (CashFlow::cases() as $flow) {
            if (! isset($seasonality['sections'][$flow->value])) {
                continue;
            }

            yield [];
            yield [$flow->sectionHeading()];
            yield $header;

            foreach ($seasonality['sections'][$flow->value] as $row) {
                yield [
                    $row->name, $row->group_name,
                    ...array_map(fn (float $amount) => Money::plain($amount), array_values($row->months)),
                    Money::plain($row->average),
                    $row->monthly_budget > 0 ? Money::plain($row->monthly_budget) : '',
                    $row->seasonal ? 'yes' : '',
                ];
            }

            $total = $seasonality['totals'][$flow->value];
            yield [
                $flow->totalLabel(), '',
                ...array_map(fn (float $amount) => Money::plain($amount), array_values($total->months)),
                Money::plain($total->average),
            ];
        }
    }

    /**
     * The Year-End Forecast. Annual dollars; the closing "where it could go"
     * card is left out, being links rather than figures of this report.
     *
     * @return Generator<int, list<string>>
     */
    public function exportForecast(int $year, ?Carbon $today = null): Generator
    {
        $forecast = $this->forecast->report($year, $today);
        $money = fn (?float $value): string => $value === null ? '' : Money::plain($value);
        $endLabel = $forecast['complete'] ? 'Actual' : 'Projected year end';

        yield ["Finuoso — Year-End Forecast {$year}"];
        yield ['Months tracked', (string) $forecast['trackedMonths']];
        yield from $this->openYear($forecast['open']);
        yield from $this->estimatedLines($forecast['estimated']);

        yield [];
        yield ['Left over (in, less out, less transfers)'];
        yield ['Budgeted', Money::plain($forecast['left']['planned'])];
        yield ['So far', Money::plain($forecast['left']['soFar'])];
        yield [$endLabel, Money::plain($forecast['left']['expected'])];
        yield ['Against the budget', Money::plain($forecast['left']['versusPlan'])];

        if ($forecast['methods'] !== []) {
            yield [];
            yield ['If the rest of the year…'];
            yield ['Assumption', CashFlow::Income->totalLabel(), CashFlow::Expense->totalLabel(), CashFlow::Transfer->totalLabel(), 'Left over'];

            foreach ($forecast['methods'] as $method) {
                yield [
                    $method['label'],
                    Money::plain($method['flows'][CashFlow::Income->value]),
                    Money::plain($method['flows'][CashFlow::Expense->value]),
                    Money::plain($method['flows'][CashFlow::Transfer->value]),
                    Money::plain($method['left']),
                ];
            }
        }

        foreach (CashFlow::cases() as $flow) {
            if (! isset($forecast['sections'][$flow->value])) {
                continue;
            }

            yield [];
            yield [$flow->sectionHeading()];
            yield ['Category', 'Group', 'Budget', 'So far', $endLabel, 'Low', 'High', 'Effect on left over'];

            foreach ($forecast['sections'][$flow->value] as $group) {
                foreach ($group as $row) {
                    yield [
                        $row->name, $row->group_name, Money::plain($row->annual_budget), Money::plain($row->actual),
                        $money($row->expected), $money($row->low), $money($row->high), $money($row->effect),
                    ];
                }
            }

            yield [
                $flow->totalLabel(), '',
                Money::plain($forecast['totals']['planned'][$flow->value]),
                Money::plain($forecast['totals']['soFar'][$flow->value]),
                Money::plain($forecast['totals']['expected'][$flow->value]),
            ];
        }

        if ($forecast['samePoint'] !== []) {
            yield [];
            yield ['Same point in earlier years, through '.$forecast['samePoint']['months'].' tracked months'];
            yield ['Year', CashFlow::Income->totalLabel(), CashFlow::Expense->totalLabel(), CashFlow::Transfer->totalLabel(), 'Left over'];

            foreach ($forecast['samePoint']['years'] as $point) {
                yield [
                    (string) $point['year'],
                    Money::plain($point['flows'][CashFlow::Income->value]),
                    Money::plain($point['flows'][CashFlow::Expense->value]),
                    Money::plain($point['flows'][CashFlow::Transfer->value]),
                    Money::plain($point['left']),
                ];
            }

            if ($forecast['samePoint']['leftOut'] !== []) {
                yield ['Left out, not tracked in all of those months', implode('; ', $forecast['samePoint']['leftOut'])];
            }
        }
    }

    /**
     * What an open year's figures cover, as the page says it above them.
     * Nothing for a year that is over.
     *
     * @param  ?array{through:Carbon, month:string, missing:list<string>, partial?:bool}  $open
     * @return Generator<int, list<string>>
     */
    private function openYear(?array $open): Generator
    {
        if ($open === null) {
            return;
        }

        yield ['Figures run through', $open['through']->toDateString()];

        if ($open['partial'] ?? false) {
            yield [$open['month'].' is still under way', 'each line is projected to reach at least its usual month'];

            if ($open['missing'] !== []) {
                yield ['No entry yet in '.$open['month'], implode('; ', $open['missing'])];
            }

            return;
        }

        if ($open['missing'] !== []) {
            yield ['No entry in '.$open['month'].' (counted as 0)', implode('; ', $open['missing'])];
        }
    }

    /**
     * The lines whose figures include estimated months, as the page names them.
     *
     * @param  list<string>  $names
     * @return Generator<int, list<string>>
     */
    private function estimatedLines(array $names): Generator
    {
        if ($names !== []) {
            yield ['Includes estimated months', implode('; ', $names)];
        }
    }

    /**
     * The Next-Year Planner. Annual amounts throughout, one row per category
     * under its cash-flow heading, a blank where the page shows an em dash.
     *
     * @return Generator<int, list<string>>
     */
    public function exportPlanner(int $year, ?Carbon $today = null): Generator
    {
        $plan = $this->planner->report($year, $today);
        $planYear = $plan['planYear'];
        $money = fn (?float $value): string => $value === null ? '' : Money::plain($value);

        yield ["Finuoso — Next-Year Planner, {$planYear} from {$year}"];
        yield ['Amounts', 'Per year'];
        yield ['Months tracked in '.$year, (string) $plan['trackedMonths']];
        yield from $this->openYear($plan['open']);
        if ($plan['partialYears'] !== []) {
            yield ['Left out, not tracked in all '.BudgetPlannerReportService::HISTORY_MONTHS.' months', implode('; ', array_keys($plan['partialYears']))];
        }

        // A year still in progress carries its projection's spread, as the page does.
        $spread = ! $plan['complete'];
        $columns = [
            'Category', 'Group', "{$year} Budget", $plan['complete'] ? "{$year} Actual" : "{$year} Projected",
            ...($spread ? ["{$year} Low", "{$year} High"] : []),
            ($year - 1).' Actual', 'Average', 'Average years', 'Change vs '.($year - 1).' %',
            "Suggested {$planYear}", 'Why', 'Notes',
        ];
        if ($plan['hasNextBudget']) {
            $columns[] = "{$planYear} Budget";
            $columns[] = 'Budget minus suggested';
        }

        foreach (CashFlow::cases() as $flow) {
            if (! isset($plan['sections'][$flow->value])) {
                continue;
            }

            yield [];
            yield [$flow->sectionHeading()];
            yield $columns;

            foreach ($plan['sections'][$flow->value] as $group) {
                foreach ($group as $row) {
                    $line = [
                        $row->name, $row->group_name, Money::plain($row->annual_budget), $money($row->current),
                        ...($spread ? [$money($row->current_low), $money($row->current_high)] : []),
                        $money($row->last), $money($row->average), (string) $row->average_years,
                        $row->trend === null ? '' : (string) $row->trend['pct'],
                        $money($row->suggested), (string) $row->reason,
                        implode('; ', array_column($row->flags, 'label')),
                    ];
                    if ($plan['hasNextBudget']) {
                        $line[] = $money($row->next_budget);
                        $line[] = $money($row->gap);
                    }

                    yield $line;
                }
            }

            $total = $plan['totals'][$flow->value];
            $line = [
                $flow->totalLabel(), '', Money::plain($total['budget']), Money::plain($total['current']),
                ...($spread ? ['', ''] : []),
                '', '', '', '', Money::plain($total['suggested']), '', '',
            ];
            if ($plan['hasNextBudget']) {
                $line[] = Money::plain($total['next_budget']);
            }

            yield $line;
        }

        yield [];
        yield ['Budget Remaining'];
        yield ["{$year} Budget", Money::plain($plan['remaining']['budget']['amount'])];
        yield ["Suggested {$planYear}", Money::plain($plan['remaining']['suggested']['amount'])];
        if ($plan['remaining']['next_budget'] !== null) {
            yield ["{$planYear} Budget", Money::plain($plan['remaining']['next_budget']['amount'])];
        }
    }

    /**
     * The Where to Focus report. Dollars for the tracked window throughout —
     * that report takes no display unit, so neither does its file.
     *
     * @return Generator<int, list<string>>
     */
    public function exportFocus(int $year, ?Carbon $today = null): Generator
    {
        $focus = $this->focus->report($year, $today);

        yield ["Finuoso — Where to Focus {$year}"];
        yield ['Months tracked', (string) $focus['trackedMonths']];
        yield from $this->estimatedLines($focus['estimated']);
        if ($focus['paycheckTax'] !== []) {
            yield ['Left out: tax taken from your pay', implode('; ', $focus['paycheckTax'])];
        }

        yield [];
        yield ['Over budget'];

        if ($focus['over']->isEmpty()) {
            yield [$focus['state'] === 'ready' ? 'Nothing is over budget' : 'Needs a budget and some tracked months'];
        } else {
            yield [
                'Category', 'Group', 'Budget to date', 'Spent', 'Over by', 'Share of overage %',
                'Months over', 'Year budget', 'Projected year end', 'Per month to land on budget',
            ];

            foreach ($focus['over'] as $row) {
                yield [
                    $row->name,
                    $row->group_name,
                    Money::plain($row->expected),
                    Money::plain($row->actual),
                    Money::plain($row->over),
                    (string) $row->share_pct,
                    (string) $row->months_over,
                    Money::plain($row->annual_budget),
                    $row->projected === null ? '' : Money::plain($row->projected),
                    $row->to_land === null ? '' : Money::plain($row->to_land),
                ];
            }

            yield ['Total over', '', '', '', Money::plain($focus['totalOver'])];
            yield ['Under budget elsewhere', '', '', '', Money::plain($focus['totalUnder'])];
        }

        yield [];
        yield ['Spent with no budget'];

        if ($focus['unbudgeted']->isEmpty()) {
            yield ['None'];

            return;
        }

        yield ['Category', 'Group', 'Spent', 'Months with spending'];

        foreach ($focus['unbudgeted'] as $row) {
            yield [$row->name, $row->group_name, Money::plain($row->actual), (string) $row->months];
        }
    }

    /**
     * @return Generator<int, list<string>>
     */
    public function export(int $year, BudgetAmountDisplay $display, ?Carbon $today = null): Generator
    {
        $today ??= UserClock::today();
        $page = $this->report->multiYear($year, $display, $today);
        $summary = $this->report->summary($year, $today);

        yield ["Finuoso — Budget Report {$year}"];
        yield ['Category amounts', $display->label()];

        // Per month, a year's divisor is its tracked months, so the headings
        // name it. Per year, nothing was divided and they stay bare.
        $monthly = $display === BudgetAmountDisplay::Monthly;
        if ($monthly && $page['openMonth'] !== null) {
            yield ['Month in progress', "{$page['openMonth']} (counts as a full month)"];
        }

        yield from $this->summaryBlock($summary);
        yield from $this->monthlyBlock($summary);
        yield from $this->totalsByYearBlock($page['stacked'], $monthly ? $page['monthCounts'] : []);
        yield from $this->detailBlock($year, $page, $monthly);
        yield from $this->moversBlock($year, $page['topMovers'], $page['moverMonths']);
        yield from $this->savingsRateBlock($page['savingsRate']);
    }

    /** " (3 tracked months)" for a year short of twelve, and nothing for a full or uncounted one. */
    private function covers(?int $months): string
    {
        return $months === null || $months < 1 || $months >= 12
            ? ''
            : " ({$months} tracked ".Str::plural('month', $months).')';
    }

    /**
     * Both gauges, every view. The cards each carry a select over all of their
     * views rather than one chosen figure (the report's card-select rule), so
     * exporting only the currently selected view would drop half of what the
     * page holds — and which half would depend on a preference the file cannot
     * express.
     */
    private function summaryBlock(array $summary): Generator
    {
        yield [];
        yield ['Summary'];
        yield ['Measure', 'View', 'Actual', 'Reference'];

        $spendLabel = CashFlow::Expense->sectionHeading().' vs. Budget';

        if ($summary['spendGauge'] !== null) {
            foreach (ReportGaugeView::cases() as $view) {
                $figures = $summary['spendGauge']['views'][$view->value];
                // The page's readout says how many months the annual figure
                // covers when one is missing, so the file has to as well.
                $covers = $view === ReportGaugeView::AnnualTotal && $summary['spendGauge']['missingMonths'] > 0
                    ? ' ('.$summary['spendGauge']['monthsWithData'].' tracked '.Str::plural('month', $summary['spendGauge']['monthsWithData']).')'
                    : '';
                yield [
                    $spendLabel,
                    $view->label().$covers,
                    Money::plain($figures['value']),
                    Money::plain($figures['reference']),
                ];
            }
        } else {
            yield [$spendLabel, 'Not enough tracked months', '', ''];
        }

        // Labeled as the card is: before transfers, since the Year-End Forecast's
        // figure is after them, and for the tracked months its plan covers.
        $cashLabel = 'Net Cash Flow before transfers';

        if ($summary['cashGauge'] !== null) {
            $months = $summary['cashGauge']['monthsTracked'];
            foreach (ReportCashGaugeView::cases() as $view) {
                $figures = $summary['cashGauge']['trackedViews'][$view->value];
                yield [
                    $cashLabel,
                    $view->label()." ({$months} tracked ".Str::plural('month', $months).')',
                    Money::plain($figures['value']),
                    Money::plain($figures['reference']),
                ];
            }
        } else {
            yield [$cashLabel, 'Not enough tracked months', '', ''];
        }
    }

    /**
     * Per-month, never scaled — a monthly delta ×12 is a claim about a year no
     * month made, the same reason monthlyDeltas() ignores the display unit. An
     * untracked month leaves every cell blank rather than writing 0.00, which
     * would read as a month of no spending.
     */
    private function monthlyBlock(array $summary): Generator
    {
        yield [];
        yield ['Monthly Over / Under'];

        if ($summary['monthly'] === null) {
            yield ['Needs some tracked months'];

            return;
        }

        yield ['Month', 'Actual', 'Budget', 'Over / Under'];

        foreach (self::MONTHS as $index => $name) {
            $actual = $summary['monthly']['actuals'][$index + 1] ?? null;
            $budget = $summary['monthly']['budgets'][$index + 1];

            yield $actual === null
                ? [$name, '', '', '']
                : [$name, Money::plain($actual), Money::plain($budget), Money::plain($actual - $budget)];
        }
    }

    /**
     * Group totals per tracked year, per cash-flow section. Groups arrive in the
     * chart's own slot order (descending all-years total), so the file lists them
     * the way the legend does; a section with nothing tracked is skipped rather
     * than written as an empty table. `values` is sparse — a group with no entry
     * in a year gets a blank cell, not a zero.
     *
     * @param  array<int, int>  $monthCounts  year => tracked months, empty when nothing was averaged
     */
    private function totalsByYearBlock(array $stacked, array $monthCounts): Generator
    {
        yield [];
        yield ['Totals by Year'];

        if (empty($stacked['years'])) {
            yield ['Nothing tracked yet'];

            return;
        }

        yield array_merge(['Section', 'Group'], array_map(fn (int $year) => $year.$this->covers($monthCounts[$year] ?? null), $stacked['years']));

        foreach ($stacked['sections'] as $section) {
            foreach ($section['groups'] as $group) {
                $row = [$section['heading'], $group['name']];
                foreach ($stacked['years'] as $year) {
                    $row[] = isset($group['values'][$year]) ? Money::plain($group['values'][$year]) : '';
                }
                yield $row;
            }
        }
    }

    /**
     * The year-by-year table, column for column as the grid draws it: past years,
     * the selected year's budget/actual pair, then next year's budget when there
     * is one. Section headings, group subtotals and the Net row all come along —
     * they are what makes the block readable without the page beside it.
     */
    private function detailBlock(int $year, array $page, bool $monthly): Generator
    {
        ['pastYears' => $pastYears, 'calendarYear' => $calendarYear] = $page;
        $nextBudgetYear = $page['nextBudgetYear'];
        $hasActuals = $page['monthsElapsed'] > 0;
        $actualLabel = $year === $calendarYear ? 'YTD' : 'Actual';

        yield [];
        yield ['Year-by-year detail'];

        $header = ['Category'];
        foreach ($pastYears as $py) {
            // A past column can be the calendar year itself, but only from a
            // future vantage — and that one is still in progress.
            $header[] = $py.($py === $calendarYear ? ' YTD' : '').$this->covers($monthly ? $page['monthCounts'][$py] : null);
        }
        $header[] = "{$year} Budget";
        $header[] = "{$year} {$actualLabel}".$this->covers($monthly ? $page['monthsTracked'] : null);
        if ($nextBudgetYear !== null) {
            $header[] = "{$nextBudgetYear} Budget";
        }

        yield $header;

        $sections = $page['sections'];

        foreach ([CashFlow::Income, CashFlow::Expense, CashFlow::Transfer] as $flow) {
            if (! isset($sections[$flow->value])) {
                continue;
            }

            yield [$flow->sectionHeading()];

            foreach ($sections[$flow->value] as $groupName => $group) {
                foreach ($group as $row) {
                    $cells = [$row->name];
                    foreach ($pastYears as $py) {
                        $cells[] = isset($row->actuals[$py]) ? Money::plain($row->actuals[$py]) : '';
                    }
                    $cells[] = Money::plain($row->current_budget);
                    $cells[] = $hasActuals ? Money::plain($row->current_actual) : '';
                    if ($nextBudgetYear !== null) {
                        $cells[] = $row->next_budget === null ? '' : Money::plain($row->next_budget);
                    }
                    yield $cells;
                }

                $subtotal = ["{$groupName} subtotal"];
                foreach ($pastYears as $py) {
                    $subtotal[] = Money::plain($group->sum(fn ($r) => $r->actuals[$py] ?? 0));
                }
                $subtotal[] = Money::plain($group->sum('current_budget'));
                $subtotal[] = $hasActuals ? Money::plain($group->sum('current_actual')) : '';
                if ($nextBudgetYear !== null) {
                    $subtotal[] = Money::plain($group->sum(fn ($r) => $r->next_budget ?? 0));
                }
                yield $subtotal;
            }
        }

        $net = ['Net'];
        foreach ($pastYears as $py) {
            $net[] = Money::plain($page['net']['byYear'][$py] ?? 0);
        }
        $net[] = Money::plain($page['net']['currentBudget']);
        $net[] = $hasActuals ? Money::plain($page['net']['currentActual']) : '';
        if ($nextBudgetYear !== null) {
            $net[] = Money::plain($page['net']['nextBudget'] ?? 0);
        }

        yield $net;
        yield ['Net is income minus expenses; transfers are excluded.'];
    }

    /**
     * @param  Collection<int, object>  $movers
     */
    private function moversBlock(int $year, $movers, int $months): Generator
    {
        yield [];
        // Names both years rather than saying "last year": from a past vantage
        // the pair being compared is not the obvious one. The months are the
        // ones both years tracked, so the count is part of the figure.
        yield ['Biggest Movers — '.$year.' vs. '.($year - 1)
            .($movers->isEmpty() ? '' : " ({$months} ".Str::plural('month', $months).' tracked in both)')];

        if ($movers->isEmpty()) {
            yield ['Needs the same months tracked in both years'];

            return;
        }

        yield ['Category', (string) ($year - 1), (string) $year, 'Change'];

        foreach ($movers as $mover) {
            yield [
                $mover->name,
                Money::plain($mover->prior),
                Money::plain($mover->current),
                Money::plain($mover->change),
            ];
        }
    }

    /**
     * A ratio, so it never takes the display unit. Written as a percentage
     * *number* rather than an "18.2%" string so the column stays arithmetic in a
     * spreadsheet; a year whose income was zero or negative has no rate and gets
     * a blank cell, not a zero.
     */
    private function savingsRateBlock(array $savingsRate): Generator
    {
        yield [];
        yield ['Savings Rate by Year'];

        if (empty($savingsRate['years'])) {
            yield ['Appears once a year has tracked income'];

            return;
        }

        $percent = fn (?float $rate): string => $rate === null ? '' : (string) round($rate * 100, 2);

        // Both bases whenever the card offers both, as the gauges export every
        // view they carry. The assistant's budget summary reads this block, so
        // each heading says which one it is.
        if ($savingsRate['afterTax'] === null) {
            yield ['Year', 'Savings rate (%)'];

            foreach ($savingsRate['years'] as $index => $year) {
                yield [(string) $year, $percent($savingsRate['rates'][$index] ?? null)];
            }

            return;
        }

        yield ['Year', 'Savings rate, share of income after tax (%)', 'Savings rate, share of income before tax (%)'];

        foreach ($savingsRate['years'] as $index => $year) {
            yield [
                (string) $year,
                $percent($savingsRate['afterTax'][$index] ?? null),
                $percent($savingsRate['rates'][$index] ?? null),
            ];
        }
    }
}
