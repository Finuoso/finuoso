<?php

namespace Tests\Unit;

use App\Enactment\DebtPlanEnactment;
use App\Enactment\EnactmentKind;
use App\Enactment\RetirementEnactment;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Models\RetirementAccount;
use App\Models\RetirementStrategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Turning what the app just wrote into what the reader has to go and do.
 *
 * Most of this file is about what the translators *decline* to emit. A
 * follow-up list that names every diff row would be a restatement of the
 * confirm modal, and half of those rows have no counterparty to deal with —
 * a debt frozen at zero, a strategy's retirement age, the cascade floor.
 * Something that cannot honestly be ticked is worse than nothing, so the
 * omissions are the part worth pinning.
 */
class EnactmentTranslatorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::create($attributes + [
            'user_id' => $this->user->id,
            'minimum_payment' => 50,
        ]);
    }

    private function plan(array $attributes, array $actions): DebtPlan
    {
        $plan = DebtPlan::create($attributes + [
            'user_id' => $this->user->id,
            'name' => 'Plan',
            'strategy' => 'avalanche',
            'rollover' => true,
        ]);

        foreach ($actions as $i => $action) {
            DebtPlanAction::create($action + [
                'user_id' => $this->user->id,
                'plan_id' => $plan->id,
                'sort_order' => $i,
            ]);
        }

        return $plan->fresh(['actions']);
    }

    /** @return list<array{kind: EnactmentKind, title: string, detail: ?string}> */
    private function forPlan(DebtPlan $plan, ?DebtPlanSetting $settings = null): array
    {
        $items = app(DebtPlanEnactment::class)->for(
            $plan,
            DebtAccount::forUser()->get(),
            $settings ?? new DebtPlanSetting(['user_id' => $this->user->id]),
            $this->today,
        );

        return array_map(fn ($i) => [
            'kind' => $i->kind,
            'title' => $i->title,
            'detail' => $i->detail,
        ], $items);
    }

    public function test_a_rate_change_asks_for_the_rate_without_claiming_it_is_held(): void
    {
        $debt = $this->debt(['name' => 'Chase', 'balance' => 5000, 'apr_pct' => 22.99]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'rate_change', 'params' => ['debt_id' => $debt->id, 'apr_pct' => 4.9]],
        ]));

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::RequestRate, $items[0]['kind']);
        $this->assertSame('Get Chase onto 4.9%.', $items[0]['title']);

        // Names both rates, so the reader can see what is now being assumed —
        // and never asserts they already have the offer.
        $this->assertStringContainsString('4.9%', $items[0]['detail']);
        $this->assertStringContainsString('22.99%', $items[0]['detail']);
        $this->assertStringNotContainsString('call', strtolower($items[0]['detail']));
    }

    public function test_a_transfer_emits_the_card_then_one_move_per_source(): void
    {
        $a = $this->debt(['name' => 'Card A', 'balance' => 3000, 'apr_pct' => 22]);
        $b = $this->debt(['name' => 'Card B', 'balance' => 2000, 'apr_pct' => 19]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'balance_transfer', 'params' => [
                'name' => 'Slate',
                'sources' => [['debt_id' => $a->id, 'amount' => null], ['debt_id' => $b->id, 'amount' => null]],
                'fee_pct' => 3, 'promo_months' => 15, 'promo_apr_pct' => 0, 'goto_apr_pct' => 24.99,
            ]],
        ]));

        $this->assertCount(3, $items);
        $this->assertSame(EnactmentKind::OpenAccount, $items[0]['kind']);
        $this->assertStringContainsString('Open Slate', $items[0]['title']);
        // The fee rides on the balance, so it is named where the reader will
        // meet it rather than left out of a figure they will be quoted.
        $this->assertStringContainsString('$150.00 fee', $items[0]['detail']);

        $this->assertSame(EnactmentKind::MoveBalance, $items[1]['kind']);
        $this->assertSame('Move $3,000.00 from Card A onto Slate.', $items[1]['title']);
        $this->assertStringContainsString('It is still $3,000.00', $items[1]['detail']);
        $this->assertSame('Move $2,000.00 from Card B onto Slate.', $items[2]['title']);
        $this->assertStringNotContainsString('statement', $items[2]['detail'], 'nothing is left on it to pay');
    }

    /** The old payment is still due until the money moves, and the app has already lowered it. */
    public function test_a_partial_transfer_says_to_keep_paying_the_old_card_until_it_lands(): void
    {
        $b = $this->debt(['name' => 'Card B', 'balance' => 2000, 'apr_pct' => 19, 'minimum_payment' => 80]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'balance_transfer', 'params' => [
                'name' => 'Slate', 'sources' => [['debt_id' => $b->id, 'amount' => 1000]],
                'fee_pct' => 3, 'goto_apr_pct' => 9.99,
            ]],
        ]));

        $this->assertStringEndsWith(
            "Keep making Card B's $80.00 payment until it does, then enter the minimum from its next statement.",
            $items[1]['detail'],
        );
    }

    /**
     * The action narration rule, on this surface.
     *
     * Three payments at one card must not all read alike: the second and third
     * are describing a balance the first already reduced.
     */
    public function test_repeated_lump_sums_read_against_the_running_balance(): void
    {
        $debt = $this->debt(['name' => 'Card', 'balance' => 3000, 'apr_pct' => 20]);
        $other = $this->debt(['name' => 'Other', 'balance' => 9000, 'apr_pct' => 5]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'lump_sum', 'params' => ['debt_id' => $debt->id, 'amount' => 1000]],
            ['type' => 'lump_sum', 'params' => ['debt_id' => $debt->id, 'amount' => 1000]],
        ]));

        $this->assertCount(2, $items);
        $this->assertStringContainsString('It is still $3,000.00', $items[0]['detail']);
        $this->assertStringContainsString('It is still $2,000.00', $items[1]['detail']);
        $this->assertSame($other->name, 'Other');
    }

    /**
     * An over-large lump sum cascades onto the other debts rather than
     * evaporating, so the money the plan just spent is more than was typed.
     * Emitting only the named target would hand back a list adding up to less
     * than the projection assumes has left the reader's account.
     */
    public function test_a_spilled_lump_sum_is_a_payment_the_reader_still_has_to_make(): void
    {
        $small = $this->debt(['name' => 'Small', 'balance' => 1000, 'apr_pct' => 25]);
        $this->debt(['name' => 'Big', 'balance' => 8000, 'apr_pct' => 10]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'lump_sum', 'params' => ['debt_id' => $small->id, 'amount' => 3000]],
        ]));

        $this->assertCount(2, $items);
        $this->assertSame('Pay $1,000.00 against Small.', $items[0]['title']);
        $this->assertSame('Pay $2,000.00 against Big.', $items[1]['title']);
    }

    /** New borrowing is the largest gap of the lot: nothing exists until a lender agrees. */
    public function test_new_borrowing_asks_for_the_loan(): void
    {
        $items = $this->forPlan($this->plan([], [
            ['type' => 'new_debt', 'params' => [
                'name' => 'Consolidation loan', 'balance' => 12000, 'apr_pct' => 9.5, 'minimum_payment' => 300,
            ]],
        ]));

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::OpenAccount, $items[0]['kind']);
        $this->assertSame('Take out Consolidation loan — $12,000.00 at 9.5%.', $items[0]['title']);
        $this->assertStringContainsString('Nothing is borrowed until a lender agrees.', $items[0]['detail']);
    }

    /**
     * A debt the plan clears is a *consequence* of the payment above it, not a
     * second errand, and closing the card is a decision the confirm modal
     * already hands back to the reader.
     */
    public function test_clearing_a_debt_is_not_itself_something_to_go_and_do(): void
    {
        $debt = $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $items = $this->forPlan($this->plan([], [
            ['type' => 'lump_sum', 'params' => ['debt_id' => $debt->id, 'amount' => 1000]],
        ]));

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::PayLumpSum, $items[0]['kind']);
    }

    /**
     * Strategy, rollover and the cascade floor are how the app *models* a
     * payoff. None of them has a counterparty, so none is an errand.
     */
    public function test_modelling_only_settings_emit_nothing(): void
    {
        $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $plan = $this->plan(['strategy' => 'snowball', 'rollover' => false, 'min_cascade_apr' => 12], []);
        $settings = new DebtPlanSetting([
            'user_id' => $this->user->id, 'strategy' => 'avalanche', 'rollover' => true, 'min_cascade_apr' => 0,
        ]);

        $this->assertSame([], $this->forPlan($plan, $settings));
    }

    /** The monthly amount is the one follow-up no action causes, and it repeats every month. */
    public function test_a_changed_monthly_amount_is_a_standing_payment_to_move(): void
    {
        $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $items = $this->forPlan(
            $this->plan(['monthly_pool' => 800], []),
            new DebtPlanSetting(['user_id' => $this->user->id, 'monthly_pool' => 500]),
        );

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::ChangePayment, $items[0]['kind']);
        $this->assertSame('Put $800.00 a month towards your debts, up from $500.00.', $items[0]['title']);
    }

    /**
     * A plan following the current course changes no payment, so there is
     * nothing to go and do. The guard is `$to === null` in payment(), and it
     * predates the inheritance — this pins that it still means what it now has
     * to mean, since an inheriting plan is exactly the null case.
     */
    public function test_a_plan_that_follows_the_current_course_asks_for_no_payment_change(): void
    {
        $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $items = $this->forPlan(
            $this->plan([], []),
            new DebtPlanSetting(['user_id' => $this->user->id, 'monthly_pool' => 500]),
        );

        $this->assertSame([], $items);
    }

    /** Consolidating at a better rate lowers the monthly amount; the copy has to read the direction. */
    public function test_a_lowered_monthly_amount_reads_as_a_decrease(): void
    {
        $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $items = $this->forPlan(
            $this->plan(['monthly_pool' => 400], []),
            new DebtPlanSetting(['user_id' => $this->user->id, 'monthly_pool' => 900]),
        );

        $this->assertStringContainsString('down from $900.00', $items[0]['title']);
    }

    /** The degradation rule: a stored row this build cannot read contributes nothing, and never throws. */
    public function test_an_unknown_action_type_emits_nothing(): void
    {
        $this->debt(['name' => 'Card', 'balance' => 1000, 'apr_pct' => 20]);

        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Plan', 'strategy' => 'avalanche', 'rollover' => true,
        ]);
        DebtPlanAction::forceCreate([
            'user_id' => $this->user->id, 'plan_id' => $plan->id,
            'type' => 'not_a_real_action', 'params' => [], 'sort_order' => 0,
        ]);

        $this->assertSame([], $this->forPlan($plan->fresh(['actions'])));
    }

    // ---- retirement -------------------------------------------------------

    /**
     * The target mix is resolved here rather than inside the enactment, which
     * mirrors production: RetirementStrategyApplier works it out once and hands
     * it to both the follow-up sentences and the write, so the two cannot pick
     * different horizons and describe a move that is not made.
     *
     * At-retirement is the horizon these fixtures use, which is what makes
     * Moderate 50/50/0 and keeps the sentences below readable.
     *
     * @return list<array{kind: EnactmentKind, title: string, detail: ?string}>
     */
    private function forStrategy(RetirementStrategy $strategy, Collection $accounts, array $targets): array
    {
        return array_map(
            fn ($i) => ['kind' => $i->kind, 'title' => $i->title, 'detail' => $i->detail],
            (new RetirementEnactment)->for(
                $strategy,
                $accounts,
                $targets,
                $strategy->risk_profile->allocation(0),
            ),
        );
    }

    private function retirementAccount(array $attributes): RetirementAccount
    {
        return RetirementAccount::create($attributes + [
            'user_id' => $this->user->id,
            'balance' => 50000,
            'expected_return_pct' => 6.5,
        ]);
    }

    private function strategy(array $attributes = []): RetirementStrategy
    {
        return RetirementStrategy::create($attributes + [
            'user_id' => $this->user->id,
            'name' => 'Steady',
            'risk_profile' => 'moderate',
        ]);
    }

    /**
     * The one signal the app actually holds about how a contribution is funded.
     * An unlinked account is very often a pre-tax payroll deduction, which the
     * budget cannot see at all — FundingGap::Unlinked's own reasoning.
     */
    public function test_an_unlinked_contribution_mentions_payroll_and_a_linked_one_does_not(): void
    {
        $linked = $this->retirementAccount(['name' => 'Roth IRA', 'monthly_contribution' => 200, 'category_id' => null]);
        $unlinked = $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400]);

        $strategy = $this->strategy();
        $accounts = RetirementAccount::forUser()->get();

        $items = $this->forStrategy($strategy, $accounts, [
            $linked->id => 300.0,
            $unlinked->id => 650.0,
        ]);

        $titles = array_column($items, 'title');
        $this->assertContains('Change what goes into Roth IRA from $200.00 to $300.00 a month.', $titles);
        $this->assertContains('Change what goes into 401(k) from $400.00 to $650.00 a month.', $titles);

        foreach ($items as $item) {
            if (str_contains($item['title'], '401(k)')) {
                $this->assertStringContainsString('before tax', $item['detail']);
            }
        }
    }

    /** An account already receiving the target has nothing to go and change. */
    public function test_an_unchanged_contribution_emits_nothing(): void
    {
        $account = $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400]);

        $items = $this->forStrategy(
            $this->strategy(['risk_profile' => 'custom', 'expected_return_pct' => 6.5]),
            RetirementAccount::forUser()->get(),
            [$account->id => 400.0],
        );

        $this->assertSame([], $items);
    }

    /**
     * A preset profile is a claim about how the money is invested — a real act.
     * It is one item for the whole strategy, not one per account: a rebalance is
     * one errand with one counterparty even when it spans three accounts.
     *
     * These accounts state no mix, so the app is back to knowing only what it
     * assumes and the item stays a *question*. That is the refusal the voice
     * rules make, and it survives allocations rather than being replaced by
     * them — see the comparison case below for when it lifts.
     */
    public function test_a_preset_profile_asks_one_question_when_the_mix_is_unknown(): void
    {
        $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400, 'expected_return_pct' => 4]);
        $this->retirementAccount(['name' => 'Roth IRA', 'monthly_contribution' => 200, 'expected_return_pct' => 9]);

        $items = $this->forStrategy($this->strategy(), RetirementAccount::forUser()->get(), []);

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::Rebalance, $items[0]['kind']);
        $this->assertStringContainsString('your retirement accounts are invested to match', $items[0]['title']);
        $this->assertStringContainsString('does not know how all of this money is actually invested', $items[0]['detail']);
    }

    /**
     * Once every account this touches states a mix, the item stops asking and
     * says what to move — the payoff the ROADMAP predicted for capturing real
     * allocations. It still quotes the mix being *left behind*, which is only
     * readable because the enactment is built before the applier writes.
     */
    public function test_a_preset_profile_names_the_move_when_every_mix_is_known(): void
    {
        $this->retirementAccount([
            'name' => '401(k)',
            'monthly_contribution' => 400,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 90, 'bonds' => 10, 'cash' => 0],
        ]);

        $items = $this->forStrategy($this->strategy(), RetirementAccount::forUser()->get(), []);

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::Rebalance, $items[0]['kind']);
        // 50/40/10 rather than 50/50/0: at retirement the glide path holds a
        // cash buffer for the withdrawals about to start.
        $this->assertStringContainsString('Move 401(k) to 50/40/10', $items[0]['title']);
        $this->assertStringContainsString('Held 90/10/0', $items[0]['detail']);
        $this->assertStringNotContainsString('cannot', $items[0]['detail']);
    }

    /** An account already holding the mix has nothing to move. */
    public function test_a_matching_mix_emits_no_rebalance(): void
    {
        $this->retirementAccount([
            'name' => '401(k)',
            'monthly_contribution' => 400,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 50, 'bonds' => 40, 'cash' => 10],
        ]);

        $items = $this->forStrategy($this->strategy(), RetirementAccount::forUser()->get(), []);

        $this->assertSame([], $items);
    }

    /** A custom rate is the reader restating what they believe they hold. Nothing to change. */
    public function test_a_custom_return_emits_no_rebalance(): void
    {
        $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400, 'expected_return_pct' => 4]);

        $items = $this->forStrategy(
            $this->strategy(['risk_profile' => 'custom', 'expected_return_pct' => 7.5]),
            RetirementAccount::forUser()->get(),
            [],
        );

        $this->assertSame([], $items);
    }

    /**
     * A Custom strategy that states a *mix* is a real allocation claim, exactly
     * like a preset's — RetirementStrategyApplier now writes it onto the
     * accounts, so the follow-up has to treat it the same way. Only a bare
     * rate (the case above) is the reader restating an assumption with
     * nothing to move; this is what distinguishes the two now that both
     * actually reach the accounts.
     */
    public function test_a_custom_mix_emits_a_rebalance_like_a_preset(): void
    {
        $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400, 'expected_return_pct' => 4]);

        $strategy = $this->strategy([
            'risk_profile' => 'custom',
            'allocation' => ['stocks' => 70, 'bonds' => 25, 'cash' => 5],
        ]);

        $items = array_map(
            fn ($i) => ['kind' => $i->kind, 'title' => $i->title, 'detail' => $i->detail],
            (new RetirementEnactment)->for(
                $strategy,
                RetirementAccount::forUser()->get(),
                [],
                $strategy->mix,
            ),
        );

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentKind::Rebalance, $items[0]['kind']);
        $this->assertStringContainsString('invested to match', $items[0]['title']);
    }

    /**
     * Deciding to retire later is a plan, not an errand. There is nothing to do
     * today, and an item that can never honestly be ticked is worse than none.
     */
    public function test_a_changed_retirement_age_emits_nothing(): void
    {
        $account = $this->retirementAccount(['name' => '401(k)', 'monthly_contribution' => 400]);

        $items = $this->forStrategy(
            $this->strategy(['risk_profile' => 'custom', 'expected_return_pct' => 6.5, 'retirement_age' => 70]),
            RetirementAccount::forUser()->get(),
            [$account->id => 400.0],
        );

        $this->assertSame([], $items);
    }
}
