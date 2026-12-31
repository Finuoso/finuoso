<?php

namespace App\Mcp\Tools;

use App\Support\GlanceSnapshot;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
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
        retirement and debt totals), this budget year so far, and each open savings goal
        with its target, amount saved, target date and status. The budget year is
        measured three ways. The calendar fields (months_elapsed, expense_expected,
        income_expected, top_over_budget) prorate the budget over every calendar month
        so far, tracked or not. The tracked fields (months_tracked,
        expense_expected_tracked, income_expected_tracked, top_over_budget_tracked,
        expense_percent_tracked, expense_tone_tracked) prorate it over only the months
        that hold tracking, and untracked_months lists the earlier months they leave
        out. The by-month fields (expense_expected_by_month, income_expected_by_month,
        top_over_budget_by_month, expense_percent_by_month, expense_tone_by_month) take
        those tracked months at their own budgets, with bills in the months they fall
        due, as Finuoso's dashboard does: prefer them. An untracked month counts as nothing spent in the
        calendar fields and is left out of the tracked ones. Actuals are the same for
        all three. Amounts are decimal strings in the user's currency. A section is null when
        the user has not set that feature up.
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
                'months_elapsed' => $schema->integer()->description('Calendar year so far: months of the year begun, tracked or not.'),
                'expense_actual' => $schema->string()->description('Spending tracked this year so far.'),
                'expense_expected' => $schema->string()->description('Calendar year so far: the spending budget for months_elapsed months.'),
                'income_actual' => $schema->string()->description('Income tracked this year so far.'),
                'income_expected' => $schema->string()->description('Calendar year so far: the income budget for months_elapsed months.'),
                'top_over_budget' => $schema->array()->items($this->overBudgetRow($schema))
                    ->description('Calendar year so far: up to three spending categories furthest over their budget for months_elapsed months.'),
                'months_tracked' => $schema->integer()->description('Tracked months: how many months of the year hold tracking.'),
                'untracked_months' => $schema->array()->items($schema->integer())
                    ->description('Months (1-12) before the current one with nothing tracked, left out of the tracked figures.'),
                'expense_expected_tracked' => $schema->string()->description('Tracked months: the spending budget for months_tracked months.'),
                'income_expected_tracked' => $schema->string()->description('Tracked months: the income budget for months_tracked months.'),
                'top_over_budget_tracked' => $schema->array()->items($this->overBudgetRow($schema))
                    ->description('Tracked months: up to three spending categories furthest over their budget for months_tracked months.'),
                'expense_percent_tracked' => $schema->integer()->description('Tracked months: expense_actual as a whole percentage of expense_expected_tracked. Over 100 when over budget, below 0 for a net credit, 0 when nothing is budgeted.'),
                'expense_tone_tracked' => $schema->string()->description('Tracked months: good up to 100 percent, warning up to 110, danger past that.'),
                'expense_expected_by_month' => $schema->string()->description('By month: the spending budget of the tracked months themselves.'),
                'income_expected_by_month' => $schema->string()->description('By month: the income budget of the tracked months themselves.'),
                'top_over_budget_by_month' => $schema->array()->items($this->overBudgetRow($schema))
                    ->description('By month: up to three spending categories furthest over the budget of the tracked months.'),
                'expense_percent_by_month' => $schema->integer()->description('By month: expense_actual as a whole percentage of expense_expected_by_month.'),
                'expense_tone_by_month' => $schema->string()->description('By month: good up to 100 percent, warning up to 110, danger past that.'),
            ])->nullable()->description('Null when the user has no budget for the current year.'),
            'savings_goals' => $schema->array()->items($schema->object([
                'id' => $schema->integer(),
                'name' => $schema->string(),
                'target' => $schema->string(),
                'saved' => $schema->string(),
                'remaining' => $schema->string()->description('What is still needed to reach the target; 0.00 once funded.'),
                'percent' => $schema->integer()->description('saved as a whole percentage of target. Over 100 when past the target.'),
                'target_date' => $schema->string()->nullable(),
                'status' => $schema->string()->description('fully_funded, on_track or behind for a goal with a date; fully_funded or not_fully_funded for an ongoing one, which has no date to be behind.'),
                'status_label' => $schema->string(),
            ]))->required(),
        ];
    }

    private function overBudgetRow(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'category_id' => $schema->integer(),
            'name' => $schema->string(),
            'actual' => $schema->string(),
            'expected' => $schema->string(),
        ]);
    }
}
