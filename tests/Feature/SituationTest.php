<?php

namespace Tests\Feature;

use App\Enums\Employment;
use App\Enums\FilingStatus;
use App\Enums\GoalTargetSource;
use App\Enums\HealthMemberRole;
use App\Enums\IncomePattern;
use App\Enums\InsuranceLineItemKind;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\EmergencyFundVariableIncomeRule;
use App\Guidance\Rules\LifeInsuranceDependentsRule;
use App\Guidance\Rules\NoEmployerMatchRule;
use App\Models\DebtAccount;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\InsuranceScenario;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Models\User;
use App\Models\UserModule;
use App\Services\InsuranceNeedsStarter;
use App\Situation\SituationFact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The profile, the questions asked in passing, and what each answer changes: docs/situation-rules.md. */
class SituationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 12:00:00');
        $this->user = $this->signIn();
    }

    /** @param array<string, mixed> $facts */
    private function situation(array $facts): Situation
    {
        return Situation::factory()->for($this->user)->create($facts);
    }

    /** @param array<string, mixed> $values */
    private function save(array $values, bool $ask = false)
    {
        return $this->from('/situation')->put('/situation', $values + [
            'facts' => array_values(array_filter(array_keys($values), fn ($name) => SituationFact::tryFrom($name) !== null)),
        ] + ($ask ? ['ask' => '1'] : []));
    }

    // ---- Saving ---------------------------------------------------------------

    public function test_the_page_opens_for_someone_who_has_said_nothing(): void
    {
        $this->get('/situation')->assertOk()
            ->assertSee('You and your household')->assertSee('Work and income')
            ->assertSee('Taxes')->assertSee('Retirement');

        $this->assertSame(0, Situation::count());
    }

    public function test_a_save_touches_only_the_facts_it_names(): void
    {
        $this->situation(['filing_status' => 'single', 'employment' => 'employed']);

        $this->save(['income_pattern' => 'variable'])->assertRedirect('/situation')->assertSessionHasNoErrors();

        $situation = Situation::sole();
        $this->assertSame(IncomePattern::Variable, $situation->income_pattern);
        $this->assertSame(Employment::Employed, $situation->employment);
        $this->assertSame(FilingStatus::Single, $situation->filing_status);
    }

    public function test_no_children_and_never_said_are_different_answers(): void
    {
        $this->save(['has_children' => '0']);
        $this->assertSame([], Situation::sole()->child_birth_years);

        $this->save(['has_children' => '']);
        $this->assertNull(Situation::sole()->child_birth_years);

        $this->save(['has_children' => '1', 'child_birth_years' => '2018, 2015'])->assertSessionHasNoErrors();
        $this->assertSame([2015, 2018], Situation::sole()->child_birth_years);
    }

    public function test_children_need_real_years(): void
    {
        foreach (['', '15, 18', '2015 and 2018', '2031'] as $typed) {
            $this->save(['has_children' => '1', 'child_birth_years' => $typed])->assertSessionHasErrors('child_birth_years');
        }
    }

    public function test_a_question_asked_in_passing_needs_an_answer_and_the_page_does_not(): void
    {
        $this->save(['employment' => ''], ask: true)->assertSessionHasErrors('employment');
        $this->save(['employment' => ''])->assertSessionHasNoErrors();
    }

    public function test_an_unknown_fact_is_refused(): void
    {
        $this->put('/situation', ['facts' => ['user_id'], 'user_id' => 99])->assertSessionHasErrors('facts.0');
    }

    public function test_another_users_situation_is_never_read_or_written(): void
    {
        Situation::factory()->create(['employment' => 'retired']);

        $this->save(['employment' => 'employed']);

        $this->assertSame(2, Situation::count());
        $this->assertSame(Employment::Employed, Situation::current()->employment);
    }

    // ---- The birth-date rule --------------------------------------------------

    public function test_a_birth_date_given_first_is_not_asked_for_again_by_retirement(): void
    {
        $this->save(['birth_date' => '1986-01-15']);

        $this->get('/retirement')->assertOk()
            ->assertDontSee('name="birth_date"', false)
            ->assertSee('name="target_retirement_age"', false);

        $this->save(['target_retirement_age' => 65, 'life_expectancy' => 90], ask: true)->assertSessionHasNoErrors();

        $plan = RetirementPlan::sole();
        $this->assertSame('1986-01-15', $plan->birth_date->toDateString());
        $this->assertSame('2.5000', $plan->fresh()->spend_growth_pct);
    }

    public function test_a_plan_made_before_the_profile_supplies_the_birth_date(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['birth_date' => '1970-05-01']);

        $this->assertSame('1970-05-01', Situation::current()->birthDate()->toDateString());
    }

    public function test_changing_the_birth_date_moves_both_copies(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['birth_date' => '1970-05-01']);

        $this->save(['birth_date' => '1971-06-02'])->assertSessionHasNoErrors();

        $this->assertSame('1971-06-02', RetirementPlan::sole()->birth_date->toDateString());
        $this->assertSame('1971-06-02', Situation::sole()->birth_date->toDateString());
        $this->save(['birth_date' => ''])->assertSessionHasErrors('birth_date');
    }

    public function test_retirement_facts_cannot_be_saved_with_no_birth_date_anywhere(): void
    {
        $this->save(['target_retirement_age' => 65, 'life_expectancy' => 90])->assertSessionHasErrors('birth_date');
        $this->assertSame(0, RetirementPlan::count());
    }

    /** Posted alone, one end of the horizon is held against the stored other. */
    public function test_a_retirement_age_alone_is_checked_against_the_stored_horizon(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['life_expectancy' => 80]);

        $this->save(['target_retirement_age' => 85])->assertSessionHasErrors('target_retirement_age');
    }

    public function test_the_retirement_page_shows_the_facts_and_edits_them_in_place(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['birth_date' => '1986-01-15']);

        $this->get('/retirement')->assertOk()
            ->assertSee('Born Jan 15, 1986')
            ->assertSee('id="retirementSituationModal"', false)
            ->assertSee(route('situation.index'));
    }

    // ---- Asking in passing ----------------------------------------------------

    public function test_a_question_asks_only_what_is_missing_and_stops_once_answered(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 100, 'employer_match_monthly' => 0]);

        $this->get('/retirement/accounts')->assertOk()->assertSee('data-situation-ask="askEmployment"', false);
        $this->save(['employment' => 'employed'], ask: true);
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-situation-ask', false);
    }

    public function test_a_declined_question_stays_away_until_it_is_answered(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 100, 'employer_match_monthly' => 0]);

        $this->from('/retirement/accounts')->post('/situation/decline', ['facts' => ['employment']])->assertRedirect('/retirement/accounts');
        $this->get('/retirement/accounts')->assertDontSee('data-situation-ask', false);

        // Saving its card with the field still blank is not an answer.
        $this->save(['employment' => '', 'income_pattern' => 'steady']);
        $this->assertSame(['employment'], Situation::sole()->declined);

        $this->save(['employment' => 'employed']);
        $this->assertNull(Situation::sole()->declined);
    }

    public function test_filing_as_married_answers_the_partner_question(): void
    {
        $this->assertTrue($this->situation(['filing_status' => 'married_separate'])->hasPartner());
        $this->assertNull((new Situation(['filing_status' => 'single']))->hasPartner());
        $this->assertFalse((new Situation(['filing_status' => 'married_joint', 'has_partner' => false]))->hasPartner());
    }

    // ---- What the tools do with it --------------------------------------------

    public function test_a_new_health_comparison_opens_on_the_readers_rates_and_age(): void
    {
        $this->situation(['federal_rate_pct' => 24, 'state_rate_pct' => 5, 'birth_date' => '1972-12-31']);

        $this->get('/health-insurance/comparisons')->assertOk()->assertSee('value="24"', false);

        $this->post('/health-comparisons', ['name' => '2026', 'plan_year' => 2026]);
        $this->post('/health-comparisons', ['name' => '2027', 'plan_year' => 2027]);

        // 55 on the last day of 2027 counts for 2027, and not before.
        $this->assertFalse(HealthComparison::query()->where('name', '2026')->sole()->hsa_catch_up);
        $this->assertTrue(HealthComparison::query()->where('name', '2027')->sole()->hsa_catch_up);
    }

    public function test_rates_given_to_a_comparison_fill_a_blank_and_never_replace_an_answer(): void
    {
        $this->post('/health-comparisons', ['name' => 'A', 'plan_year' => 2027, 'federal_rate_pct' => '22', 'state_rate_pct' => '0']);
        $this->assertSame('22.00', Situation::current()->federal_rate_pct);
        $this->assertSame('0.00', Situation::current()->state_rate_pct);

        $this->post('/health-comparisons', ['name' => 'B', 'plan_year' => 2027, 'federal_rate_pct' => '32', 'state_rate_pct' => '5']);
        $this->assertSame('22.00', Situation::current()->federal_rate_pct);
    }

    public function test_a_comparison_can_be_filled_with_the_household_once(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create(['plan_year' => 2027]);

        $this->get("/health-insurance/{$comparison->id}/care")->assertOk()->assertSee('data-situation-ask="askHousehold"', false);

        // The eldest turned 26 before the plan year; the twins need two names.
        $this->situation(['has_partner' => true, 'child_birth_years' => [2000, 2015, 2015]]);
        $this->get("/health-insurance/{$comparison->id}/care")->assertOk()->assertSee('Add your household of 4');

        $this->post("/health-comparisons/{$comparison->id}/household");
        $this->post("/health-comparisons/{$comparison->id}/household");

        $this->assertSame(
            ['You', 'Partner', 'Child born 2015', 'Child born 2015 (2)'],
            HealthMember::query()->orderBy('sort_order')->pluck('name')->all(),
        );
        $this->assertSame(2, HealthMember::query()->where('role', HealthMemberRole::Child)->count());
    }

    public function test_the_household_of_another_users_comparison_is_a_404(): void
    {
        $comparison = HealthComparison::factory()->create();

        $this->post("/health-comparisons/{$comparison->id}/household")->assertNotFound();
    }

    public function test_the_needs_setup_leaves_out_people_the_reader_does_not_have(): void
    {
        $names = fn (InsuranceLineItemKind $kind) => array_map(fn ($row) => $row->name, app(InsuranceNeedsStarter::class)->forKind($kind));

        $this->assertContains('Childcare', $names(InsuranceLineItemKind::OngoingCost));
        $this->assertContains('Surviving partner’s income', $names(InsuranceLineItemKind::AlternateIncome));

        $this->situation(['has_partner' => false, 'child_birth_years' => []]);

        $this->assertNotContains('Childcare', $names(InsuranceLineItemKind::OngoingCost));
        $this->assertSame(['Survivor benefits'], $names(InsuranceLineItemKind::AlternateIncome));
    }

    public function test_the_childcare_row_says_when_the_youngest_is_grown(): void
    {
        $this->situation(['child_birth_years' => [2012, 2018]]);

        $row = collect(app(InsuranceNeedsStarter::class)->forKind(InsuranceLineItemKind::OngoingCost))->firstWhere('name', 'Childcare');

        $this->assertStringContainsString('born in 2018, turns 13 in 2031 and 18 in 2036', $row->prompt);
    }

    public function test_giving_shows_the_limit_that_applies(): void
    {
        $this->get('/giving/2026/amount')->assertOk()->assertSee('filing jointly')->assertSee('data-situation-ask="askFiling"', false);

        $this->situation(['filing_status' => 'married_joint']);
        $this->get('/giving/2026/amount')->assertOk()
            ->assertSee('$2,000')->assertSee('on your joint return.')->assertDontSee('$1,000')->assertDontSee('data-situation-ask', false);

        Situation::sole()->update(['filing_status' => 'head_of_household']);
        $this->get('/giving/2026/amount')->assertOk()->assertSee('$1,000')->assertDontSee('$2,000');
    }

    // ---- Suggestions ----------------------------------------------------------

    public function test_the_employer_match_question_stops_for_someone_with_no_employer(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 100, 'employer_match_monthly' => 0]);
        $rule = app(NoEmployerMatchRule::class);

        $this->assertNull($rule->dormantReason($this->user));

        $this->situation(['employment' => 'self_employed']);
        $this->assertNotNull($rule->dormantReason($this->user));

        Situation::sole()->update(['employment' => 'employed']);
        $this->assertNull($rule->dormantReason($this->user));
    }

    public function test_children_with_no_life_insurance_need_worked_out_are_pointed_at_the_tool(): void
    {
        // A test user starts with every tool on; this one has life insurance off.
        UserModule::query()->where('module', 'life-insurance')->delete();
        $this->user->unsetRelations();
        $rule = app(LifeInsuranceDependentsRule::class);
        $this->assertNotNull($rule->dormantReason($this->user));

        // Grown children, or a partner alone, are not evidence that anyone depends on this income.
        $situation = $this->situation(['has_partner' => true, 'child_birth_years' => [2000]]);
        $this->assertNotNull($rule->dormantReason($this->user));

        $situation->update(['child_birth_years' => [2015]]);
        $this->assertNull($rule->dormantReason($this->user));
        $nudge = $rule->evaluate($this->user);
        $this->assertSame(route('settings.tools'), $nudge->ctaUrl);
        $this->assertStringContainsString('turns 18 in 2033', $nudge->body);

        UserModule::query()->create(['module' => 'life-insurance', 'enabled_at' => now()]);
        $this->user->unsetRelations();
        $this->assertSame(route('life-insurance.index'), $rule->evaluate($this->user)->ctaUrl);

        // A new child reopens a "no"; the same children do not.
        $this->assertFalse($rule->rearms($nudge, $nudge->context));
        $this->assertTrue($rule->rearms($nudge, ['children' => 1, 'youngest' => 2010]));

        InsuranceScenario::factory()->for($this->user)->create();
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_a_tool_the_operator_does_not_offer_is_never_suggested(): void
    {
        $registry = app(GuidanceRegistry::class);
        $this->assertArrayHasKey('life-insurance-dependents', $registry->available());

        config()->set('finuoso.modules.offered', ['giving']);
        $this->assertArrayNotHasKey('life-insurance-dependents', $registry->available());
    }

    public function test_a_short_emergency_fund_is_questioned_when_pay_varies(): void
    {
        $rule = app(EmergencyFundVariableIncomeRule::class);
        $fund = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Rainy day', 'target_date' => null, 'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 3], 'basis' => 2000],
        ]);

        $situation = $this->situation(['income_pattern' => 'steady']);
        $this->assertNotNull($rule->dormantReason($this->user));

        $situation->update(['income_pattern' => 'variable']);
        $this->assertNull($rule->dormantReason($this->user));
        $nudge = $rule->evaluate($this->user);
        $this->assertSame('Is 3 months of emergency savings enough?', $nudge->title);
        $this->get($nudge->ctaUrl)->assertOk()->assertSee('data-guidance-arrival="months"', false);

        // An expensive debt makes a small cushion right on purpose.
        $debt = DebtAccount::factory()->for($this->user)->create(['apr_pct' => 24]);
        $this->assertNull($rule->evaluate($this->user));
        $debt->delete();

        $fund->update(['target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 6], 'basis' => 2000]]);
        $this->assertNull($rule->evaluate($this->user));
    }
}
