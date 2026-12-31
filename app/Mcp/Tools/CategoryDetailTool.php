<?php

namespace App\Mcp\Tools;

use App\Models\Category;
use App\Services\BudgetReportCsvService;
use App\Support\UnknownName;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * One budget line read in full, asked for by name (the model holds no ids).
 * A name that matches nothing is an error listing the names that would, the
 * TransactionLookup convention, rather than the report's own fallback to the
 * busiest line — an assistant asking about "Dining" must not be answered about
 * Groceries.
 *
 * The export's "Top payees" block is left out: payee text is stranger-written
 * and only `find_transactions` hands it over.
 */
class CategoryDetailTool extends BudgetReportTool
{
    protected string $name = 'category_detail';

    protected string $title = 'Category detail';

    protected string $description = <<<'MARKDOWN'
        Returns one budget category for a year: its annual budget and group, and each
        month's actual against its budget (a twelfth, with bills in the months they are due), with the difference and the
        running totals of both. The category is asked for by name.
    MARKDOWN;

    protected function rules(): array
    {
        return ['category' => ['required', 'string', 'max:255']];
    }

    protected function drop(): array
    {
        return ['Top payees'];
    }

    protected function rows(BudgetReportCsvService $csv, int $year, array $input): iterable
    {
        $categories = Category::forUser()->get(['id', 'name']);
        $match = $categories->first(fn (Category $c) => mb_strtolower($c->name) === mb_strtolower($input['category']));

        if ($match === null) {
            throw new UnknownName('category', $input['category'], $categories->pluck('name')->unique()->values()->all());
        }

        return $csv->exportCategory($year, $match->id);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'category' => $schema->string()->required()->description('The category\'s name, as the user calls it in Finuoso.'),
        ];
    }
}
