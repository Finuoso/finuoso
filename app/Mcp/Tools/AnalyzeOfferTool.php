<?php

namespace App\Mcp\Tools;

use App\Enums\OfferKind;
use App\Mcp\Figures\OfferFigures;
use App\Services\OfferAnalyzer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

/**
 * The offer analyzer (/debt-advisor/transfer-analyzer) for a balance transfer
 * or consolidation loan the user describes, against debts named rather than
 * ticked. The rules are TransferAnalyzerController::validated()'s, less the
 * page-only `payment` slider; OfferFigures holds the rest.
 */
class AnalyzeOfferTool extends ReadTool
{
    public const SCOPE = 'read:debts';

    protected string $name = 'analyze_offer';

    protected string $title = 'Analyze a balance transfer or consolidation loan';

    protected string $description = <<<'MARKDOWN'
        Calculates whether a balance-transfer offer or a consolidation loan would cost
        the user less than keeping the named debts where they are, as Finuoso's offer
        analyzer does. Returns the fee, both courses at today's payment and at the
        payment the offer asks for (total cost, months, debt-free date), Finuoso's
        verdict sentence, which budget pool would fund the offer's payment, the
        lowest-cost course at the highest payment the user's income covers (null with
        no budget, and never a payment drawn from savings), and the same offer against
        each debt not named. Only the named debts are projected. A balance transfer
        needs `promo_months` and `promo_apr_pct`; a loan needs `term_months`;
        `goto_apr_pct` is the rate after the promotion, or the loan's own rate. With a
        `credit_limit` (balance transfer only), only what fits under the limit with its
        fee moves, highest rate first, and `left_behind` lists what stays on each debt.
        Nothing is saved in Finuoso.
    MARKDOWN;

    public function answer(Request $request): array
    {
        $isLoan = $request->get('offer_kind') === OfferKind::ConsolidationLoan->value;

        $input = $request->validate([
            'debts' => ['required', 'array', 'min:1', 'max:'.OfferAnalyzer::MAX_SOURCES],
            'debts.*.name' => ['required', 'string', 'max:255'],
            'debts.*.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'offer_kind' => ['required', Rule::enum(OfferKind::class)],
            'lump_sum' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'fee_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'fee_min' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'fee_max' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'promo_months' => [$isLoan ? 'nullable' : 'required', 'integer', 'min:1', 'max:60'],
            'promo_apr_pct' => [$isLoan ? 'nullable' : 'required', 'numeric', 'min:0', 'max:100'],
            'term_months' => [$isLoan ? 'required' : 'nullable', 'integer', 'min:1', 'max:480'],
            'goto_apr_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'deferred_interest' => ['nullable', 'boolean'],
            'credit_limit' => [$isLoan ? 'exclude' : 'nullable', 'numeric', 'gt:0', 'max:99999999'],
        ]);

        // Absent and null mean the same to the analyzer, which fills defaults.
        return ['analysis' => app(OfferFigures::class)->analyze(array_filter($input, fn ($v) => $v !== null))];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'debts' => $schema->array()->required()->items($schema->object([
                'name' => $schema->string()->required(),
                'amount' => $schema->number()->description('How much of this balance moves; omitted, all of it.'),
            ]))->description('The debts the offer would move, by name, up to '.OfferAnalyzer::MAX_SOURCES.'.'),
            'offer_kind' => $schema->string()->enum(array_column(OfferKind::cases(), 'value'))->required(),
            'fee_pct' => $schema->number()->required()->description('Transfer or origination fee, percent of what moves.'),
            'fee_min' => $schema->number()->description('Smallest fee charged, in dollars.'),
            'fee_max' => $schema->number()->description('Largest fee charged, in dollars.'),
            'promo_months' => $schema->integer()->description('Balance transfer: months the promotional rate lasts.'),
            'promo_apr_pct' => $schema->number()->description('Balance transfer: the promotional rate.'),
            'term_months' => $schema->integer()->description('Consolidation loan: its term.'),
            'goto_apr_pct' => $schema->number()->required()->description('The rate after the promotion, or the loan\'s rate.'),
            'deferred_interest' => $schema->boolean()->description('Interest is charged back to the start if the promotion ends with a balance.'),
            'lump_sum' => $schema->number()->description('Cash paid toward the named debts first, on both courses.'),
            'credit_limit' => $schema->number()->description('Balance transfer: the new card\'s credit limit, which the moved balance plus the fee must fit under.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['analysis' => $schema->object(OfferFigures::schema($schema))];
    }
}
