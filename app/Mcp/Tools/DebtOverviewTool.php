<?php

namespace App\Mcp\Tools;

use App\Enums\PromoStatus;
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
        are paid off, total interest and cost, and the order they clear in. For each
        promotional rate, whether the balance is gone by the day it ends, by payment
        or from a savings goal. Also how much interest and time paying highest-rate-first saves over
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
                    'regular_payment_only' => $schema->boolean()->description('True for a loan the user pays on schedule and puts no extra toward.'),
                    'pay_by_date' => $schema->string()->nullable(),
                ])),
                'course' => $schema->object(DebtFigures::courseSchema($schema)),
                'high_interest_apr_pct' => $schema->number()->description('The rate the user calls high-interest: worth paying down ahead of saving past a starter cushion.'),
                'promotional_rates' => $schema->array()->items($schema->object([
                    'name' => $schema->string(),
                    'ends_on' => $schema->string(),
                    'interest_is_deferred' => $schema->boolean()->description('True when the interest is charged all at once on any balance left at the deadline.'),
                    'status' => $schema->string()->enum(array_column(PromoStatus::cases(), 'value')),
                    'savings_goal' => $schema->string()->nullable()->description('The goal the user set up to clear this debt, if any.'),
                    'left_at_deadline' => $schema->string(),
                    'charged_at_once' => $schema->string()->description('Deferred interest from today on; at least this much.'),
                    'payment_to_clear' => $schema->string()->description('Monthly payment on this debt that clears it in time.'),
                    'monthly_saving_to_clear' => $schema->string()->description('Or the monthly saving, beside its regular payment, that does.'),
                ])),
                'avalanche_vs_snowball' => $schema->object([
                    'interest_saved_by_avalanche' => $schema->string()->nullable(),
                    'months_saved_by_avalanche' => $schema->integer()->nullable(),
                ]),
            ])->nullable(),
        ];
    }
}
