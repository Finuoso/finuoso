<?php

namespace Tests\Unit;

use App\DebtPlanning\ActionRegistry;
use App\DebtPlanning\PlanContext;
use App\Enums\PayoffStrategy;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Actions that touch several debts, the money that overruns them, and the
 * narration that finally tells the truth about a plan holding more than one.
 */
class PlanActionMultiTargetTest extends TestCase
{
    private ActionRegistry $registry;

    private DebtPlanProjector $projector;

    private Carbon $today;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new ActionRegistry(app());
        $this->projector = new DebtPlanProjector(new DebtPayoffCalculator, $this->registry);
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function debt(array $attributes): DebtAccount
    {
        $id = $this->nextId++;

        return (new DebtAccount)->forceFill($attributes + [
            'id' => $id,
            'name' => 'Debt '.$id,
            'balance_target' => null,
            'promo_apr_pct' => null,
            'promo_ends_on' => null,
            'deferred_interest' => false,
        ]);
    }

    private function context(PayoffStrategy $strategy = PayoffStrategy::Avalanche): PlanContext
    {
        return new PlanContext($this->today, $strategy);
    }

    private function transferParams(array $overrides = []): array
    {
        return $overrides + [
            'fee_pct' => 3,
            'promo_months' => 12,
            'promo_apr_pct' => 0,
            'goto_apr_pct' => 19.99,
        ];
    }

    // --- balance transfer -------------------------------------------------

