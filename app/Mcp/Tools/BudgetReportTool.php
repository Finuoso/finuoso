<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\ReportSections;
use App\Services\BudgetReportCsvService;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * A budget report, one tool per report rather than one tool taking a report
 * argument (both vendors refuse a catch-all). Each reads the report's own CSV
 * export as sections (App\Mcp\Figures\ReportSections says why).
 *
 * The year is validated rather than clamped, because YearParam::clamp() would
 * quietly answer about this year for a typo; and never resolve(), which would
 * move the year the user's own pages open on.
 */
abstract class BudgetReportTool extends ReadTool
{
    public const SCOPE = 'read:budget';

    /**
     * The export's rows for this report.
     *
     * @param  array<string, mixed>  $input  the validated arguments
     * @return iterable<list<string>>
     */
    abstract protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable;

    /** @return array<string, mixed> validation for arguments beyond `year` */
    protected function rules(): array
    {
        return [];
    }

    /** @return list<string> section headings to leave out */
    protected function drop(): array
    {
        return [];
    }

    public function answer(Request $request): array
    {
        $input = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:'.YearParam::max()],
            ...$this->rules(),
        ]);

        $year = (int) ($input['year'] ?? UserClock::today()->year);

        return ReportSections::from($this->rows(app(BudgetReportCsvService::class), $year, $input), $this->drop());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->description('The budget year to read. Defaults to the current year.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required(),
            'sections' => $schema->array()->items($schema->object([
                'heading' => $schema->string()->nullable(),
                'rows' => $schema->array()->items($schema->array()->items($schema->string()))
                    ->description('A headed section\'s first row usually names its columns. Amounts are decimal strings; a blank cell means untracked.'),
            ]))->required(),
        ];
    }
}
