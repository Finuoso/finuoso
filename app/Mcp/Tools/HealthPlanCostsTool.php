<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\InsuranceFigures;
use App\Modules\HealthInsuranceModule;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class HealthPlanCostsTool extends ReadTool
{
    public const SCOPE = 'read:insurance';

    public const MODULE = HealthInsuranceModule::KEY;

    protected string $name = 'health_plan_costs';

    protected string $title = 'Health plan costs';

    protected string $description = <<<'MARKDOWN'
        Returns Finuoso's comparison of health plans for one plan year: for each plan,
        or mix of plans across the household, the net cost for the year as Finuoso works
        it out (premiums and care, after any HSA, FSA or HRA and the tax they save) and
        the out-of-pocket care cost
        at low, medium and high use of the care the user expects, and in the worst case,
        with the cheapest marked in each; plus Finuoso's one-sentence verdict. A
        comparison is asked for by name; without one, the newest. `costs` is null when
        the user has no comparison.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate(['comparison' => ['sometimes', 'nullable', 'string', 'max:255']]);

        return ['costs' => app(InsuranceFigures::class)->healthCosts($input['comparison'] ?? null)];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['comparison' => $schema->string()->description('The comparison\'s name.')];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        $level = fn () => $schema->object([
            'net_cost' => $schema->string(),
            'out_of_pocket' => $schema->string(),
            'cheapest' => $schema->boolean(),
        ]);

        return [
            'costs' => $schema->object([
                'comparison' => $schema->string(),
                'plan_year' => $schema->integer(),
                'people' => $schema->integer(),
                'federal_rate_pct' => $schema->string()->nullable()->description('Marginal federal income tax rate, %. Null when the user has not said.'),
                'state_rate_pct' => $schema->string()->nullable()->description('Marginal state income tax rate, %. Null when the user has not said.'),
                'tax_rates_set' => $schema->boolean()->description('False while either rate is unanswered, when the costs count no income-tax saving on pre-tax premiums, HSA or FSA.'),
                'verdict' => $schema->string()->nullable(),
                'choices' => $schema->array()->items($schema->object([
                    'name' => $schema->string(),
                    'valid' => $schema->boolean(),
                    'low' => $level(),
                    'medium' => $level(),
                    'high' => $level(),
                    'worst' => $level(),
                    'warnings' => $schema->array()->items($schema->string()),
                ])),
            ])->nullable(),
        ];
    }
}
