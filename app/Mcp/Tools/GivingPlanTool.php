<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\GivingFigures;
use App\Modules\GivingModule;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class GivingPlanTool extends ReadTool
{
    public const SCOPE = 'read:giving';

    public const MODULE = GivingModule::KEY;

    protected string $name = 'giving_plan';

    protected string $title = 'Giving plan';

    protected string $description = <<<'MARKDOWN'
        Returns the user's giving plan for a year: the amount planned, the budget line
        it is reconciled against, how much is allocated to causes and how much is left
        unallocated or over the plan, and each cause with its amount for the year and,
        where it is set as one, its percentage of the plan.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:'.YearParam::max()],
        ]);

        return app(GivingFigures::class)->year((int) ($input['year'] ?? UserClock::today()->year));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['year' => $schema->integer()->description('Defaults to the current year.')];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->required(),
            'has_plan' => $schema->boolean()->required(),
            'plan' => $schema->string()->nullable(),
            'budget_line' => $schema->string()->nullable(),
            'allocated' => $schema->string(),
            'unallocated' => $schema->string(),
            'over_plan_by' => $schema->string(),
            'percent_of_plan' => $schema->integer()->nullable(),
            'state' => $schema->string()->description('no-plan, empty, under, full or over'),
            'causes' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'kind' => $schema->string(),
                'year_amount' => $schema->string()->nullable(),
                'share_of_plan_pct' => $schema->number()->nullable(),
            ]))->required(),
        ];
    }
}
