<?php

namespace Tests\Feature;

use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InsurancePolicyPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function plan(array $attributes = []): InsurancePolicyPlan
    {
        return InsurancePolicyPlan::factory()->for($this->user)->create($attributes);
    }

    public function test_page_lists_plans_with_policies_and_totals(): void
    {
        $plan = $this->plan(['name' => 'Current coverage']);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'name' => 'Employer Group Term', 'coverage_amount' => 500000, 'annual_premium' => 480,
        ]);
        $scenario = InsuranceScenario::factory()->for($this->user)
            ->create(['name' => 'If Bryan dies', 'policy_plan_id' => $plan->id]);

        $this->get('/insurance-policy-plans')
            ->assertOk()
            ->assertSee('Insurance Policy Plans')
            ->assertSee('Current coverage')
            ->assertSee('Employer Group Term')
            ->assertSee('active in If Bryan dies')
            ->assertSee('Life Insurance Planner')
            // One of three tabs, and the summary is not its business.
            ->assertSeeInOrder(['nav-tabs', 'Coverage Plans'], false)
            ->assertDontSee('id="outlook"', false)
            ->assertDontSee('id="coverageChart"', false);
    }

    /**
     * Plans can be built before any scenario exists, so the page still renders —
     * but with no scenario there is nothing to make active, so the baseline card
     * has no meaning here and the Needs tab has no route to point at.
     */
    public function test_each_plans_policy_table_sorts_on_click_and_keeps_its_total_row(): void
    {
        $plan = $this->plan();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'coverage_amount' => 500000, 'annual_premium' => null, 'start_year' => 2026,
        ]);

        $this->get('/insurance-policy-plans')
            ->assertOk()
            ->assertSee('data-sortable', false)
            ->assertSee('data-sort-value="500000.00"', false)
            ->assertSee('data-sort-value="2026"', false)
            // A policy with no premium sorts as blank, not as zero.
            ->assertSee('data-sort-value=""', false)
            ->assertSee('<tfoot', false);
    }

    public function test_page_without_a_scenario_offers_no_baseline_and_disables_the_needs_tab(): void
    {
        $this->plan(['name' => 'Current coverage']);

        $this->get('/insurance-policy-plans')
            ->assertOk()
            ->assertSee('Current coverage')
            ->assertSee('nav-link disabled', false)
            ->assertSee('No scenarios yet')
            ->assertDontSee('No coverage')
            ->assertDontSee('Make active');
    }

    /** store() reads an optional scenario_id; omitting it must stay a no-op. */
    public function test_creating_a_plan_without_a_scenario_id_touches_nothing(): void
    {
        $scenario = InsuranceScenario::factory()->for($this->user)->create(['policy_plan_id' => null]);

        $this->from('/insurance-policy-plans')
            ->post('/insurance-policy-plans', ['name' => 'Unattached'])
            ->assertRedirect('/insurance-policy-plans');

        $this->assertNull($scenario->refresh()->policy_plan_id);
    }

    public function test_plan_crud(): void
    {
        $this->from('/insurance-policy-plans')->post('/insurance-policy-plans', ['name' => 'Proposed 20-yr ladder'])
            ->assertRedirect('/insurance-policy-plans');

        $plan = InsurancePolicyPlan::firstOrFail();
        $this->assertSame($this->user->id, $plan->user_id);

        $this->from('/insurance-policy-plans')->put("/insurance-policy-plans/{$plan->id}", [
            'name' => 'Proposed ladder', 'note' => 'Quotes from June.',
        ])->assertRedirect('/insurance-policy-plans');
        $this->assertSame('Proposed ladder', $plan->refresh()->name);

        $this->delete("/insurance-policy-plans/{$plan->id}")->assertRedirect();
        $this->assertSame(0, InsurancePolicyPlan::count());
    }

    public function test_plan_name_must_be_unique_per_user(): void
    {
        $this->plan(['name' => 'Current coverage']);

        $this->postJson('/insurance-policy-plans', ['name' => 'Current coverage'])
            ->assertStatus(422);
    }

    public function test_policy_crud_within_a_plan(): void
    {
        $plan = $this->plan();

        $this->from('/insurance-policy-plans')->post("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Term 20', 'insured_name' => 'Bryan', 'type' => 'term', 'coverage_amount' => 500000,
            'start_year' => 2026, 'end_year' => 2046, 'annual_premium' => 480,
        ])->assertRedirect('/insurance-policy-plans');

        $policy = InsurancePolicy::firstOrFail();
        $this->assertSame($this->user->id, $policy->user_id);
        $this->assertSame($plan->id, $policy->plan_id);

        $this->put("/insurance-policies/{$policy->id}", [
            'name' => 'Term 20', 'insured_name' => 'Bryan', 'type' => 'term', 'coverage_amount' => 750000,
            'start_year' => 2026, 'end_year' => 2046,
        ])->assertRedirect();
        $this->assertSame('750000.00', $policy->refresh()->coverage_amount);
        // The same name resolves to the one person rather than making another.
        $this->assertSame(1, InsuredPerson::where('user_id', $this->user->id)->count());
        $this->assertSame('Bryan', $policy->insured->name);

        $this->delete("/insurance-policies/{$policy->id}")->assertRedirect();
        $this->assertSame(0, InsurancePolicy::count());
    }

    /**
     * The message that used to close the modal and take the whole form with it.
     * The key matters as much as the status: modal-form.js finds the field to
     * mark by matching it against the control's name attribute.
     */
    public function test_a_policy_without_an_insured_is_rejected_on_the_insured_field(): void
    {
        $plan = $this->plan();

        $this->postJson("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Term 20', 'type' => 'term', 'coverage_amount' => 500000,
            'start_year' => 2026, 'end_year' => 2046,
        ])->assertStatus(422)->assertJsonValidationErrors(['insured_id']);

        // The picker's "Someone else…" sentinel with no name typed is the same case.
        $this->postJson("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Term 20', 'insured_id' => '__new', 'insured_name' => '  ', 'type' => 'term',
            'coverage_amount' => 500000, 'start_year' => 2026, 'end_year' => 2046,
        ])->assertStatus(422)->assertJsonValidationErrors(['insured_id']);
    }

    public function test_policy_term_is_validated(): void
    {
        $plan = $this->plan();

        $this->postJson("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Term', 'insured_name' => 'Bryan', 'type' => 'term', 'coverage_amount' => 500000,
            'start_year' => 2046, 'end_year' => 2026,
        ])->assertStatus(422)->assertJsonValidationErrors(['end_year']);
    }

    /**
     * Group term life through an employer has no natural end year: the persona
     * test's $250k policy was refused with "The end year field is required."
     * Blank is stored as null, which coversYear() reads as never expiring.
     */
    public function test_a_term_policy_may_leave_the_end_year_blank(): void
    {
        $plan = $this->plan();

        $this->from('/insurance-policy-plans')->post("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Employer Group Term', 'insured_name' => 'Bryan', 'type' => 'term',
            'coverage_amount' => '250,000', 'start_year' => 2026, 'end_year' => '',
        ])->assertSessionHasNoErrors()->assertRedirect('/insurance-policy-plans');

        $policy = InsurancePolicy::firstOrFail();
        $this->assertSame('term', $policy->type->value);
        $this->assertNull($policy->end_year);
        $this->assertTrue($policy->coversYear(2026));
        $this->assertSame(250000.0, $policy->coverageForYear(2070));
        $this->assertSame(0.0, $policy->coverageForYear(2025));

        // And an edit can clear an end year that was set.
        $dated = InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
            ->create(['start_year' => 2026, 'end_year' => 2046]);
        $this->put("/insurance-policies/{$dated->id}", [
            'name' => 'Employer Group Term', 'insured_name' => 'Bryan', 'type' => 'term',
            'coverage_amount' => 250000, 'start_year' => 2026,
        ])->assertSessionHasNoErrors();
        $this->assertNull($dated->refresh()->end_year);

        $this->get('/insurance-policy-plans')->assertOk();
    }

    public function test_whole_life_policy_stores_increase_terms_and_no_end_year(): void
    {
        $plan = $this->plan();

        $this->from('/insurance-policy-plans')->post("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Whole Life', 'insured_name' => 'Bryan', 'type' => 'whole_life',
            'coverage_amount' => 80000, 'start_year' => 2016,
            'annual_increase_pct' => 2.5, 'coverage_as_of_year' => 2026,
            'end_year' => 2046, // ignored for whole life
        ])->assertRedirect('/insurance-policy-plans');

        $policy = InsurancePolicy::firstOrFail();
        $this->assertSame('whole_life', $policy->type->value);
        $this->assertNull($policy->end_year);
        $this->assertSame('2.5000', $policy->annual_increase_pct);
        $this->assertSame(2026, $policy->coverage_as_of_year);
    }

    public function test_whole_life_policy_requires_the_coverage_as_of_year(): void
    {
        $plan = $this->plan();

        $this->postJson("/insurance-policy-plans/{$plan->id}/policies", [
            'name' => 'Whole Life', 'insured_name' => 'Bryan', 'type' => 'whole_life',
            'coverage_amount' => 80000, 'start_year' => 2016,
        ])->assertStatus(422);
    }

    public function test_switching_a_policy_type_clears_the_other_types_fields(): void
    {
        $plan = $this->plan();
        $policy = InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
            ->wholeLife(2.0, 2026)->create(['start_year' => 2016]);

        $this->put("/insurance-policies/{$policy->id}", [
            'name' => 'Now a term', 'insured_name' => 'Bryan', 'type' => 'term',
            'coverage_amount' => 250000, 'start_year' => 2026, 'end_year' => 2046,
            'annual_increase_pct' => 3, 'coverage_as_of_year' => 2026, // ignored for term
        ])->assertRedirect();

        $policy->refresh();
        $this->assertSame(2046, $policy->end_year);
        $this->assertNull($policy->annual_increase_pct);
        $this->assertNull($policy->coverage_as_of_year);
    }

    public function test_stale_whole_life_coverage_shows_the_update_nudge(): void
    {
        $plan = $this->plan();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
            ->wholeLife(2.0, now()->year - 2)->create(['start_year' => 2016]);

        $this->get('/insurance-policy-plans')
            ->assertOk()
            ->assertSee('coverage as of '.(now()->year - 2));
    }

    public function test_current_year_whole_life_coverage_shows_no_nudge(): void
    {
        $plan = $this->plan();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
            ->wholeLife(2.0)->create(['start_year' => 2016]);

        $this->get('/insurance-policy-plans')
            ->assertOk()
            ->assertDontSee('coverage as of');
    }

    public function test_deleting_a_plan_cascades_policies_and_detaches_scenarios(): void
    {
        $plan = $this->plan();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create();
        $scenario = InsuranceScenario::factory()->for($this->user)->create(['policy_plan_id' => $plan->id]);

        $this->delete("/insurance-policy-plans/{$plan->id}")->assertRedirect();

        $this->assertSame(0, InsurancePolicy::count());
        $this->assertNull($scenario->refresh()->policy_plan_id);
        $this->assertSame(1, InsuranceScenario::count());
    }

    public function test_foreign_plans_and_policies_are_not_accessible(): void
    {
        $foreignPlan = InsurancePolicyPlan::factory()->create();

        $this->put("/insurance-policy-plans/{$foreignPlan->id}", ['name' => 'X'])->assertNotFound();
        $this->delete("/insurance-policy-plans/{$foreignPlan->id}")->assertNotFound();
        $this->post("/insurance-policy-plans/{$foreignPlan->id}/policies", [
            'name' => 'X', 'insured_name' => 'X', 'coverage_amount' => 1,
            'start_year' => 2026, 'end_year' => 2030,
        ])->assertNotFound();

        // The index only lists the current user's plans
        $this->get('/insurance-policy-plans')->assertOk()->assertDontSee($foreignPlan->name);
    }
}
