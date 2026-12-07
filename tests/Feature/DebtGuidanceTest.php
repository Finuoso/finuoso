<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\DebtBalancesStaleRule;
use App\Guidance\Rules\DebtBudgetSurplusRule;
use App\Guidance\Rules\DebtChargesDriftedRule;
use App\Guidance\Rules\DebtChargesUnmodelledRule;
use App\Guidance\Rules\DebtNeverPaysOffRule;
use App\Guidance\Rules\DebtPaymentUnderbudgetedRule;
use App\Guidance\Rules\DebtPlanUnappliedRule;
use App\Guidance\Rules\DeferredInterestDeadlineRule;
use App\Guidance\Rules\HighAprVersusSavingsRule;
use App\Guidance\Rules\PromoRateEndingRule;
use App\Guidance\Severity;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function rule(string $class)
    {
        return app($class);
    }

    public function test_all_four_rules_are_registered(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        foreach ([
            'deferred-interest-deadline', 'promo-ending',
            'debt-budget-surplus', 'high-apr-vs-savings',
        ] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    public function test_the_three_new_rules_are_registered(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        foreach ([
            'debt-never-pays-off', 'debt-payment-underbudgeted', 'debt-plan-unapplied',
        ] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    // ---- Deferred interest -------------------------------------------------

    public function test_deferred_interest_is_dormant_without_such_a_debt(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 100,
        ]);

        $this->assertNotNull(
            $this->rule(DeferredInterestDeadlineRule::class)->dormantReason($this->user),
        );
    }

    public function test_deferred_interest_fires_when_the_balance_will_not_clear(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 3000, 'apr_pct' => 26.99, 'minimum_payment' => 50,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(4)->toDateString(),
            'deferred_interest' => true,
        ]);

        $rule = $this->rule(DeferredInterestDeadlineRule::class);
        $this->assertNull($rule->dormantReason($this->user));

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Store Card', $nudge->title);
        $this->assertGreaterThan(0, $nudge->context['at_risk']);
        $this->assertContains($debt->id, $nudge->context['debt_ids']);
    }

    public function test_deferred_interest_stays_quiet_when_the_payment_clears_it(): void
    {
        // $3,000 over four promo months at $800/mo is gone before the deadline,
        // so there is nothing at risk and nothing to say.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 3000, 'apr_pct' => 26.99, 'minimum_payment' => 800,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(4)->toDateString(),
            'deferred_interest' => true,
        ]);

        $this->assertNull($this->rule(DeferredInterestDeadlineRule::class)->evaluate($this->user));
    }

    public function test_deferred_interest_ignores_a_distant_deadline(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 3000, 'apr_pct' => 26.99, 'minimum_payment' => 50,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(18)->toDateString(),
            'deferred_interest' => true,
        ]);

        $this->assertNull($this->rule(DeferredInterestDeadlineRule::class)->evaluate($this->user));
    }

    // ---- Promo ending ------------------------------------------------------

    public function test_promo_ending_fires_within_three_months(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 4000, 'apr_pct' => 22, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(2)->toDateString(),
        ]);

        $nudge = $this->rule(PromoRateEndingRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Visa', $nudge->title);
    }

    public function test_promo_ending_leaves_deferred_interest_debts_to_their_own_rule(): void
    {
        // Two nudges about the same card would read as a bug, not as emphasis
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 4000, 'apr_pct' => 22, 'minimum_payment' => 50,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(2)->toDateString(),
            'deferred_interest' => true,
        ]);

        $this->assertNull($this->rule(PromoRateEndingRule::class)->evaluate($this->user));
        $this->assertNotNull($this->rule(DeferredInterestDeadlineRule::class)->evaluate($this->user));
    }

    // ---- Budget surplus ----------------------------------------------------

    private function linkedDebtWithBudget(float $annual, float $minimum): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => now()->year, 'amount' => $annual,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 4000, 'apr_pct' => 20,
            'minimum_payment' => $minimum, 'category_id' => $category->id,
        ]);
    }

    public function test_budget_surplus_is_dormant_without_a_linked_category(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 4000, 'apr_pct' => 20, 'minimum_payment' => 100,
        ]);

        $this->assertNotNull($this->rule(DebtBudgetSurplusRule::class)->dormantReason($this->user));
    }

    public function test_budget_surplus_fires_when_the_plan_ignores_the_budget(): void
    {
        $this->linkedDebtWithBudget(7200, 150); // $600/mo budgeted, $450 spare

        $nudge = $this->rule(DebtBudgetSurplusRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(450.0, $nudge->context['unused']);
    }

    public function test_budget_surplus_stays_quiet_once_the_extra_is_committed(): void
    {
        $this->linkedDebtWithBudget(7200, 150);
        DebtPlanSetting::forceCreate(['user_id' => $this->user->id, 'extra_payment' => 450]);

        $this->assertNull($this->rule(DebtBudgetSurplusRule::class)->evaluate($this->user));
    }

    public function test_budget_surplus_ignores_a_rounding_difference(): void
    {
        $this->linkedDebtWithBudget(1320, 105); // $110/mo budgeted, $5 spare

        $this->assertNull($this->rule(DebtBudgetSurplusRule::class)->evaluate($this->user));
    }

    // ---- High APR vs savings -----------------------------------------------

    public function test_high_apr_versus_savings_is_dormant_without_both_sides(): void
    {
        $rule = $this->rule(HighAprVersusSavingsRule::class);

        $this->assertStringContainsString('15%', $rule->dormantReason($this->user));

        DebtAccount::factory()->for($this->user)->create([
            'balance' => 4000, 'apr_pct' => 22.9, 'minimum_payment' => 100,
        ]);
        $this->assertStringContainsString('savings goal', $rule->dormantReason($this->user));
    }

    public function test_high_apr_versus_savings_fires_when_savings_exceed_the_balance(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 8400, 'apr_pct' => 22.9, 'minimum_payment' => 200,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Emergency', 'target_amount' => 12000, 'current_amount' => 10000,
        ]);

        $rule = $this->rule(HighAprVersusSavingsRule::class);
        $this->assertNull($rule->dormantReason($this->user));

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Visa', $nudge->title);
        $this->assertSame(10000.0, $nudge->context['saved']);
        // It states the comparison but does not order the transfer: an
        // emergency fund spent on debt comes straight back at the same rate.
        // Every dollar here is still short of its target, so the rule says the
        // caveat in its strongest form — there is no spare part to point at.
        $this->assertSame(0.0, $nudge->context['spare']);
        $this->assertStringContainsString('still funding a goal', $nudge->body);
        $this->assertStringNotContainsString('past its goal target', $nudge->body);
    }

    public function test_high_apr_versus_savings_names_the_part_no_goal_wants(): void
    {
        // The payoff of splitting the savings stock: the caveat can name a
        // figure instead of hedging about the whole balance. $2,500 of the
        // $10,000 is past a target, so that is the part the rule points at.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 8400, 'apr_pct' => 22.9, 'minimum_payment' => 200,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Emergency', 'target_amount' => 6000, 'current_amount' => 6000,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Holiday', 'target_amount' => 1500, 'current_amount' => 4000,
        ]);

        $nudge = $this->rule(HighAprVersusSavingsRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(10000.0, $nudge->context['saved']);
        $this->assertSame(2500.0, $nudge->context['spare']);
        $this->assertStringContainsString('$2,500.00 of what you have saved is past its goal target', $nudge->body);
    }

    public function test_high_apr_versus_savings_quotes_the_rate_charged_today(): void
    {
        // A card on a running 0% promotion costs nothing yet, whatever its
        // stored rate: it is not the expensive debt, the 19.9% one is.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Promo Card', 'balance' => 5000, 'apr_pct' => 24.99, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(8)->toDateString(),
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 3000, 'apr_pct' => 19.9, 'minimum_payment' => 90,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 12000, 'current_amount' => 10000,
        ]);

        $nudge = $this->rule(HighAprVersusSavingsRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Store Card', $nudge->title);
        $this->assertStringContainsString('at 19.9%', $nudge->title);
        $this->assertStringNotContainsString('24.99', $nudge->body);
    }

    public function test_high_apr_versus_savings_is_silent_while_every_expensive_rate_is_a_running_promo(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 24.99, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(8)->toDateString(),
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 12000, 'current_amount' => 10000,
        ]);

        $this->assertNull($this->rule(HighAprVersusSavingsRule::class)->evaluate($this->user));
    }

    public function test_high_apr_versus_savings_looks_past_a_paid_down_card(): void
    {
        // The dearest rate belongs to a card with nothing owed; the rule used
        // to pick it, find no balance and say nothing about the other one.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Cleared Card', 'balance' => 0, 'apr_pct' => 29.99, 'minimum_payment' => 0,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 8400, 'apr_pct' => 22.9, 'minimum_payment' => 200,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 12000, 'current_amount' => 10000,
        ]);

        $nudge = $this->rule(HighAprVersusSavingsRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Visa', $nudge->title);
        $this->assertStringContainsString('at 22.9%', $nudge->title);
    }

    public function test_high_apr_versus_savings_stays_quiet_when_savings_are_smaller(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 8400, 'apr_pct' => 22.9, 'minimum_payment' => 200,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 12000, 'current_amount' => 500,
        ]);

        $this->assertNull($this->rule(HighAprVersusSavingsRule::class)->evaluate($this->user));
    }

    public function test_high_apr_versus_savings_needs_no_ledger(): void
    {
        // currentAmount() falls back to the manual column, so a user with
        // Accounts turned off still gets this one.
        $this->assertFalse($this->rule(HighAprVersusSavingsRule::class)->requiresAccounts());
    }

    // ---- Never pays off -----------------------------------------------------

    public function test_never_pays_off_is_dormant_without_debts(): void
    {
        $this->assertNotNull($this->rule(DebtNeverPaysOffRule::class)->dormantReason($this->user));
    }

    public function test_never_pays_off_fires_when_the_minimum_will_not_cover_interest(): void
    {
        // $10,000 at 30% accrues ~$250/mo in interest; a $50 minimum never touches it.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Card', 'balance' => 10000, 'apr_pct' => 30, 'minimum_payment' => 50,
        ]);

        $rule = $this->rule(DebtNeverPaysOffRule::class);
        $this->assertNull($rule->dormantReason($this->user));

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertGreaterThan(0, $nudge->context['monthly_increase_needed']);
        $this->assertSame(10000.0, $nudge->context['debt_total']);
    }

    public function test_never_pays_off_stays_quiet_when_the_minimum_clears_interest(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 10000, 'apr_pct' => 30, 'minimum_payment' => 400,
        ]);

        $this->assertNull($this->rule(DebtNeverPaysOffRule::class)->evaluate($this->user));
    }

    // ---- Payment underbudgeted ----------------------------------------------

    public function test_payment_underbudgeted_is_dormant_without_a_linked_category(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 4000, 'apr_pct' => 20, 'minimum_payment' => 100,
        ]);

        $this->assertNotNull($this->rule(DebtPaymentUnderbudgetedRule::class)->dormantReason($this->user));
    }

    public function test_payment_underbudgeted_fires_when_the_budget_falls_short(): void
    {
        $this->linkedDebtWithBudget(1200, 150); // $100/mo budgeted, minimums $150 -> $50 short

        $nudge = $this->rule(DebtPaymentUnderbudgetedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(50.0, $nudge->context['shortfall']);
        $this->assertSame(100.0, $nudge->context['budgeted']);
        $this->assertSame(150.0, $nudge->context['minimums']);
    }

    public function test_payment_underbudgeted_ignores_a_rounding_difference(): void
    {
        $this->linkedDebtWithBudget(1260, 110); // $105/mo budgeted, $5 short

        $this->assertNull($this->rule(DebtPaymentUnderbudgetedRule::class)->evaluate($this->user));
    }

    public function test_underbudgeted_and_surplus_rules_are_mutually_exclusive(): void
    {
        // Surplus case: budget-surplus fires, underbudgeted stays quiet.
        $this->linkedDebtWithBudget(7200, 150);
        $this->assertNotNull($this->rule(DebtBudgetSurplusRule::class)->evaluate($this->user));
        $this->assertNull($this->rule(DebtPaymentUnderbudgetedRule::class)->evaluate($this->user));
    }

    public function test_shortfall_case_leaves_the_surplus_rule_quiet(): void
    {
        $this->linkedDebtWithBudget(1200, 150);
        $this->assertNotNull($this->rule(DebtPaymentUnderbudgetedRule::class)->evaluate($this->user));
        $this->assertNull($this->rule(DebtBudgetSurplusRule::class)->evaluate($this->user));
    }

    // ---- Plan unapplied -------------------------------------------------------

    public function test_plan_unapplied_is_dormant_without_debts(): void
    {
        $this->assertNotNull($this->rule(DebtPlanUnappliedRule::class)->dormantReason($this->user));
    }

    public function test_plan_unapplied_is_dormant_without_an_unapplied_plan(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 18, 'minimum_payment' => 200,
        ]);

        $this->assertNotNull($this->rule(DebtPlanUnappliedRule::class)->dormantReason($this->user));
    }

    public function test_plan_unapplied_fires_when_a_saved_plan_is_materially_better(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 18, 'minimum_payment' => 200,
        ]);
        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Pay it down faster', 'monthly_pool' => 400,
        ]);

        $rule = $this->rule(DebtPlanUnappliedRule::class);
        $this->assertNull($rule->dormantReason($this->user));

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringContainsString($plan->name, $nudge->title);
        $this->assertGreaterThan(0, $nudge->context['saved']);
    }

    public function test_plan_unapplied_ignores_a_no_op_plan(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 18, 'minimum_payment' => 200,
        ]);
        // Same shape as the current-course baseline: nothing to say.
        DebtPlan::forceCreate(['user_id' => $this->user->id, 'name' => 'No change']);

        $this->assertNull($this->rule(DebtPlanUnappliedRule::class)->evaluate($this->user));
    }

    public function test_plan_unapplied_fires_unconditionally_when_it_clears_never_pays_off(): void
    {
        // Baseline never pays off: $10,000 at 30% needs more than the $50 minimum.
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 10000, 'apr_pct' => 30, 'minimum_payment' => 50,
        ]);
        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Rescue plan', 'monthly_pool' => 300,
        ]);

        $nudge = $this->rule(DebtPlanUnappliedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString($plan->name, $nudge->title);
        $this->assertStringContainsString('never does', $nudge->title);
    }

    public function test_plan_unapplied_skips_a_plan_already_applied(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5000, 'apr_pct' => 18, 'minimum_payment' => 200,
        ]);
        DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Already applied', 'monthly_pool' => 400,
            'applied_at' => now(),
        ]);

        $this->assertNotNull($this->rule(DebtPlanUnappliedRule::class)->dormantReason($this->user));
    }

    // ---- Ongoing charges ---------------------------------------------------

    private function linkedCard(array $debtAttributes = [], float $perMonth = 400, float $starting = -6000): DebtAccount
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 15));

        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => $starting,
        ]);

        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-10', 'amount' => -$perMonth,
            ]);
        }

        return DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'account_id' => $account->id,
            'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
        ] + $debtAttributes);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_both_charge_rules_are_registered(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        $this->assertContains('debt-charges-unmodelled', $keys);
        $this->assertContains('debt-charges-drifted', $keys);
    }

    /**
     * The first rules in the app that genuinely need the ledger — until now
     * requiresAccounts() was exercised only by GuidanceEvaluatorTest's invented
     * rules.
     */
    public function test_both_charge_rules_require_accounts(): void
    {
        $this->assertTrue($this->rule(DebtChargesUnmodelledRule::class)->requiresAccounts());
        $this->assertTrue($this->rule(DebtChargesDriftedRule::class)->requiresAccounts());
    }

    public function test_charges_unmodelled_is_dormant_without_a_linked_debt(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 100,
        ]);

        $this->assertNotNull(
            $this->rule(DebtChargesUnmodelledRule::class)->dormantReason($this->user),
        );
    }

    public function test_charges_unmodelled_names_the_card_and_the_figure(): void
    {
        $this->linkedCard();

        $nudge = $this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Visa', $nudge->title);
        $this->assertStringContainsString('$400.00', $nudge->title);
    }

    public function test_charges_unmodelled_stays_quiet_for_a_card_cleared_monthly(): void
    {
        // The honesty test: paying a card in full every month is how the
        // product is meant to be used, not a defect to be nudged about.
        Carbon::setTestNow(Carbon::create(2026, 7, 15));
        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => -400,
        ]);
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-10', 'amount' => -400,
            ]);
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-25', 'amount' => 400,
            ]);
        }
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'account_id' => $account->id,
            'balance' => 400, 'apr_pct' => 19.99, 'minimum_payment' => 400,
        ]);

        $this->assertNull($this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user));
    }

    public function test_charges_unmodelled_stays_quiet_on_trivial_amounts(): void
    {
        $this->linkedCard(perMonth: 8);

        $this->assertNull($this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user));
    }

    /**
     * The pair is disjoint by construction — one needs a null monthly_charge
     * and the other a non-null one — which is what keeps the debt family from
     * growing by two while per-family suppression is still unbuilt.
     */
    public function test_the_two_charge_rules_are_mutually_exclusive(): void
    {
        $debt = $this->linkedCard();

        $this->assertNotNull($this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user));
        $this->assertNotNull($this->rule(DebtChargesDriftedRule::class)->dormantReason($this->user));

        $debt->update(['monthly_charge' => 400]);

        $this->assertNull($this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user));
        $this->assertNull($this->rule(DebtChargesDriftedRule::class)->dormantReason($this->user));
    }

    public function test_drift_is_quiet_while_the_figure_still_describes_the_card(): void
    {
        $this->linkedCard(['monthly_charge' => 380]);

        $this->assertNull($this->rule(DebtChargesDriftedRule::class)->evaluate($this->user));
    }

    public function test_drift_warns_when_the_card_is_charged_more_than_planned(): void
    {
        $this->linkedCard(['monthly_charge' => 100]);

        $nudge = $this->rule(DebtChargesDriftedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertStringContainsString('more than your plan assumes', $nudge->title);
    }

    /**
     * The other direction, and it must not scold. Someone who actually cut
     * their spending has earned the better number as much as the other user has
     * earned the warning — reporting only the bad direction would make this a
     * device for noticing failure.
     */
    public function test_drift_credits_someone_who_charged_less(): void
    {
        $this->linkedCard(['monthly_charge' => 900]);

        $nudge = $this->rule(DebtChargesDriftedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Info, $nudge->severity);
        $this->assertStringContainsString('charging less', $nudge->title);
    }

    public function test_another_users_card_never_leaks_into_a_charge_nudge(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 15));
        $other = User::factory()->create();
        $account = Account::factory()->for($other)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => -6000,
        ]);
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($other)->for($account)->create([
                'date' => $month.'-10', 'amount' => -400,
            ]);
        }
        DebtAccount::factory()->for($other)->create([
            'name' => 'Their Visa', 'account_id' => $account->id,
            'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
        ]);

        $this->assertNotNull($this->rule(DebtChargesUnmodelledRule::class)->dormantReason($this->user));
        $this->assertNull($this->rule(DebtChargesUnmodelledRule::class)->evaluate($this->user));
    }

    // --- debt-balances-stale (catalog 1.8) -------------------------------

    private function agedDebt(int $months, array $attributes = []): DebtAccount
    {
        $debt = DebtAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 9000, 'apr_pct' => 12, 'minimum_payment' => 250,
        ]);

        $debt->newQuery()->whereKey($debt->id)
            ->update(['updated_at' => Carbon::now()->subMonths($months)]);

        return $debt->fresh();
    }

    public function test_balances_stale_fires_once_the_figures_have_aged(): void
    {
        $this->agedDebt(5, ['name' => 'Personal Loan']);

        $nudge = $this->rule(DebtBalancesStaleRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Personal Loan', $nudge->title);
        $this->assertSame(route('balances.index'), $nudge->ctaUrl);
    }

    public function test_balances_stale_is_quiet_inside_the_threshold(): void
    {
        $this->agedDebt(1);

        $this->assertNull($this->rule(DebtBalancesStaleRule::class)->evaluate($this->user));
    }

    public function test_balances_stale_quotes_the_oldest_of_several(): void
    {
        // Naming the worst one is what stops a portfolio where three debts are
        // fine and one is two years old reading as mildly out of date.
        $this->agedDebt(4);
        $this->agedDebt(20);

        $nudge = $this->rule(DebtBalancesStaleRule::class)->evaluate($this->user);

        $this->assertStringContainsString('2 debt balances', $nudge->title);
        $this->assertStringContainsString(
            Carbon::now()->subMonths(20)->format('F Y'),
            $nudge->title,
        );
    }

    /**
     * A single recent edit must not speak for the portfolio. This is why the
     * rule reads the candidate set rather than max(updated_at), which is what
     * the catalog's own wording for 1.8 proposed.
     */
    public function test_balances_stale_is_not_silenced_by_one_fresh_debt(): void
    {
        $this->agedDebt(0, ['name' => 'Just Edited']);
        $this->agedDebt(9, ['name' => 'Forgotten Mortgage']);

        $nudge = $this->rule(DebtBalancesStaleRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Forgotten Mortgage', $nudge->title);
    }

    /**
     * The disjointness pin. Both rules are asked about one linked card that
     * satisfies the age test and has drifted charges; only the charge rule may
     * speak, because a linked debt needs no nudge to say what it owes.
     */
    public function test_balances_stale_stands_aside_for_a_linked_card(): void
    {
        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => 0,
        ]);

        for ($i = 1; $i <= 4; $i++) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'amount' => -400, 'date' => Carbon::now()->subMonths($i)->startOfMonth()->addDays(3),
            ]);
        }

        $this->agedDebt(8, ['account_id' => $account->id, 'monthly_charge' => 25]);

        $this->assertNull($this->rule(DebtBalancesStaleRule::class)->evaluate($this->user));
        $this->assertNotNull($this->rule(DebtChargesDriftedRule::class)->evaluate($this->user));
    }

    public function test_balances_stale_is_dormant_without_an_unlinked_debt(): void
    {
        $this->assertNotNull($this->rule(DebtBalancesStaleRule::class)->dormantReason($this->user));
    }

    public function test_balances_stale_does_not_require_accounts(): void
    {
        // With Accounts off every account_id has been nulled, so those readers
        // hold nothing but unlinked debts and are exactly who this serves.
        $this->assertFalse($this->rule(DebtBalancesStaleRule::class)->requiresAccounts());
    }

    public function test_balances_stale_is_registered(): void
    {
        $this->assertContains('debt-balances-stale', app(GuidanceRegistry::class)->keys());
    }

    public function test_confirming_the_figures_clears_the_nudge(): void
    {
        $debt = $this->agedDebt(7);

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '9000', 'minimum_payment' => '250']],
        ])->assertRedirect('/balances');

        $this->assertNull($this->rule(DebtBalancesStaleRule::class)->evaluate($this->user));
    }
}
