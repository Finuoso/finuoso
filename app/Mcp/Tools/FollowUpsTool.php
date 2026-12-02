<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\FollowUps;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * The open follow-ups (App\Mcp\Figures\FollowUps), under `read:guidance`
 * because they are the other half of "what is left to do".
 */
class FollowUpsTool extends ReadTool
{
    public const SCOPE = 'read:guidance';

    protected string $name = 'follow_ups';

    protected string $title = 'Follow-ups';

    protected string $description = <<<'MARKDOWN'
        Returns the follow-ups the user has not ticked off yet: tasks outside Finuoso
        (call a card issuer, change a payroll deduction) left by applying a debt plan or
        a retirement strategy, or by closing out a debt. Grouped by what produced them,
        with the date it was applied, and the number already done.
    MARKDOWN;

    public function answer(Request $request): array
    {
        return app(FollowUps::class)->data();
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'batches' => $schema->array()->items($schema->object([
                'source' => $schema->string()->description('debt-plan, retirement-strategy or closeout'),
                'source_name' => $schema->string(),
                'date' => $schema->string(),
                'verb' => $schema->string(),
                'items' => $schema->array()->items($schema->object([
                    'title' => $schema->string(),
                    'detail' => $schema->string()->nullable(),
                    'who_with' => $schema->string(),
                    'due_on' => $schema->string()->nullable(),
                ])),
            ]))->required(),
            'done_count' => $schema->integer()->required(),
        ];
    }
}
