<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\DebtFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * "Can I afford $X a month?" — PaymentCapacityService's tiers for the whole
 * portfolio, the same figures that band the debt Overview's payment axis and
 * the offer analyzer, and optionally which tier pays for one monthly amount.
 */
class PaymentCapacityTool extends ReadTool
{
    public const SCOPE = 'read:debts';

    protected string $name = 'payment_capacity';

    protected string $title = 'What could pay toward debt each month';

    protected string $description = <<<'MARKDOWN'
        Returns how much the user could put toward their debts each month, read from
        their budget and savings goals: the minimums already owed, the headroom in
        the budget's debt lines, income the budget assigns to nothing, and the savings
        split into what is past every goal's target and what a goal still counts on.
        `missing` names any figure the budget cannot supply, and why. With
        `monthly_amount`, `at` says which of those pools pays that amount (kept up
        until the debts clear) and how long savings would last if it draws on them;
        its `funding` is null when there is no budget to judge against. Null when the
        user has no open debts.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $input = $request->validate(['monthly_amount' => ['nullable', 'numeric', 'min:0', 'max:999999']]);
        $amount = isset($input['monthly_amount']) ? (float) $input['monthly_amount'] : null;

        return ['payment_capacity' => app(DebtFigures::class)->capacity($amount)];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'monthly_amount' => $schema->number()->description('A total monthly debt payment to place in a tier.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'payment_capacity' => $schema->object([
                'capacity' => $schema->object(DebtFigures::capacitySchema($schema)),
                'at' => $schema->object([
                    'monthly_amount' => $schema->string()->description('Raised to the minimums if lower.'),
                    'pays_off' => $schema->boolean(),
                    'funding' => $schema->object(DebtFigures::fundingSchema($schema))->nullable(),
                ])->nullable(),
            ])->nullable(),
        ];
    }
}
