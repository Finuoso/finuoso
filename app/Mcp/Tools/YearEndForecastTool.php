<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;

class YearEndForecastTool extends BudgetReportTool
{
    protected string $name = 'year_end_forecast';

    protected string $title = 'Year-end forecast';

    protected string $description = <<<'MARKDOWN'
        Returns where the budget year is projected to land: each line's projected year
        end with a low-to-high range, the left-over amount (money in minus money out and
        transfers) against plan, the total under each whole-year assumption, the lines
        furthest from plan, and earlier years compared over the same tracked months (a
        year that did not track all of them is left out and named). A year reads as how
        it ended only once it is over. While it is open, the result gives the date its
        figures run through and names the lines with no entry in the latest tracked
        month, which count as 0 and may be bills not entered yet, or says the latest
        month is still under way. Lines whose figures include estimated months (filled
        from the budget or copied, not measured) are named under "Includes estimated
        months".
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportForecast($year);
    }
}
