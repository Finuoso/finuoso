<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;

class PlanAccuracyTool extends BudgetReportTool
{
    protected string $name = 'plan_accuracy';

    protected string $title = 'Plan accuracy';

    protected string $description = <<<'MARKDOWN'
        Returns how well each past budget predicted its year, for up to five years at or
        before `year` that were both budgeted and tracked: spending against budget, how
        many lines landed within 10%, the typical miss, left over planned against
        actual, and the lines over or under budget in every one of those years.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportAccuracy($year);
    }
}
