<?php

namespace Tests\Feature;

use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\NoEmployerMatchRule;
use App\Guidance\Rules\RetirementAgeReachedRule;
use App\Guidance\Rules\RetirementBalancesStaleRule;
use App\Guidance\Rules\RetirementContributionHeadroomRule;
use App\Guidance\Rules\RetirementNoAccountsRule;
use App\Guidance\Rules\RetirementNoPlanRule;
use App\Guidance\Rules\RetirementOffTrackRule;
use App\Guidance\Rules\RetirementPotDepletesRule;
use App\Guidance\Rules\RetirementReturnOptimisticRule;
use App\Guidance\Rules\RetirementReturnUnsetRule;
use App\Guidance\Rules\RetirementSpendStaleRule;
use App\Guidance\Rules\RetirementSpendUnsetRule;
use App\Guidance\Rules\RetirementStrategyUnappliedRule;
use App\Guidance\Severity;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RetirementGuidanceTest extends TestCase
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

    private function plan(array $overrides = []): RetirementPlan
    {
        return RetirementPlan::factory()->for($this->user)->create($overrides + [
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            // No override: the target is derived from the spend, so a test that
            // wants a plan to come up short states a *spend* rather than a
            // target. That inversion is the whole of the required-pot rule.
            'target_amount' => null,
            'spend_growth_pct' => 2.5,
        ]);
    }

    public function test_every_retirement_rule_is_registered(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        foreach ([
            'retirement-no-plan', 'retirement-no-accounts',
            'retirement-return-unset', 'retirement-return-optimistic',
            'no-employer-match', 'retirement-balances-stale',
            'retirement-age-reached', 'retirement-off-track', 'retirement-spend-unset',
            'retirement-spend-stale', 'retirement-pot-depletes',
            'retirement-contribution-headroom', 'retirement-strategy-unapplied',
        ] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    /**
     * Every rule must survive an account with nothing in it. The guidance page
     * evaluates the registry *in full*, so one rule throwing on empty data
     * takes the whole page down — and a retirement rule is the likely culprit,
     * since several reach a projector that divides by a horizon.
     *
     * This asserts survival rather than silence: a brand-new account is exactly
     * who `set-up-categories` is for, so firing here is correct behavior.
     */
    public function test_no_rule_throws_for_a_brand_new_account(): void
    {
        foreach (app(GuidanceRegistry::class)->all() as $key => $rule) {
            $dormant = $rule->dormantReason($this->user);

            if ($dormant === null) {
                $rule->evaluate($this->user);
            } else {
                $this->assertStringStartsWith('once', $dormant, "[{$key}] dormancy is not phrased as a clause");
            }
        }

        // Reached without a throw, which is the whole assertion.
        $this->assertTrue(true);
    }

    /**
     * The retirement rules specifically must all be dormant or silent for an
     * account that has never opened the planner — nothing about retirement is
     * worth saying before the user has told the app anything about it.
     */
    public function test_no_retirement_rule_speaks_before_the_planner_is_used(): void
    {
        foreach (app(GuidanceRegistry::class)->all() as $key => $rule) {
            if (! str_contains($key, 'retirement') && $key !== 'no-employer-match') {
                continue;
            }

            $this->assertNotNull(
                $rule->dormantReason($this->user),
                "[{$key}] is awake for a user who has never opened the retirement planner",
            );
        }
    }

    // ---- The two structural gaps ------------------------------------------

    public function test_no_plan_fires_only_once_accounts_exist(): void
    {
        $rule = $this->rule(RetirementNoPlanRule::class);

        $this->assertNotNull($rule->dormantReason($this->user));

        RetirementAccount::factory()->for($this->user)->create();

        $this->assertNull($rule->dormantReason($this->user));
        $this->assertNotNull($rule->evaluate($this->user));

        $this->plan();
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_no_accounts_fires_only_once_a_plan_exists(): void
    {
        $rule = $this->rule(RetirementNoAccountsRule::class);

        $this->assertNotNull($rule->dormantReason($this->user));

        $this->plan();

        $this->assertNull($rule->dormantReason($this->user));
        $this->assertNotNull($rule->evaluate($this->user));

        RetirementAccount::factory()->for($this->user)->create();
        $this->assertNull($rule->evaluate($this->user));
    }

    // ---- Assumptions that make a projection wrong -------------------------

    /**
     * A zero rate collapses future value to simple addition, which is why this
     * is a Warning rather than a prompt — nothing looks wrong on the page.
     */
    public function test_a_zero_return_warns_for_a_funded_account(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Old 401k', 'balance' => 40000, 'expected_return_pct' => 0,
        ]);

        $nudge = $this->rule(RetirementReturnUnsetRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertStringContainsString('Old 401k', $nudge->title);
    }

    public function test_a_zero_return_says_nothing_about_an_empty_untouched_account(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 0, 'monthly_contribution' => 0, 'expected_return_pct' => 0,
        ]);

        $this->assertNull($this->rule(RetirementReturnUnsetRule::class)->evaluate($this->user));
    }

    /**
     * A null rate is not a zero one. It means the account states a mix and asks
     * for the rate to be derived, which is the ordinary state of a derived
     * account — warning about it would argue with the feature.
     */
    public function test_a_derived_return_is_not_mistaken_for_a_missing_one(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Index fund', 'balance' => 40000,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 80, 'bonds' => 20, 'cash' => 0],
        ]);

        $this->assertNull($this->rule(RetirementReturnUnsetRule::class)->evaluate($this->user));
    }

    /**
     * Stating neither is the same silent understatement as stating zero.
     * Validation refuses to create one, but a factory or an older row can hold
     * it.
     */
    public function test_an_account_stating_neither_is_warned_about(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Mystery', 'balance' => 40000,
            'expected_return_pct' => null, 'allocation' => null,
        ]);

        $nudge = $this->rule(RetirementReturnUnsetRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Mystery', $nudge->title);
    }

    /**
     * The ceiling argument. Not "that looks high" — no mix of stocks, bonds and
     * cash reaches it, since stocks are the highest of the three. That footing
     * is what separates this rule from catalog 4.15, which was rejected.
     */
    public function test_a_return_above_the_all_stock_ceiling_warns(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Crypto IRA', 'balance' => 25000, 'expected_return_pct' => 18,
        ]);

        $nudge = $this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertStringContainsString('Crypto IRA', $nudge->title);
        $this->assertStringContainsString('no mix that reaches', $nudge->body);
        $this->assertTrue($nudge->context['unreachable']);
    }

    /**
     * Above the most aggressive preset but under the ceiling is a real position
     * — more in shares than that preset holds, getting the better end of it —
     * so it is said softly rather than warned about. One key, branching
     * severity, per the catalog's own note on 2.2.
     *
     * The floor moves with the reader's age now, so this needs a situation to be
     * measured against and one close to retirement for the band to be open at
     * all: an aggressive mix at retirement is 68/22/10 and earns 7.3%, well
     * short of the 9% ceiling, so 8.8% sits between them.
     */
    public function test_a_reachable_but_bold_return_is_info_rather_than_a_warning(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1));

        $this->plan(['target_retirement_age' => 40]);

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Growth fund', 'balance' => 25000, 'expected_return_pct' => 8.8,
        ]);

        $nudge = $this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Info, $nudge->severity);
        $this->assertFalse($nudge->context['unreachable']);
        $this->assertStringContainsString('at your distance from retiring', $nudge->body);

        Carbon::setTestNow();
    }

    /**
     * The other end of that same move, and the reason it is an improvement
     * rather than only a survival: far from retirement the aggressive mix *is*
     * all shares, so nothing sits between it and the ceiling and the Info band
     * closes. A thirty-year-old typing 8.8% is not being bold — no representable
     * mix earns it, so the honest answer is the Warning.
     */
    public function test_the_info_band_closes_when_the_bold_mix_is_already_all_shares(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 1));

        $this->plan(['target_retirement_age' => 70]);

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Growth fund', 'balance' => 25000, 'expected_return_pct' => 8.8,
        ]);

        $this->assertNull(
            $this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user),
            '8.8% is under the all-stock ceiling, so there is nothing to say yet',
        );

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Moon fund', 'balance' => 25000, 'expected_return_pct' => 11,
        ]);

        $nudge = $this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertTrue($nudge->context['unreachable']);

        Carbon::setTestNow();
    }

    public function test_an_ordinary_return_is_not_flagged_as_optimistic(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 25000, 'expected_return_pct' => 6.5,
        ]);

        $this->assertNull($this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user));
    }

    /**
     * A stated mix cannot exceed the ceiling by construction — it blends
     * through the same table the ceiling is taken from — so only an override
     * can ever be flagged.
     */
    public function test_a_stated_mix_is_never_flagged_as_optimistic(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 25000,
            'expected_return_pct' => null,
            'allocation' => ['stocks' => 100, 'bonds' => 0, 'cash' => 0],
        ]);

        $this->assertNull($this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user));
    }

    public function test_an_optimistic_rate_on_an_empty_untouched_account_says_nothing(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 0, 'monthly_contribution' => 0, 'expected_return_pct' => 18,
        ]);

        $this->assertNull($this->rule(RetirementReturnOptimisticRule::class)->evaluate($this->user));
    }

    /**
     * The match rule asks rather than claims: a zero may be true, and with no
     * match recorded the app cannot say money is being left behind.
     */
    public function test_the_employer_match_rule_asks_a_question(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Work 401k', 'monthly_contribution' => 500, 'employer_match_monthly' => 0,
        ]);

        $nudge = $this->rule(NoEmployerMatchRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringEndsWith('?', $nudge->title);
        $this->assertStringNotContainsString('leaving', $nudge->body);
    }

    public function test_the_employer_match_rule_is_quiet_when_one_is_recorded(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'monthly_contribution' => 500, 'employer_match_monthly' => 250,
        ]);

        $this->assertNull($this->rule(NoEmployerMatchRule::class)->evaluate($this->user));
    }

    /** An IRA beside a matched 401(k) is not asked about; an old employer's match answers nothing. */
    public function test_one_recorded_match_answers_for_every_account(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Roth IRA', 'monthly_contribution' => 300, 'employer_match_monthly' => 0,
        ]);
        $work = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Work 401k', 'monthly_contribution' => 500, 'employer_match_monthly' => 250,
        ]);

        $this->assertNull($this->rule(NoEmployerMatchRule::class)->evaluate($this->user));

        $work->update(['monthly_contribution' => 0]);
        $this->assertSame(['Roth IRA'], $this->rule(NoEmployerMatchRule::class)->evaluate($this->user)->context['accounts']);
    }

    /** A limit with a 0% rate pays nothing, so it is no match recorded either. */
    public function test_the_employer_match_rule_counts_a_zero_rate_as_no_match(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'monthly_contribution' => 500, 'employer_match_monthly' => 250, 'employer_match_rate_pct' => 0,
        ]);

        $this->assertNotNull($this->rule(NoEmployerMatchRule::class)->evaluate($this->user));
    }

    public function test_stale_balances_fire_only_after_a_year(): void
    {
        $account = RetirementAccount::factory()->for($this->user)->create();
        $rule = $this->rule(RetirementBalancesStaleRule::class);

        $this->assertNull($rule->evaluate($this->user));

        $account->forceFill(['updated_at' => now()->subMonths(14)])->saveQuietly();

        $this->assertNotNull($rule->evaluate($this->user));
    }

    public function test_the_age_reached_rule_fires_once_the_date_passes(): void
    {
        $this->plan(['birth_date' => now()->subYears(70)->toDateString()]);
        RetirementAccount::factory()->for($this->user)->create();

        $this->assertNotNull($this->rule(RetirementAgeReachedRule::class)->evaluate($this->user));
    }

    // ---- Off track ---------------------------------------------------------

    /**
     * The gap is quoted in dollars a month, not as a health score: a score is a
     * fact about a formula and a gap is something a person can act on.
     */
    public function test_off_track_quotes_a_monthly_gap(): void
    {
        $this->plan(['retirement_spend_monthly' => 9000]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 1000, 'monthly_contribution' => 50, 'expected_return_pct' => 5,
        ]);

        $nudge = $this->rule(RetirementOffTrackRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertSame('off_track', $nudge->context['status']);
        $this->assertGreaterThan(0, $nudge->context['gap']);
        $this->assertStringContainsString('/mo short', $nudge->title);
    }

    public function test_off_track_is_quiet_for_a_plan_that_gets_there(): void
    {
        $this->plan(['retirement_spend_monthly' => 1200]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 500000, 'monthly_contribution' => 2000, 'expected_return_pct' => 7,
        ]);

        $this->assertNull($this->rule(RetirementOffTrackRule::class)->evaluate($this->user));
    }

    /**
     * Past the retirement date there are no contributing months to spread a
     * shortfall over, so this stands down and lets the age rule speak.
     */
    public function test_off_track_stands_down_once_the_date_has_passed(): void
    {
        $this->plan([
            'birth_date' => now()->subYears(70)->toDateString(),
            'retirement_spend_monthly' => 12000,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 1000]);

        $this->assertNull($this->rule(RetirementOffTrackRule::class)->evaluate($this->user));
    }

    // ---- Spend -------------------------------------------------------------

    public function test_spend_unset_fires_until_a_figure_exists(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create();
        $rule = $this->rule(RetirementSpendUnsetRule::class);

        $this->assertNull($rule->dormantReason($this->user));
        $this->assertNotNull($rule->evaluate($this->user));

        RetirementPlan::forUser()->update(['retirement_spend_monthly' => 4000]);
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_spend_stale_fires_on_an_aged_derivation(): void
    {
        $plan = $this->plan();
        Category::factory()->for($this->user)->create([
            'name' => 'Housing', 'group_name' => 'Housing', 'cash_flow' => 1,
        ]);

        // Through the model form, which is the only door the worksheet has now.
        $this->put('/retirement/model', [
            'retirement_spend_monthly' => 2000,
            'source' => 'tracked',
            'source_year' => now()->year - 3,
            'spend_growth_pct' => 2.5,
            'rows' => [['group' => 'Housing', 'planned' => 2000]],
        ]);

        $nudge = $this->rule(RetirementSpendStaleRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(3, $nudge->context['age_years']);
    }

    /**
     * A typed figure has no source year to age, and was a statement rather than
     * a derivation from data that has since moved — so it is never stale.
     */
    public function test_a_typed_spend_figure_is_never_stale(): void
    {
        $this->plan(['retirement_spend_monthly' => 4000]);
        $rule = $this->rule(RetirementSpendStaleRule::class);

        $this->assertNotNull($rule->dormantReason($this->user));
        $this->assertNull($rule->evaluate($this->user));
    }

    // ---- The drawdown rules ------------------------------------------------

    public function test_pot_depletes_waits_for_a_spend_figure(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create(['balance' => 10000]);

        $this->assertSame(
            'once you say what retirement will cost you',
            $this->rule(RetirementPotDepletesRule::class)->dormantReason($this->user),
        );
    }

    /**
     * The rule this whole build makes possible: a pot that reaches its target
     * and then runs dry is invisible to the health score, which reads 100% in
     * exactly that case.
     */
    public function test_pot_depletes_names_the_year_and_the_age(): void
    {
        $this->plan(['retirement_spend_monthly' => 9000]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 50000, 'monthly_contribution' => 100, 'expected_return_pct' => 4,
        ]);

        $nudge = $this->rule(RetirementPotDepletesRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertLessThan(90, $nudge->context['age']);
        $this->assertSame('accumulating', $nudge->context['stage']);
        $this->assertStringContainsString((string) $nudge->context['depleted_year'], $nudge->title);
    }

    /** A mix with no typed rate was cast to 0% when the strategy stated none. */
    public function test_a_strategy_that_keeps_the_current_mix_still_grows(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 100000, 'monthly_contribution' => 200, 'expected_return_pct' => null,
            'allocation' => ['stocks' => 60, 'bonds' => 35, 'cash' => 5],
        ]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Save more', 'risk_profile' => 'current', 'monthly_contribution' => 3000,
        ]);

        $nudge = $this->rule(RetirementStrategyUnappliedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertGreaterThan($nudge->context['current'], $nudge->context['projected']);
    }

    public function test_pot_depletes_is_quiet_when_nothing_is_saved(): void
    {
        $this->plan(['retirement_spend_monthly' => 3000]);

        $this->assertNull($this->rule(RetirementPotDepletesRule::class)->evaluate($this->user));
    }

    public function test_pot_depletes_is_quiet_when_the_money_lasts(): void
    {
        $this->plan(['retirement_spend_monthly' => 200]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 900000, 'monthly_contribution' => 3000, 'expected_return_pct' => 7,
        ]);

        $this->assertNull($this->rule(RetirementPotDepletesRule::class)->evaluate($this->user));
    }

    // ---- The cross-domain rule and its deference ---------------------------

    private function seedSurplusAndShortfall(): void
    {
        $this->plan(['retirement_spend_monthly' => 8000]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 1000, 'monthly_contribution' => 100, 'expected_return_pct' => 5,
        ]);

        $income = Category::factory()->for($this->user)->create([
            'name' => 'Salary', 'group_name' => 'Salary', 'cash_flow' => 0,
        ]);
        $spend = Category::factory()->for($this->user)->create([
            'name' => 'Housing', 'group_name' => 'Housing', 'cash_flow' => 1,
        ]);

        Budget::factory()->for($this->user)->create([
            'category_id' => $income->id, 'year' => now()->year, 'amount' => 96000,
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $spend->id, 'year' => now()->year, 'amount' => 36000,
        ]);
    }

    public function test_contribution_headroom_names_the_spare_money(): void
    {
        $this->seedSurplusAndShortfall();

        $nudge = $this->rule(RetirementContributionHeadroomRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertGreaterThan(0, $nudge->context['unallocated']);
        $this->assertGreaterThan(0, $nudge->context['gap']);
    }

    /**
     * The deference that keeps this rule and the debt advisor's from claiming
     * the same dollars. It is expressed as *dormancy* rather than a silent
     * null, so the guidance page says why it is standing aside.
     */
    public function test_contribution_headroom_defers_to_expensive_debt(): void
    {
        $this->seedSurplusAndShortfall();
        $rule = $this->rule(RetirementContributionHeadroomRule::class);

        $this->assertNull($rule->dormantReason($this->user));

        DebtAccount::factory()->for($this->user)->create([
            'balance' => 8000, 'apr_pct' => 22.99, 'minimum_payment' => 200,
        ]);

        $reason = $rule->dormantReason($this->user);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('15% APR', $reason);
    }

    public function test_contribution_headroom_ignores_cheap_debt(): void
    {
        $this->seedSurplusAndShortfall();

        DebtAccount::factory()->for($this->user)->create([
            'balance' => 200000, 'apr_pct' => 4.2, 'minimum_payment' => 1200,
        ]);

        $this->assertNull(
            $this->rule(RetirementContributionHeadroomRule::class)->dormantReason($this->user),
        );
    }

    /** A rule that cannot see a budget must not claim there is spare money in it. */
    public function test_contribution_headroom_is_silent_with_no_budget(): void
    {
        $this->plan(['retirement_spend_monthly' => 8000]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 1000, 'monthly_contribution' => 100, 'expected_return_pct' => 5,
        ]);

        $this->assertNull(
            $this->rule(RetirementContributionHeadroomRule::class)->evaluate($this->user),
        );
    }

    // ---- Unapplied strategies ----------------------------------------------

    public function test_an_unapplied_better_strategy_is_surfaced(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 50000, 'monthly_contribution' => 200, 'expected_return_pct' => 5,
        ]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Push harder', 'risk_profile' => 'aggressive', 'monthly_contribution' => 1500,
        ]);

        $nudge = $this->rule(RetirementStrategyUnappliedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame('Push harder', $nudge->context['strategy']);
        $this->assertGreaterThan($nudge->context['current'], $nudge->context['projected']);
    }

    public function test_an_applied_strategy_is_not_surfaced_again(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 50000, 'monthly_contribution' => 200, 'expected_return_pct' => 5,
        ]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Push harder', 'risk_profile' => 'aggressive',
            'monthly_contribution' => 1500, 'applied_at' => now(),
        ]);

        $this->assertNotNull(
            $this->rule(RetirementStrategyUnappliedRule::class)->dormantReason($this->user),
        );
    }

    /**
     * A strategy differing by a rounding error is not worth interrupting for —
     * otherwise the rule fires for almost every saved strategy forever.
     */
    public function test_a_marginally_better_strategy_stays_quiet(): void
    {
        $this->plan();
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 50000, 'monthly_contribution' => 500, 'expected_return_pct' => 6.5,
        ]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Barely different', 'risk_profile' => 'custom',
            'expected_return_pct' => 6.6,
        ]);

        $this->assertNull($this->rule(RetirementStrategyUnappliedRule::class)->evaluate($this->user));
    }

    public function test_another_users_retirement_never_leaks_into_a_nudge(): void
    {
        $other = User::factory()->create();
        RetirementPlan::factory()->for($other)->create(['retirement_spend_monthly' => null]);
        RetirementAccount::factory()->for($other)->create(['expected_return_pct' => 0]);

        $this->assertNotNull($this->rule(RetirementSpendUnsetRule::class)->dormantReason($this->user));
        $this->assertNull($this->rule(RetirementReturnUnsetRule::class)->evaluate($this->user));
    }
}
