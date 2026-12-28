<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\SavingsGoals;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class SavingsGoalsTool extends ReadTool
{
    public const SCOPE = 'read:goals';

    protected string $name = 'savings_goals';

    protected string $title = 'Savings goals';

    protected string $description = <<<'MARKDOWN'
        Returns the user's open savings goals as Finuoso tracks them: target, amount
        saved, progress against where a dated goal should be by now, status, the monthly
        amount still needed to reach a dated goal on time, any amount saved past the
        target, the ledger accounts a goal reads its balance from, what a target was
        worked out from when it was not typed, and, for a goal that names the budget line
        paying into it, that line's monthly budget against what the goals on it need.
        With `include_finished`, also lists finished goals and what was spent from each.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate(['include_finished' => ['sometimes', 'boolean']]);

        return app(SavingsGoals::class)->data((bool) ($input['include_finished'] ?? false));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_finished' => $schema->boolean()->description('Also list finished goals. Defaults to false.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'goals' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'target' => $schema->string(),
                'saved' => $schema->string(),
                'progress_pct' => $schema->number(),
                'expected_progress_pct' => $schema->number()->nullable()->description('Null for an ongoing goal, which has no date.'),
                'status' => $schema->string()->description('fully_funded, on_track or behind for a goal with a date; fully_funded or not_fully_funded for an ongoing one, which has no date to be behind.'),
                'status_label' => $schema->string(),
                'started_on' => $schema->string()->nullable(),
                'target_date' => $schema->string()->nullable(),
                'ongoing' => $schema->boolean(),
                'past_target' => $schema->string(),
                'monthly_needed' => $schema->string()->nullable(),
                'months_left' => $schema->integer()->nullable(),
                'linked_accounts' => $schema->array()->items($schema->string()),
                'target_worked_out_from' => $schema->string()->nullable(),
                'funding' => $schema->object([
                    'budget_line' => $schema->string(),
                    'year' => $schema->integer(),
                    'budgeted_monthly' => $schema->string()->description('This year\'s budget for the line, spread over twelve months.'),
                    'needed_monthly' => $schema->string()->nullable()->description('What every goal on the line with a monthly figure needs together; null when this goal has none.'),
                    'shortfall_monthly' => $schema->string()->nullable(),
                    'short' => $schema->boolean()->description('True when the line falls a dollar or more short; a floor when also_funds_without_a_monthly_figure is not empty.'),
                    'shared_with' => $schema->array()->items($schema->string())->description('Other goals the line pays into, counted in needed_monthly.'),
                    'also_funds_without_a_monthly_figure' => $schema->array()->items($schema->string())->description('Goals on the line with no monthly figure (ongoing or funded), not counted.'),
                    'summary' => $schema->string()->description('The sentence the savings page prints.'),
                ])->nullable()->description('Null when the goal names no budget line.'),
            ]))->required(),
            'finished' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'target' => $schema->string(),
                'finished_on' => $schema->string(),
                'spent' => $schema->string()->nullable(),
                'left_over' => $schema->string(),
            ]))->required(),
        ];
    }
}
