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
        target, the ledger accounts a goal reads its balance from, and what a target was
        worked out from when it was not typed. With `include_finished`, also lists
        finished goals and what was spent from each.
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
                'status' => $schema->string(),
                'status_label' => $schema->string(),
                'started_on' => $schema->string()->nullable(),
                'target_date' => $schema->string()->nullable(),
                'ongoing' => $schema->boolean(),
                'past_target' => $schema->string(),
                'monthly_needed' => $schema->string()->nullable(),
                'months_left' => $schema->integer()->nullable(),
                'linked_accounts' => $schema->array()->items($schema->string()),
                'target_worked_out_from' => $schema->string()->nullable(),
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
