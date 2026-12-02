<?php

namespace App\Mcp\Tools;

use App\Mcp\Figures\DebtFigures;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class DebtOverviewTool extends ReadTool
{
    public const SCOPE = 'read:debts';

    protected string $name = 'debt_overview';

    protected string $title = 'Debts and payoff';

    protected string $description = <<<'MARKDOWN'
        Returns the user's open debts (balance, rate, any promotional rate and when it
        ends, minimum payment) and Finuoso's projection of their current course: the
        monthly amount going to debt, the minimum it can be, whether and when the debts
        are paid off, total interest and cost, and the order they clear in, highest
        rate first. Also how much interest and time paying highest-rate-first saves over
        smallest-balance-first. `overview` is null when the user has no open debts.
    MARKDOWN;

    public function answer(Request $request): array
    {
        return ['overview' => app(DebtFigures::class)->overview()];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'overview' => $schema->object([
                'debts' => $schema->array()->items($schema->object([
                    'name' => $schema->string(),
                    'balance' => $schema->string(),
                    'apr_pct' => $schema->number(),
                    'current_apr_pct' => $schema->number(),
                    'promo_ends_on' => $schema->string()->nullable(),
                    'minimum_payment' => $schema->string(),
                    'pay_by_date' => $schema->string()->nullable(),
                ])),
                'course' => $schema->object(DebtFigures::courseSchema($schema)),
                'avalanche_vs_snowball' => $schema->object([
                    'interest_saved_by_avalanche' => $schema->string()->nullable(),
                    'months_saved_by_avalanche' => $schema->integer()->nullable(),
                ]),
            ])->nullable(),
        ];
    }
}
