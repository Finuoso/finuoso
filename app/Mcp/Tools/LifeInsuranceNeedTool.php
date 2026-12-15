<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\InsuranceFigures;
use App\Modules\LifeInsuranceModule;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class LifeInsuranceNeedTool extends ReadTool
{
    public const SCOPE = 'read:insurance';

    public const MODULE = LifeInsuranceModule::KEY;

    protected string $name = 'life_insurance_need';

    protected string $title = 'Life insurance need';

    protected string $description = <<<'MARKDOWN'
        Returns Finuoso's life-insurance needs analysis for one scenario: for each year,
        what the household would need if the insured person died that year, the cover
        the active plan of policies provides, and the gap between them; plus this year's
        need by kind, the peak need and gap and their years, the years cover falls
        short, and the annual premiums. A need is today's value of what the payout must
        cover: every recurring cost and income from the death year on is discounted at
        payout_return_pct, the return the payout earns while it is drawn on; one-time
        costs, debts and assets are not. need_in_future_dollars is the same need with
        nothing discounted. A scenario is asked for by name; without one, the first by
        name. `need` is null when the user has no scenario.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate(['scenario' => ['sometimes', 'nullable', 'string', 'max:255']]);

        return ['need' => app(InsuranceFigures::class)->lifeNeed($input['scenario'] ?? null)];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['scenario' => $schema->string()->description('The scenario\'s name.')];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        $year = $schema->integer()->nullable();

        return [
            'need' => $schema->object([
                'scenario' => $schema->string(),
                'insured' => $schema->string()->nullable(),
                'active_plan' => $schema->string()->nullable(),
                'current_year' => $schema->integer(),
                'need' => $schema->string()->description('Today\'s value: recurring years discounted at payout_return_pct.'),
                'need_in_future_dollars' => $schema->string()->description('The same need with the recurring years undiscounted.'),
                'payout_return_pct' => $schema->string()->description('The return on the payout the need is discounted at, % a year.'),
                'coverage' => $schema->string(),
                'gap' => $schema->string(),
                'peak_need' => $schema->string(),
                'peak_need_year' => $year,
                'self_insured_from' => $year,
                'first_gap_year' => $year,
                'last_gap_year' => $year,
                'peak_gap' => $schema->string(),
                'peak_gap_year' => $year,
                'annual_premiums' => $schema->string(),
                'need_this_year_by_kind' => $schema->array()->items($schema->object([
                    'kind' => $schema->string(),
                    'amount' => $schema->string(),
                    'subtracted' => $schema->boolean(),
                ])),
                'by_year' => $schema->array()->items($schema->object([
                    'year' => $schema->integer(),
                    'need' => $schema->string(),
                    'need_in_future_dollars' => $schema->string(),
                    'coverage' => $schema->string(),
                    'gap' => $schema->string(),
                ])),
            ])->nullable(),
        ];
    }
}