    public function test_several_sources_land_on_one_card_with_one_fee(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $store = $this->debt(['name' => 'Store', 'balance' => 2000, 'apr_pct' => 27, 'minimum_payment' => 60]);
        $debts = collect([$visa, $store]);

        $action = $this->registry->get('balance_transfer');
        $params = $this->transferParams([
            'sources' => [
                ['debt_id' => $visa->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
            'name' => 'Zero card',
        ]);

        // One fee over the combined $8,000 — charging 3% per source would be
        // the same number here, but a floor or a cap would not.
        $this->assertSame(240.0, $action->fee($debts, $params));

        $result = $action->apply($debts, $params, $this->context());
        $new = $result->firstWhere('name', 'Zero card');

        $this->assertCount(3, $result);
        $this->assertSame(8240.0, (float) $new->balance);
        $this->assertSame(0.0, (float) $visa->balance);
        $this->assertSame(0.0, (float) $store->balance);
        // And exactly one copy of the monthly payment, not one per source.
        $this->assertSame(210.0, (float) $new->minimum_payment);
    }

    public function test_the_fee_floor_and_cap_apply_once_to_the_whole_move(): void
    {
        $a = $this->debt(['balance' => 500, 'apr_pct' => 20, 'minimum_payment' => 25]);
        $b = $this->debt(['balance' => 500, 'apr_pct' => 20, 'minimum_payment' => 25]);

        $params = $this->transferParams([
            'sources' => [['debt_id' => $a->id, 'amount' => null], ['debt_id' => $b->id, 'amount' => null]],
            'fee_min' => 50,
        ]);

        // 3% of $1,000 is $30, so the floor bites — once, at $50, not twice.
        $this->assertSame(50.0, $this->registry->get('balance_transfer')->fee(collect([$a, $b]), $params));
    }

    public function test_the_old_scalar_spelling_still_works(): void
    {
        $visa = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $params = $this->transferParams(['from_debt_id' => $visa->id, 'amount' => 3000, 'minimum_payment' => 90]);

        $result = $this->registry->get('balance_transfer')->apply(collect([$visa]), $params, $this->context());

        $this->assertSame(3000.0, (float) $visa->balance);
        $this->assertSame(3090.0, (float) $result->last()->balance);
        $this->assertSame(90.0, (float) $result->last()->minimum_payment);
    }

    /** Moving part of a balance used to add a second copy of its payment. */
    public function test_a_partial_move_shares_the_payment_between_the_two_cards(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $store = $this->debt(['name' => 'Store', 'balance' => 2000, 'apr_pct' => 27, 'minimum_payment' => 60]);
        $params = $this->transferParams(['name' => 'Slate', 'sources' => [
            ['debt_id' => $visa->id, 'amount' => 4000],
            ['debt_id' => $store->id, 'amount' => null],
        ]]);
        $action = $this->registry->get('balance_transfer');

        $this->assertSame(
            'At least $50.00 a month stays on Visa and $160.00 goes to Slate. Together $210.00 a month, the same as today.',
            $action->payments(collect([$visa, $store]), $params, $this->context())?->sentence(),
        );
        $this->assertSame([], $action->notices(collect([$visa, $store]), $params, $this->context()));
        $this->assertSame(150.0, (float) $visa->minimum_payment, 'asking moves nothing');

        $result = $action->apply(collect([$visa, $store]), $params, $this->context());

        $this->assertSame(50.0, (float) $visa->minimum_payment);
        $this->assertSame(160.0, (float) $result->last()->minimum_payment, '$100 of Visa\'s and all of Store\'s');
    }

    /**
     * One rule for a blank payment, and none of them moves another: typing the
     * grayed figure used to put the old card back on its whole payment.
     *
     * @param  array<string, mixed>  $named
     */
    #[DataProvider('partialPayments')]
    public function test_a_named_payment_never_moves_the_other_card(array $named, ?float $stay, float $old, float $new, string $compared): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $params = $this->transferParams([
            'sources' => [['debt_id' => $visa->id, 'amount' => 3000, 'stay_payment' => $stay]],
        ] + $named);
        $action = $this->registry->get('balance_transfer');

        $this->assertStringEndsWith($compared, $action->payments(collect([$visa]), $params, $this->context())->sentence());

        $result = $action->apply(collect([$visa]), $params, $this->context());

        $this->assertSame($old, (float) $visa->minimum_payment);
        $this->assertSame($new, (float) $result->last()->minimum_payment);
    }

    public static function partialPayments(): array
    {
        return [
            'both blank' => [[], null, 75.0, 75.0, 'the same as today.'],
            'the grayed figure typed' => [['minimum_payment' => 75], null, 75.0, 75.0, 'the same as today.'],
            'more on the new card' => [['minimum_payment' => 90], null, 75.0, 90.0, '$15.00 more than today.'],
            'the old card kept whole' => [[], 150.0, 150.0, 75.0, '$75.00 more than today.'],
            'both typed' => [['minimum_payment' => 60], 40.0, 40.0, 60.0, '$50.00 less than today.'],
            'a requirement under the share' => [['minimum_rule' => 'fixed', 'minimum_fixed' => 25], null, 75.0, 75.0, 'the same as today.'],
            'a requirement over the share' => [['minimum_rule' => 'fixed', 'minimum_fixed' => 100], null, 75.0, 100.0, '$25.00 more than today.'],
        ];
    }

    /** The form promises the larger of the two, and a blank payment paid the smaller. */
    public function test_a_full_move_with_a_small_requirement_keeps_todays_payment(): void
    {
        $visa = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $params = $this->transferParams([
            // A payment left on a row that moves everything has no card to go to.
            'sources' => [['debt_id' => $visa->id, 'amount' => null, 'stay_payment' => 40]],
            'minimum_rule' => 'fixed', 'minimum_fixed' => 25,
        ]);
        $action = $this->registry->get('balance_transfer');

        $this->assertNull($action->payments(collect([$visa]), $params, $this->context()), 'one card, nothing to share');
        $this->assertSame(150.0, (float) $action->apply(collect([$visa]), $params, $this->context())->last()->minimum_payment);
        $this->assertSame(150.0, (float) $visa->minimum_payment);
    }

    public function test_a_blank_payment_below_the_requirement_says_which_one_is_paid(): void
    {
        $visa = $this->debt(['balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $params = $this->transferParams([
            'from_debt_id' => $visa->id, 'amount' => 3000, 'minimum_rule' => 'fixed', 'minimum_fixed' => 100,
        ]);

        $this->assertSame(
            ['The card requires $100.00 a month, more than the $75.00 that moves to it — the plan pays the larger.'],
            $this->registry->get('balance_transfer')->notices(collect([$visa]), $params, $this->context()),
        );
    }

    public function test_each_card_that_keeps_a_balance_has_its_own_payment(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $store = $this->debt(['name' => 'Store', 'balance' => 2000, 'apr_pct' => 27, 'minimum_payment' => 60]);
        $params = $this->transferParams(['name' => 'Slate', 'sources' => [
            ['debt_id' => $visa->id, 'amount' => 3000, 'stay_payment' => 150],
            ['debt_id' => $store->id, 'amount' => 1000],
        ]]);
        $action = $this->registry->get('balance_transfer');

        $this->assertSame(
            'At least $150.00 a month stays on Visa, $30.00 stays on Store and $105.00 goes to Slate. Together $285.00 a month, $75.00 more than today.',
            $action->payments(collect([$visa, $store]), $params, $this->context())->sentence(),
        );
        $action->apply(collect([$visa, $store]), $params, $this->context());
        $this->assertSame([150.0, 30.0], [(float) $visa->minimum_payment, (float) $store->minimum_payment]);
    }

    public function test_a_payment_under_what_a_deadline_needs_is_raised_and_says_so(): void
    {
        $calculator = new DebtPayoffCalculator;
        $visa = $this->debt([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
            'pay_by_date' => $this->today->copy()->addMonths(12),
        ]);
        $left = clone $visa;
        $left->balance = 3000;
        $needs = $calculator->payByRequirement($left, $this->today)['required'];
        $params = $this->transferParams(['sources' => [['debt_id' => $visa->id, 'amount' => 3000, 'stay_payment' => 50]]]);
        $action = $this->registry->get('balance_transfer');

        $this->assertSame(
            [sprintf('Visa needs $%s a month to meet its pay by date, more than the $50.00 you set — the plan pays the larger.', number_format($needs, 2))],
            $action->notices(collect([$visa]), $params, $this->context()),
        );
        $this->assertStringContainsString(
            sprintf('At least $%s a month stays on Visa', number_format($needs, 2)),
            $action->payments(collect([$visa]), $params, $this->context())->sentence(),
        );
    }

    public function test_a_partial_move_off_a_deadline_still_costs_todays_payment(): void
    {
        $calculator = new DebtPayoffCalculator;
        $visa = $this->debt([
            'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150,
            'pay_by_date' => $this->today->copy()->addMonths(12),
        ]);
        $cost = $calculator->committedPayment($visa, $this->today);
        $params = $this->transferParams(['from_debt_id' => $visa->id, 'amount' => 3000]);

        $result = $this->registry->get('balance_transfer')->apply(collect([$visa]), $params, $this->context());

        $this->assertEqualsWithDelta(
            $cost,
            $result->sum(fn (DebtAccount $d) => $calculator->committedPayment($d, $this->today)),
            0.02,
        );
    }

    public function test_a_transfer_without_a_promo_charges_its_rate_from_the_start(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $params = [
            'from_debt_id' => $visa->id, 'fee_pct' => 3, 'goto_apr_pct' => 9.99,
            // A stray deferral with no promo has nothing to defer.
            'deferred_interest' => true,
        ];
        $action = $this->registry->get('balance_transfer');

        $summary = $action->summary(collect([$visa]), $params);
        $new = $action->apply(collect([$visa]), $params, $this->context())->last();

        $this->assertSame(9.99, (float) $new->apr_pct);
        $this->assertNull($new->promo_apr_pct);
        $this->assertNull($new->promo_ends_on);
        $this->assertFalse($new->deferred_interest);
        $this->assertSame('Move $6,000.00 from Visa at 9.99%. Fee $180.00.', $summary);
    }

    public function test_a_transfer_respects_a_balance_target(): void
    {
        $loan = $this->debt(['balance' => 5000, 'apr_pct' => 9, 'minimum_payment' => 100, 'balance_target' => 1000]);
        $params = $this->transferParams(['from_debt_id' => $loan->id, 'minimum_payment' => 100]);

        $this->registry->get('balance_transfer')->apply(collect([$loan]), $params, $this->context());

        $this->assertSame(1000.0, (float) $loan->balance);
    }

    // --- the minimum rule --------------------------------------------------

    public function test_a_percent_minimum_raises_a_planned_payment_that_is_too_low(): void
    {
        $card = $this->debt(['balance' => 10000, 'apr_pct' => 20, 'minimum_payment' => 200]);
        $params = $this->transferParams([
            'from_debt_id' => $card->id,
            'fee_pct' => 0,
            'minimum_payment' => 50,
            'minimum_rule' => 'percent',
            'minimum_pct' => 2,
            'minimum_floor' => 25,
        ]);

        $result = $this->registry->get('balance_transfer')->apply(collect([$card]), $params, $this->context());

        // 2% of $10,000 beats the $50 planned, so the card's demand wins.
        $this->assertSame(200.0, (float) $result->last()->minimum_payment);
        $this->assertNotEmpty($this->registry->get('balance_transfer')->notices(
            collect([$this->debt(['balance' => 10000, 'apr_pct' => 20, 'minimum_payment' => 200])]),
            $params + ['from_debt_id' => 1],
            $this->context(),
        ));
    }

    public function test_a_blank_payment_falls_back_to_what_the_sources_already_cost(): void
    {
        $a = $this->debt(['balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 75]);
        $b = $this->debt(['balance' => 1000, 'apr_pct' => 25, 'minimum_payment' => 30]);
        $params = $this->transferParams([
            'sources' => [['debt_id' => $a->id, 'amount' => null], ['debt_id' => $b->id, 'amount' => null]],
        ]);

        $result = $this->registry->get('balance_transfer')->apply(collect([$a, $b]), $params, $this->context());

        $this->assertSame(105.0, (float) $result->last()->minimum_payment);
    }

    /**
     * The regression pin for the ROADMAP entry this closed: a source on a
     * pay-by deadline costs the payment the deadline needs, not its bare
     * minimum, and moving it onto a 0% card must not quietly propose paying
     * less than it was costing. Read *before* the move — a full move leaves
     * the source at zero, and a requirement solved on zero is zero.
     */
    public function test_a_blank_payment_carries_a_sources_pay_by_requirement(): void
    {
        $calculator = new DebtPayoffCalculator;
        $a = $this->debt([
            'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 75,
            'pay_by_date' => $this->today->copy()->addMonths(12),
        ]);
        $b = $this->debt(['balance' => 1000, 'apr_pct' => 25, 'minimum_payment' => 30]);

        $required = $calculator->payByRequirement($a, $this->today)['committed'];
        $this->assertGreaterThan(75.0, $required, 'the deadline must ask for more than the minimum');

        $params = $this->transferParams([
            'sources' => [['debt_id' => $a->id, 'amount' => null], ['debt_id' => $b->id, 'amount' => null]],
        ]);
        $result = $this->registry->get('balance_transfer')->apply(collect([$a, $b]), $params, $this->context());

        $this->assertSame(0.0, (float) $a->balance, 'the move was a full one');
        $this->assertSame(round($required + 30, 2), (float) $result->last()->minimum_payment);
    }

    public function test_a_stale_minimum_above_the_balance_is_clamped_in_the_fallback(): void
    {
        $a = $this->debt(['balance' => 40, 'apr_pct' => 20, 'minimum_payment' => 75]);
        $params = $this->transferParams(['sources' => [['debt_id' => $a->id, 'amount' => null]]]);

        $result = $this->registry->get('balance_transfer')->apply(collect([$a]), $params, $this->context());

        // Matches the placeholder, which has always rendered the clamped figure.
        $this->assertSame(40.0, (float) $result->last()->minimum_payment);
    }

    // --- lump sum ----------------------------------------------------------

    public function test_a_lump_sum_splits_across_several_debts(): void
    {
        $a = $this->debt(['balance' => 1000, 'apr_pct' => 20, 'minimum_payment' => 30]);
        $b = $this->debt(['balance' => 4000, 'apr_pct' => 10, 'minimum_payment' => 90]);

        $this->registry->get('lump_sum')->apply(collect([$a, $b]), [
            'targets' => [
                ['debt_id' => $a->id, 'amount' => 400],
                ['debt_id' => $b->id, 'amount' => 600],
            ],
        ], $this->context());

        $this->assertSame(600.0, (float) $a->balance);
        $this->assertSame(3400.0, (float) $b->balance);
    }

    public function test_the_excess_spills_in_avalanche_order(): void
    {
        $small = $this->debt(['name' => 'Small', 'balance' => 500, 'apr_pct' => 5, 'minimum_payment' => 20]);
        $pricey = $this->debt(['name' => 'Pricey', 'balance' => 3000, 'apr_pct' => 27, 'minimum_payment' => 80]);
        $target = $this->debt(['name' => 'Target', 'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 40]);

        $this->registry->get('lump_sum')->apply(
            collect([$small, $pricey, $target]),
            ['debt_id' => $target->id, 'amount' => 2500],
            $this->context(PayoffStrategy::Avalanche),
        );

        // $1,000 clears the target; the other $1,500 goes to the 27% debt, not
        // to the 5% one and not into thin air.
        $this->assertSame(0.0, (float) $target->balance);
        $this->assertSame(1500.0, (float) $pricey->balance);
        $this->assertSame(500.0, (float) $small->balance);
    }

    public function test_the_excess_spills_in_snowball_order(): void
    {
        $small = $this->debt(['name' => 'Small', 'balance' => 500, 'apr_pct' => 5, 'minimum_payment' => 20]);
        $pricey = $this->debt(['name' => 'Pricey', 'balance' => 3000, 'apr_pct' => 27, 'minimum_payment' => 80]);
        $target = $this->debt(['name' => 'Target', 'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 40]);

        $this->registry->get('lump_sum')->apply(
            collect([$small, $pricey, $target]),
            ['debt_id' => $target->id, 'amount' => 2500],
            $this->context(PayoffStrategy::Snowball),
        );

        $this->assertSame(0.0, (float) $small->balance);
        $this->assertSame(2000.0, (float) $pricey->balance);
    }

    public function test_a_lump_sum_at_a_debt_that_no_longer_exists_still_does_nothing(): void
    {
        $card = $this->debt(['balance' => 2000, 'apr_pct' => 18, 'minimum_payment' => 100]);

        $this->registry->get('lump_sum')->apply(
            collect([$card]),
            ['debt_id' => 9999, 'amount' => 1500],
            $this->context(),
        );

        // Degrading quietly beats spending the money somewhere the plan never
        // named — that is a surprise rather than a degradation.
        $this->assertSame(2000.0, (float) $card->balance);
    }

    public function test_notices_name_what_was_clamped_and_where_it_went(): void
    {
        $target = $this->debt(['name' => 'Target', 'balance' => 1000, 'apr_pct' => 12, 'minimum_payment' => 40]);
        $other = $this->debt(['name' => 'Other', 'balance' => 3000, 'apr_pct' => 27, 'minimum_payment' => 80]);

        $notices = $this->registry->get('lump_sum')->notices(
            collect([$target, $other]),
            ['debt_id' => $target->id, 'amount' => 2500],
            $this->context(),
        );

        $this->assertStringContainsString('Only $1,000.00 of the $2,500.00 reaches Target', implode(' ', $notices));
        $this->assertStringContainsString('$1,500.00 spills to Other', implode(' ', $notices));
        // Asking must not move anything.
        $this->assertSame(1000.0, (float) $target->balance);
        $this->assertSame(3000.0, (float) $other->balance);
    }

    // --- narration ---------------------------------------------------------

    public function test_stacked_actions_describe_themselves_against_the_running_balances(): void
    {
        $card = $this->debt(['name' => 'Visa', 'balance' => 2000, 'apr_pct' => 22, 'minimum_payment' => 60]);
        $plan = (new DebtPlan)->forceFill([
            'id' => 500,
            'name' => 'Twice',
            'strategy' => 'avalanche',
            'monthly_pool' => null,
            'extra_payment' => 0,
            'rollover' => true,
            'min_cascade_apr' => 0,
        ]);
        $plan->setRelation('actions', new Collection([
            (new DebtPlanAction)->forceFill([
                'id' => 1, 'type' => 'lump_sum', 'params' => ['debt_id' => $card->id, 'amount' => 2000],
            ]),
            (new DebtPlanAction)->forceFill([
                'id' => 2, 'type' => 'lump_sum', 'params' => ['debt_id' => $card->id, 'amount' => 2000],
            ]),
        ]));

        $told = $this->projector->narrate($plan, collect([$card]), $this->today);

        // The defect this exists for: both used to read "Pay $2,000.00 against
        // Visa up front" with nothing saying the second one does nothing.
        $this->assertSame([], $told[1]['notices']);
        $this->assertNotSame([], $told[2]['notices']);
        $this->assertStringContainsString('already cleared', implode(' ', $told[2]['notices']));
        // And nothing narrated touched the caller's models.
        $this->assertSame(2000.0, (float) $card->balance);
    }
}
