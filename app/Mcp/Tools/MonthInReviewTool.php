<?php

namespace App\Mcp\Tools;

use App\Services\BudgetReportCsvService;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class MonthInReviewTool extends BudgetReportTool
{
    protected string $name = 'month_in_review';

    protected string $title = 'Month in review';

    protected string $description = <<<'MARKDOWN'
        Returns one tracked month's spending and income beside three yardsticks: that
        month's budget (a twelfth of the year's, with bills in the months they are due), the average of the tracked months just before it,
        and the same month last year, with what was left over by each. Also the lines
        furthest over their budget and the ones unlike recent months. `month` is 1 to
        12; without it, the latest tracked month.
    MARKDOWN;

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        return $csv->exportMonth($year, isset($input['month']) ? (int) $input['month'] : null);
    }

    protected function rules(): array
    {
        return ['month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12']];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'month' => $schema->integer()->description('1 to 12. Defaults to the latest tracked month.')];
    }
}
