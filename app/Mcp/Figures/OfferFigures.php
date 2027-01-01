<?php

namespace App\Mcp\Figures;

use App\Enums\OfferKind;
use App\Mcp\Tools\ToolRefusal;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\OfferAnalyzer;
use App\Services\PaymentCapacityService;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\UnknownName;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The offer analyzer's answer for an assistant: OfferAnalyzer::analyze() run
 * exactly as TransferAnalyzerController runs it — every open debt informs the
 * capacity, only the named ones set the floor — and restated.
 *
 * **The whole sweep still runs.** The best affordable move is read off the
 * sampled curve, so dropping the curve from the answer does not drop its cost;
 * a cheaper sweep would be a second engine whose best move could disagree with
 * the page's. What leaves is the chart: points, series and bands.
 *
 * **So it is throttled like the page.** One call costs what one load of
 * /debt-advisor/transfer-analyzer costs, which the web holds to
 * `expensive_page_per_minute` while an assistant's token allows
 * `api.requests_per_minute`. The same ceiling applies here, per user, and a
 * refusal is a tool error rather than a 429: an assistant retrying a tool is
 * not the burst the strike recorder exists to notice.
 */
class OfferFigures
{
    public function __construct(
        private OfferAnalyzer $analyzer,
        private PaymentCapacityService $capacities,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated: `debts` as [{name, amount?}] plus the offer's terms
     * @return array<string, mixed>
     */
    public function analyze(array $input): array
    {
        $this->throttle();

        $debts = DebtAccount::forUser()->open()->with('category')->orderByDesc('apr_pct')->get();

        if ($debts->isEmpty()) {
            throw new ToolRefusal('The user has no open debts to move.');
        }

        $sources = $this->sources($debts, $input['debts']);
        $ids = array_column($sources, 'debt_id');
        $selected = $debts->filter(fn (DebtAccount $d) => in_array($d->id, $ids, true))->values();

        $terms = ['sources' => $sources] + $input + [
            'name' => null, 'lump_sum' => 0, 'fee_min' => null, 'fee_max' => null,
            'promo_months' => 1, 'promo_apr_pct' => 0, 'term_months' => null,
            'deferred_interest' => false, 'payment' => null, 'credit_limit' => null,
        ];
        unset($terms['debts']);
        $terms['high_interest_apr'] = DebtPlanSetting::highInterestRate();

        // TransferAnalyzerController::checkAgainstTheDebts(), the half that
        // applies without a payment field.
        $balance = round((float) $selected->sum(fn (DebtAccount $d) => (float) $d->balance), 2);
        if ((float) $terms['lump_sum'] >= $balance) {
            throw new ToolRefusal('A lump sum of '.Money::plain($terms['lump_sum']).' would clear the named balances ('
                .Money::plain($balance).') outright, leaving no offer to compare.');
        }

        // The page's refusal of a limit the fee alone fills, for its reason:
        // nothing would move, so there is no offer to compare.
        if ($terms['credit_limit'] !== null && $this->analyzer->roomUnder((float) $terms['credit_limit'], $terms) <= 0) {
            throw new ToolRefusal('A credit limit of '.Money::plain($terms['credit_limit'])
                .' would not even cover the fee, so nothing could move.');
        }

        $a = $this->analyzer->analyze($selected, $terms, $this->capacities->for($debts, $selected));
        $kind = $a['kind'];
        $money = fn ($value) => $value === null ? null : Money::plain($value);
        $cell = fn (array $c) => [
            'total_cost' => $money($c['total_cost']),
            'months' => $c['never_pays_off'] ? null : (int) $c['months'],
            'debt_free' => $c['never_pays_off'] ? null : $c['debt_free_date'],
            'fees' => Money::plain($c['fees']),
            'deferred_interest_at_risk' => Money::plain($c['deferred_at_risk']),
        ];
        $best = $a['best_move'];

        return [
            'offer' => $kind->label(),
            'debts' => array_map(fn (array $s) => [
                'name' => $s['debt']->name,
                'balance' => Money::plain($s['debt']->balance),
                'apr_pct' => (float) $s['debt']->apr_pct,
                'lump_sum_applied' => Money::plain($s['lump']),
                'moved' => Money::plain($s['moved']),
            ], $a['sources']),
            'moved' => Money::plain($a['moved']),
            'credit_limit' => $money($a['credit_limit']),
            // What the card's limit kept off it, per debt; empty without a limit
            // or when everything fits. The page's "stays behind" sentence.
            'left_behind' => array_map(fn (array $row) => [
                'name' => $row['name'],
                'apr_pct' => $row['apr_pct'],
                'amount' => Money::plain($row['amount']),
            ], $a['left_behind']),
            'fee' => Money::plain($a['fee']),
            'fee_in_months_of_interest' => $a['fee_in_months'] === null ? null : round($a['fee_in_months'], 1),
            'current_payment' => Money::plain($a['current_payment']),
            'offer_payment' => Money::plain($a['higher_payment']),
            // Added after the tool shipped, with the cells below it: what the
            // offer takes a month when today's payment is not enough. The
            // verdict and the per-debt rows compare both courses at it.
            'offer_minimum_payment' => $a['needs_more'] ? Money::plain($a['least_payment']) : null,
            'at_offer_minimum' => $a['needs_more'] ? [
                'stay' => $cell($a['stay_least']),
                'take_offer' => $cell($a['transfer_least']),
            ] : null,
            'verdict' => ['tone' => $a['verdict']->tone, 'headline' => $a['verdict']->headline, 'detail' => $a['verdict']->detail],
            'stay' => ['at_current_payment' => $cell($a['stay_now']), 'at_offer_payment' => $cell($a['stay_more'])],
            'take_offer' => ['at_current_payment' => $a['transfer_now'] === null
                // Not payable at today's payment, so there is no such course to cost.
                ? ['total_cost' => null, 'months' => null, 'debt_free' => null, 'fees' => Money::plain($a['fee']), 'deferred_interest_at_risk' => '0.00']
                : $cell($a['transfer_now']), 'at_offer_payment' => $cell($a['transfer_more'])],
            'offer_payment_funding' => $a['affordability']->blind ? null : [
                'tier' => $a['affordability']->tier->value,
                'tier_label' => $a['affordability']->tier->label(),
                'paid_from_income' => $a['affordability']->tier->funded(),
            ],
            'best_funded_move' => $best === null ? null : [
                'course' => $best['course'] === 'stay' ? 'stay' : 'take_offer',
                'payment' => Money::plain($best['payment']),
                'total_cost' => Money::plain($best['total_cost']),
                'months' => $best['months'],
                'debt_free' => $best['debt_free_date'],
                'saved_vs_same_payment' => $money($best['saved_vs_same_payment']),
                'saved_vs_today' => $money($best['saved_vs_today']),
                'courses_swap_at' => $money($best['crossover_payment']),
            ],
            'against_each_other_debt' => array_map(fn (array $row) => [
                'name' => $row['name'],
                'balance' => Money::plain($row['balance']),
                'apr_pct' => $row['apr_pct'],
                'moved' => Money::plain($row['moved']),
                'fee' => Money::plain($row['fee']),
                'stay_cost' => $money($row['stay_cost']),
                'offer_cost' => $money($row['offer_cost']),
                'saving' => $money($row['saving']),
                'headline' => $row['headline'],
                'compared_at_payment' => Money::plain($row['least_payment']),
            ], $this->analyzer->againstEachDebt($debts, $selected, $terms)),
        ];
    }

    /**
     * Names to the `sources` rows the analyzer takes.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  list<array{name: string, amount?: float|null}>  $named
     * @return list<array{debt_id: int, amount: float|null}>
     */
    private function sources(Collection $debts, array $named): array
    {
        $sources = [];

        foreach ($named as $row) {
            $debt = $debts->first(fn (DebtAccount $d) => mb_strtolower($d->name) === mb_strtolower($row['name']))
                ?? throw new UnknownName('debt', $row['name'], $debts->pluck('name')->all());

            if (isset($sources[$debt->id])) {
                throw new ToolRefusal("The debt \"{$debt->name}\" is named more than once.");
            }

            $sources[$debt->id] = [
                'debt_id' => $debt->id,
                'amount' => isset($row['amount']) ? (float) $row['amount'] : null,
            ];
        }

        return array_values($sources);
    }

    private function throttle(): void
    {
        $key = 'mcp-offer:'.CurrentUser::id();
        $limit = (int) config('finuoso.limits.expensive_page_per_minute');

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new ToolRefusal('This analysis is limited to '.$limit.' a minute; it can run again in '
                .RateLimiter::availableIn($key).' seconds.');
        }

        RateLimiter::hit($key, 60);
    }

