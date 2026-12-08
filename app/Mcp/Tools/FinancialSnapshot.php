<?php

namespace App\Mcp\Tools;

use App\Support\GlanceSnapshot;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Net worth, the budget year so far and the open savings goals — the phone's
 * glance (App\Support\GlanceSnapshot), handed to an assistant as the same
 * restated value object, never the rows behind it.
 *
 * Needs `read:dashboard`, the scope the phone's `/glance` names. A token
 * without it never sees the tool in `tools/list` (shouldRegister()), and a
 * call by name is refused in handle() too, since a list is not a gate.
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class FinancialSnapshot extends Tool
{
    public const SCOPE = 'read:dashboard';

    protected string $name = 'financial_snapshot';

    protected string $title = 'Financial snapshot';

    protected string $description = <<<'MARKDOWN'
        Returns the user's current figures from Finuoso: net worth (with its account,
        retirement and debt totals), this budget year so far (spending and income
        against budget through the months elapsed, and the categories furthest over
        budget), and each open savings goal with its target, amount saved, target date
        and status. Amounts are decimal strings in the user's currency. A section is
        null when the user has not set that feature up.
    MARKDOWN;

    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->tokenCan(self::SCOPE);
    }

    public function handle(Request $request, GlanceSnapshot $snapshot): Response|ResponseFactory
    {
        if (! $this->shouldRegister($request)) {
            return Response::error('This connection was not granted the read:dashboard scope.');
        }

        return Response::structured($snapshot->data());
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'net_worth' => $schema->object([
                'total' => $schema->string(),
                'accounts' => $schema->string()->nullable(),
                'retirement' => $schema->string(),
                'assets' => $schema->string()->nullable()->description('A home, a car and other things owned, at the value the user entered. Null when the user keeps property out of net worth.'),
                'debts' => $schema->string(),
            ])->nullable()->description('Null when the user has no accounts, retirement savings, assets or debts entered.'),
            'budget' => $schema->object([
                'year' => $schema->integer(),
                'months_elapsed' => $schema->integer(),
                'expense_actual' => $schema->string(),
                'expense_expected' => $schema->string(),
                'income_actual' => $schema->string(),
                'income_expected' => $schema->string(),
                'top_over_budget' => $schema->array()->items($schema->object([
                    'category_id' => $schema->integer(),
                    'name' => $schema->string(),
                    'actual' => $schema->string(),
                    'expected' => $schema->string(),
                ])),
            ])->nullable()->description('Null when the user has no budget for the current year.'),
            'savings_goals' => $schema->array()->items($schema->object([
                'id' => $schema->integer(),
                'name' => $schema->string(),
                'target' => $schema->string(),
                'saved' => $schema->string(),
                'target_date' => $schema->string()->nullable(),
                'status' => $schema->string(),
                'status_label' => $schema->string(),
            ]))->required(),
        ];
    }
}
