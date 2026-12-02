<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\DebtFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * The debt what-if: the current course at a different monthly amount, one
 * simulation on an unsaved copy of the settings (DebtFigures::at()).
 */
class DebtPayoffAtTool extends ReadTool
{
    public const SCOPE = 'read:debts';

    protected string $name = 'debt_payoff_at';

    protected string $title = 'Debt payoff at a different monthly amount';

    protected string $description = <<<'MARKDOWN'
        Projects paying off the user's open debts with a different total each month,
        and returns it beside the current course in the same fields as
        `debt_overview`'s course: when they are paid off, total interest and cost, and
        the order they clear in. An amount below the debts' combined minimums is raised
        to them, as Finuoso's own projection does. `funding` says which pool pays the
        new amount, in `payment_capacity`'s tiers, and is null when there is no budget
        to judge against. Nothing is saved in Finuoso. All three are null when the user
        has no open debts.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate(['monthly_amount' => ['required', 'numeric', 'min:0', 'max:999999']]);

        return app(DebtFigures::class)->at((float) $input['monthly_amount'])
            ?? ['current' => null, 'what_if' => null, 'funding' => null];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'monthly_amount' => $schema->number()->required()->description('Total paid toward every debt each month.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'current' => $schema->object(DebtFigures::courseSchema($schema))->nullable(),
            'what_if' => $schema->object(DebtFigures::courseSchema($schema))->nullable(),
            'funding' => $schema->object(DebtFigures::fundingSchema($schema))->nullable(),
        ];
    }
}
