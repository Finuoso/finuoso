<?php

namespace Tests\Unit;

use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Making a plan real. The preview half is pure and is what the confirm modal
 * renders; the apply half is the only place in the debt advisor that writes to
 * a debt the user typed in themselves.
 */
class DebtPlanApplierTest extends TestCase
{
    use RefreshDatabase;

    private DebtPlanApplier $applier;

    private User $user;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        // Resolved rather than hand-built: the applier grew collaborators when
        // follow-ups landed, and every one of them is a plain service the
        // container can make. Naming them here again buys nothing and breaks
        // the next time one is added.
        $this->applier = app(DebtPlanApplier::class);
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::create($attributes + ['user_id' => $this->user->id]);
    }

    private function plan(array $attributes = [], array $actions = []): DebtPlan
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

        return $plan->fresh('actions');
    }

    private function settings(): DebtPlanSetting
    {
        return DebtPlanSetting::query()->firstOrNew(['user_id' => $this->user->id]);
    }

    public function test_preview_names_each_change_and_writes_nothing(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $plan = $this->plan(['monthly_pool' => 500], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $visa->id, 'amount' => 1000],
        ]]);

        $preview = $this->applier->preview($plan, collect([$visa]), $this->settings(), $this->today);

        $this->assertSame([[
            'name' => 'Visa', 'kind' => 'balance', 'from' => 6000.0, 'to' => 5000.0, 'detail' => null,
        ]], $preview['debts']);
        $this->assertSame([], $preview['created']);
        $this->assertFalse($preview['empty']);
        $this->assertSame(
            [['label' => 'Monthly amount for debt', 'from' => 'not set', 'to' => '$500.00']],
            $preview['settings'],
        );
        $this->assertSame('6000.00', $visa->fresh()->balance);
    }

    /** What the confirm step says of a partial move, and that Apply writes exactly that. */
    public function test_a_partial_transfer_previews_both_payments_and_writes_them(): void
    {
        foreach ([[null, 75.0, 'the same as today'], [150, 150.0, '$75.00 more than today']] as [$stay, $old, $compared]) {
            $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
            $plan = $this->plan(['name' => $compared], [[
                'type' => 'balance_transfer',
                'params' => [
                    'sources' => [['debt_id' => $visa->id, 'amount' => 3000, 'stay_payment' => $stay]],
                    'name' => 'Slate', 'fee_pct' => 0, 'goto_apr_pct' => 20,
                ],
            ]]);

            $preview = $this->applier->preview($plan, collect([$visa]), $this->settings(), $this->today);

            $this->assertSame($compared, $preview['payments']->compared());
            $this->assertStringContainsString(sprintf('$%.2f a month stays on Visa', $old), $preview['payments']->sentence());

            $minimum = collect($preview['debts'])->firstWhere('kind', 'minimum_payment');
            $this->assertSame($stay === null ? 'Its next statement sets the real one.' : null, $minimum['detail'] ?? null);

            $this->applier->apply($plan, collect([$visa]), $this->settings(), $this->today);

            $this->assertSame($old, (float) $visa->fresh()->minimum_payment);
            $this->assertSame(75.0, (float) DebtAccount::where('name', 'Slate')->latest('id')->first()->minimum_payment);
        }
    }

    public function test_a_transfer_of_whole_balances_previews_no_payment_split(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $plan = $this->plan([], [[
            'type' => 'balance_transfer',
            'params' => ['from_debt_id' => $visa->id, 'fee_pct' => 0, 'goto_apr_pct' => 20],
        ]]);

        $this->assertNull($this->applier->preview($plan, collect([$visa]), $this->settings(), $this->today)['payments']);
    }

    public function test_a_plan_that_changes_nothing_reports_itself_empty(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $preview = $this->applier->preview($this->plan(), collect([$visa]), $this->settings(), $this->today);

        $this->assertTrue($preview['empty']);
    }

    /** The transfer's end date and the calculator's month count are inverses, at a month end too. */
    public function test_a_promo_offered_at_a_month_end_covers_the_months_it_was_offered_for(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $plan = $this->plan([], [[
            'type' => 'balance_transfer',
            'params' => [
                'sources' => [['debt_id' => $visa->id, 'amount' => null]], 'name' => 'Zero card', 'fee_pct' => 0,
                'promo_months' => 14, 'promo_apr_pct' => 0, 'goto_apr_pct' => 19.99, 'minimum_payment' => 250,
            ],
        ]]);
        $today = Carbon::create(2026, 12, 31);

        $this->applier->apply($plan, collect([$visa]), $this->settings(), $today);

        $card = DebtAccount::whereName('Zero card')->firstOrFail();
        $this->assertSame('2028-02-29', $card->promo_ends_on->toDateString());
        $this->assertSame(14, app(DebtPayoffCalculator::class)->payByRequirement($card, $today)['promo_months']);
    }

    public function test_applying_clears_debts_creates_the_new_card_and_adopts_the_settings(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);
        $store = $this->debt(['name' => 'Store', 'balance' => 2000, 'apr_pct' => 27, 'minimum_payment' => 60]);

        $plan = $this->plan(['strategy' => 'snowball', 'monthly_pool' => 600, 'min_cascade_apr' => 8], [[
            'type' => 'balance_transfer',
            'params' => [
                'sources' => [['debt_id' => $visa->id, 'amount' => null], ['debt_id' => $store->id, 'amount' => null]],
                'name' => 'Zero card',
                'fee_pct' => 3,
                'promo_months' => 12,
                'promo_apr_pct' => 0,
                'goto_apr_pct' => 19.99,
                'minimum_payment' => 250,
            ],
        ]]);

        $this->applier->apply($plan, collect([$visa, $store]), $this->settings(), $this->today);

        // Frozen at zero, never deleted — removing a paid-off debt is the
        // user's call, the Account::deleting clamp precedent.
        $this->assertSame('0.00', $visa->fresh()->balance);
        $this->assertSame('0.00', $store->fresh()->balance);

        $card = DebtAccount::whereName('Zero card')->firstOrFail();
        $this->assertSame($this->user->id, $card->user_id);
        $this->assertSame('8240.00', $card->balance);
        $this->assertSame('250.00', $card->minimum_payment);
        $this->assertSame('0.0000', $card->promo_apr_pct);
        // 12 promo months from 2026-07-01: month 12 is charged on 2027-07-01,
        // so that is the last date the promo covers (see promoMonths()).
        $this->assertSame('2027-07-01', $card->promo_ends_on->toDateString());

        $settings = DebtPlanSetting::firstOrFail();
        $this->assertSame('snowball', $settings->strategy->value);
        $this->assertSame('600.00', $settings->monthly_pool);
        $this->assertSame('8.0000', $settings->min_cascade_apr);
        $this->assertNotNull($plan->fresh()->applied_at);
    }

    /**
     * The transplant reads the *effective* pool, not the raw column.
     *
     * A plan that names no monthly amount is running at the current course's,
     * so handing its null over would null the very figure it was following and
     * drop the reader to bare minimums — an apply that quietly lowers a payment
     * nobody asked to lower. This is the regression the inheritance introduces
     * if the applier is left reading `$plan->monthly_pool`.
     */
    public function test_applying_a_plan_that_names_no_amount_leaves_the_course_alone(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $settings = $this->settings();
        $settings->fill(['user_id' => $this->user->id, 'monthly_pool' => 650])->save();

        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $visa->id, 'amount' => 1000],
        ]]);

        $this->applier->apply($plan, collect([$visa]), $settings, $this->today);

        $this->assertSame('650.00', DebtPlanSetting::firstOrFail()->monthly_pool);
    }

    /** And it is not announced as a change, because it is not one. */
    public function test_an_inheriting_plans_preview_names_no_monthly_amount_change(): void
    {
        $visa = $this->debt(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22, 'minimum_payment' => 150]);

        $settings = $this->settings();
        $settings->fill(['user_id' => $this->user->id, 'monthly_pool' => 650])->save();

        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $visa->id, 'amount' => 1000],
        ]]);

        $preview = $this->applier->preview($plan, collect([$visa]), $settings, $this->today);

        $this->assertSame([], $preview['settings']);
    }

    public function test_a_debt_with_a_target_is_frozen_at_the_target_not_at_zero(): void
    {
        $loan = $this->debt([
            'name' => 'Car Loan', 'balance' => 5000, 'apr_pct' => 6,
            'minimum_payment' => 200, 'balance_target' => 1000,
        ]);
        $plan = $this->plan([], [[
            'type' => 'lump_sum',
            'params' => ['debt_id' => $loan->id, 'amount' => 9000],
        ]]);

        $this->applier->apply($plan, collect([$loan]), $this->settings(), $this->today);

        $this->assertSame('1000.00', $loan->fresh()->balance);
    }

    public function test_a_rate_change_carries_its_promo_removal_into_the_preview(): void
    {
        $card = $this->debt([
            'name' => 'Visa', 'balance' => 4000, 'apr_pct' => 24, 'minimum_payment' => 120,
            'promo_apr_pct' => 0, 'promo_ends_on' => $this->today->copy()->addMonths(6),
        ]);
        $plan = $this->plan([], [[
            'type' => 'rate_change',
            'params' => ['debt_id' => $card->id, 'apr_pct' => 11.5],
        ]]);

        $preview = $this->applier->preview($plan, collect([$card]), $this->settings(), $this->today);
        $apr = collect($preview['debts'])->firstWhere('kind', 'apr');

        $this->assertSame(24.0, $apr['from']);
        $this->assertSame(11.5, $apr['to']);
        $this->assertSame('the existing promotional rate ends with it', $apr['detail']);

        $this->applier->apply($plan, collect([$card]), $this->settings(), $this->today);
        $this->assertNull($card->fresh()->promo_ends_on);
    }
}
