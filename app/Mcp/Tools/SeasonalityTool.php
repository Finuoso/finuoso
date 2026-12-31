<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;

class SeasonalityTool extends BudgetReportTool
{
    protected string $name = 'seasonality';

    protected string $title = 'Seasonality';

    protected string $description = <<<'MARKDOWN'
        Returns spending by category and month, each month averaged over up to five
        tracked years at or before `year`: the heaviest and lightest months, the lines
        whose heaviest month is at least twice their own average, and for each line its
        average month of budget and how many months usually run past their own.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportSeasonality($year);
    }
}
