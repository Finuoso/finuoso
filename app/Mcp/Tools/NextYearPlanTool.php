<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;

class NextYearPlanTool extends BudgetReportTool
{
    protected string $name = 'next_year_plan';

    protected string $title = 'Next-year plan';

    protected string $description = <<<'MARKDOWN'
        Read from `year`, plans the year after it: for each category this year's
        budget, its projected or actual year end, last year's actual, a multi-year
        average (earlier years count only when tracked in all 12 months), a suggested
        figure for next year with the sentence saying which figure it is, flags (over or
        under budget several years running, no budget, budgeted but unused, an unusual
        year), and next year's budget once one exists.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportPlanner($year);
    }
}
