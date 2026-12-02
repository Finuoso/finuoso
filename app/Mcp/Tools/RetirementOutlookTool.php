<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\RetirementFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class RetirementOutlookTool extends ReadTool
{
    public const SCOPE = 'read:retirement';

    protected string $name = 'retirement_outlook';

    protected string $title = 'Retirement outlook';

    protected string $description = <<<'MARKDOWN'
        Returns Finuoso's projection of whether the user's retirement savings last, on
        their current contributions and stated retirement spending: the pot projected at
        retirement, the pot the drawdown needs, a health score and status, the monthly
        contribution that would close any gap, the monthly spend the pot can carry, and
        the year the money runs out if it does. Deterministic, at each account's expected
        return. `outlook` is null when the user has not set up retirement.
    MARKDOWN;

    public function answer(Request $request): array
    {
        return ['outlook' => app(RetirementFigures::class)->current()];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'outlook' => $schema->object(RetirementFigures::schema($schema))->nullable(),
        ];
    }
}
