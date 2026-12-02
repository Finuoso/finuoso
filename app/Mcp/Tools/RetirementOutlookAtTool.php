<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\RetirementFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * The retirement what-if: the outlook at a contribution or spend the user is
 * considering, beside the current one. Computed on unsaved copies
 * (RetirementFigures::whatIf()), so asking changes nothing in Finuoso.
 */
class RetirementOutlookAtTool extends ReadTool
{
    public const SCOPE = 'read:retirement';

    protected string $name = 'retirement_outlook_at';

    protected string $title = 'Retirement outlook at different figures';

    protected string $description = <<<'MARKDOWN'
        Projects the user's retirement outlook as if they contributed a different total
        each month, or planned to spend a different amount each month in retirement, or
        both, and returns it beside the current outlook in the same fields as
        `retirement_outlook`. A contribution is split across the retirement accounts in
        proportion to what each receives today. Nothing is saved in Finuoso. `current`
        and `what_if` are null when the user has not set up retirement.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate([
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:999999', 'required_without:retirement_spend_monthly'],
            'retirement_spend_monthly' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ]);

        $result = app(RetirementFigures::class)->whatIf(
            isset($input['monthly_contribution']) ? (float) $input['monthly_contribution'] : null,
            isset($input['retirement_spend_monthly']) ? (float) $input['retirement_spend_monthly'] : null,
        );

        return $result ?? ['current' => null, 'what_if' => null];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'monthly_contribution' => $schema->number()->description('What the user contributes each month across every retirement account, before any employer match, which is added as it stands.'),
            'retirement_spend_monthly' => $schema->number()->description('Monthly spending in retirement, in the same terms as the user\'s own figure.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'current' => $schema->object(RetirementFigures::schema($schema))->nullable(),
            'what_if' => $schema->object(RetirementFigures::schema($schema))->nullable(),
        ];
    }
}
