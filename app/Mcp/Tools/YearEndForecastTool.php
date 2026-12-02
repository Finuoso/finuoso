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
        furthest from plan, and earlier years compared over the same tracked months. A
        finished year reads as how it ended.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportForecast($year);
    }
}
