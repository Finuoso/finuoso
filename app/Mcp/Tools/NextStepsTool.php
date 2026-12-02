<?php

namespace App\Mcp\Tools;

use App\Support\NextSteps;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * The suggestions Finuoso's guidance rules are showing the user, as the phone
 * reads them (App\Support\NextSteps, one field list for both).
 */
class NextStepsTool extends ReadTool
{
    public const SCOPE = 'read:guidance';

    protected string $name = 'next_steps';

    protected string $title = 'Suggested next steps';

    protected string $description = <<<'MARKDOWN'
        Returns the suggestions Finuoso is currently showing the user: each with a
        title, a sentence, a severity and the address of the Finuoso page where it is
        acted on. `enabled` is false when the user has turned suggestions off, in which
        case the list is empty.
    MARKDOWN;

    public function answer(Request $request): array
    {
        return app(NextSteps::class)->data($request->user());
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'enabled' => $schema->boolean()->required(),
            'nudges' => $schema->array()->items($schema->object([
                'key' => $schema->string(),
                'title' => $schema->string(),
                'body' => $schema->string(),
                'severity' => $schema->string(),
                'cta_label' => $schema->string()->nullable(),
                'cta_url' => $schema->string()->nullable(),
                'dismissible' => $schema->boolean(),
            ]))->required(),
        ];
    }
}