    /** @return array<string, mixed> */
    public static function schema(JsonSchema $schema): array
    {
        $cell = fn () => $schema->object([
            'total_cost' => $schema->string()->nullable()->description('Interest plus fees; null when it never pays off, or when the offer cannot be paid this little (offer_minimum_payment is then set).'),
            'months' => $schema->integer()->nullable(),
            'debt_free' => $schema->string()->nullable(),
            'fees' => $schema->string(),
            'deferred_interest_at_risk' => $schema->string(),
        ]);
        $pair = fn () => $schema->object([
            'at_current_payment' => $cell(),
            'at_offer_payment' => $cell(),
        ]);

        return [
            'offer' => $schema->string()->enum(array_map(fn (OfferKind $k) => $k->label(), OfferKind::cases())),
            'debts' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'balance' => $schema->string(),
                'apr_pct' => $schema->number(),
                'lump_sum_applied' => $schema->string(),
                'moved' => $schema->string(),
            ])),
            'moved' => $schema->string(),
            'credit_limit' => $schema->string()->nullable(),
            'left_behind' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'apr_pct' => $schema->number(),
                'amount' => $schema->string(),
            ]))->description('What the credit limit kept on each debt; empty when everything moves.'),
            'fee' => $schema->string(),
            'fee_in_months_of_interest' => $schema->number()->nullable(),
            'current_payment' => $schema->string()->description('What the named debts cost each month today.'),
            'offer_payment' => $schema->string()->description('What clears the offer in its promotional window or loan term, or today\'s payment if higher.'),
            'offer_minimum_payment' => $schema->string()->nullable()->description('Set only when the offer needs more a month than current_payment: the least it takes. The verdict compares both courses at it.'),
            'at_offer_minimum' => $schema->object(['stay' => $cell(), 'take_offer' => $cell()])->nullable()->description('Both courses at offer_minimum_payment.'),
            'verdict' => $schema->object([
                'tone' => $schema->string(),
                'headline' => $schema->string(),
                'detail' => $schema->string(),
            ]),
            'stay' => $pair(),
            'take_offer' => $pair(),
            'offer_payment_funding' => $schema->object([
                'tier' => $schema->string(),
                'tier_label' => $schema->string(),
                'paid_from_income' => $schema->boolean(),
            ])->nullable(),
            'best_funded_move' => $schema->object([
                'course' => $schema->string()->enum(['stay', 'take_offer']),
                'payment' => $schema->string(),
                'total_cost' => $schema->string(),
                'months' => $schema->integer()->nullable(),
                'debt_free' => $schema->string()->nullable(),
                'saved_vs_same_payment' => $schema->string()->nullable()->description('What the course saves against staying put at this same payment. When course is take_offer, this is the offer\'s own saving; 0.00 when course is stay.'),
                'saved_vs_today' => $schema->string()->nullable()->description('What the course saves against staying put at current_payment. It includes the effect of paying more each month, so it is not the offer\'s own saving.'),
                'courses_swap_at' => $schema->string()->nullable(),
            ])->nullable(),
            'against_each_other_debt' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'balance' => $schema->string(),
                'apr_pct' => $schema->number(),
                'moved' => $schema->string()->description('Less than the balance when the credit limit caps it.'),
                'fee' => $schema->string(),
                'stay_cost' => $schema->string()->nullable(),
                'offer_cost' => $schema->string()->nullable(),
                'saving' => $schema->string()->nullable(),
                'headline' => $schema->string(),
                'compared_at_payment' => $schema->string()->description('The one payment stay_cost and offer_cost are both read at.'),
            ])),
        ];
    }
}
