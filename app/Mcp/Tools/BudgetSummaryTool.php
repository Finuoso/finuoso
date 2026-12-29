<?php

namespace App\Mcp\Tools;

use App\Enums\BudgetAmountDisplay;
use App\Services\BudgetReportCsvService;

class BudgetSummaryTool extends BudgetReportTool
{
    protected string $name = 'budget_summary';

    protected string $title = 'Budget report';

    protected string $description = <<<'MARKDOWN'
        Returns the budget report for one year as Finuoso exports it: spending and
        income against budget, how far over or under each month ran, totals by
        category group for each tracked year, every category by year, the categories
        that moved most against last year over the months tracked in both years, and
        the savings rate by year. Category amounts are full-year figures.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->export($year, BudgetAmountDisplay::Annual);
    }
}
