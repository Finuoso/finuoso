<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;

class WhereToFocusTool extends BudgetReportTool
{
    protected string $name = 'where_to_focus';

    protected string $title = 'Where to focus';

    protected string $description = <<<'MARKDOWN'
        Returns the spending categories over budget so far this year, ranked by
        dollars over, each with its share of the total overage, how many months ran
        over, the year end at this pace and what each remaining month can carry to land
        on budget; then spending with no budget at all. Budget to date counts only the
        months that carry tracking. Lines whose figures include estimated months
        (filled from the budget or copied, not measured) are named under "Includes
        estimated months".
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportFocus($year);
    }
}
