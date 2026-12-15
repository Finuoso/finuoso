<?php

namespace Tests\Feature;

use App\Enums\HealthService;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthInsurancePageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function comparison(array $attributes = []): HealthComparison
    {
        return HealthComparison::factory()->for($this->user)->create($attributes);
    }

    public function test_with_no_comparison_the_overview_points_at_the_manage_screen(): void
    {
        $this->get('/health-insurance')
            ->assertOk()
            ->assertSee('No comparisons yet')
            ->assertSee(route('health-insurance.comparisons.index'), false)
            // Plans and Care need a comparison, so they render disabled.
            ->assertSee('nav-link disabled', false);
    }

    public function test_every_tab_shares_one_width(): void
    {
        $comparison = $this->comparison();

        foreach (['/health-insurance', "/health-insurance/{$comparison->id}/plans", "/health-insurance/{$comparison->id}/care", '/health-insurance/comparisons'] as $url) {
            $this->get($url)->assertOk()->assertSee('container-fluid container-cards', false);
        }
    }

    public function test_the_overview_falls_back_to_the_newest_plan_year(): void
    {
        $this->comparison(['name' => 'Last year', 'plan_year' => 2026]);
        $this->comparison(['name' => 'Next year', 'plan_year' => 2027]);

        $this->get('/health-insurance')->assertOk()->assertSeeInOrder(['Next year', 'Plan year 2027']);
    }

    public function test_the_switcher_keeps_you_on_the_tab_you_are_reading(): void
    {
        $this->comparison(['name' => 'One']);
        $other = $this->comparison(['name' => 'Two']);
        $first = HealthComparison::where('name', 'One')->first();

        $this->get("/health-insurance/{$first->id}/care")
            ->assertOk()
            ->assertSee(route('health-insurance.care', $other), false);
    }

    public function test_another_users_comparison_is_a_404_on_every_tab(): void
    {
        $theirs = HealthComparison::factory()->create();

        foreach (['', '/plans', '/care'] as $tab) {
            $this->get("/health-insurance/{$theirs->id}{$tab}")->assertNotFound();
        }
    }

    public function test_the_overview_ranks_plans_and_states_a_verdict(): void
    {
        $comparison = $this->comparison(['federal_rate_pct' => 0]);
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Sam']);
        HealthCareNeed::factory()->create([
            'member_id' => $member->id, 'service' => HealthService::Specialist, 'unit_cost' => 200,
            'low_count' => 0, 'medium_count' => 0, 'high_count' => 0,
        ]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Pricey', 'premium_per_period' => 300]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Cheap', 'premium_per_period' => 100]);

        $this->get("/health-insurance/{$comparison->id}")
            ->assertOk()
            ->assertSee('Cheap costs least in every year you estimated, and in the worst case too.')
            ->assertSee('Lowest')
            ->assertSee('How each total is reached')
            ->assertSee('id="healthSettingsModal"', false);
    }

    /**
     * Unanswered rates are asked about on the Overview, not read as 0%; the
     * prompt goes once both are set, a 0% state rate included.
     */
    public function test_the_overview_asks_for_unanswered_tax_rates(): void
    {
        $comparison = $this->comparison(['federal_rate_pct' => null, 'state_rate_pct' => null]);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('data-health-tax-prompt', false)
            ->assertSee('What are your federal and state income tax rates?')
            ->assertSee('tax rates not set');

        $comparison->update(['federal_rate_pct' => 22, 'state_rate_pct' => 0]);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertDontSee('data-health-tax-prompt', false)
            ->assertDontSee('tax rates not set')
            ->assertSee('22% federal');
    }

    public function test_an_hsa_plan_shows_what_is_carried_forward_and_its_warnings(): void
    {
        $comparison = $this->comparison(['plan_year' => 2026]);
        HealthMember::factory()->count(2)->create(['comparison_id' => $comparison->id]);
        HealthPlan::factory()->hdhp()->create([
            'comparison_id' => $comparison->id, 'name' => 'HSA plan',
            'deductible_individual' => 3000, 'deductible_family' => 5600, 'hsa_employee' => 9000,
        ]);

        $this->get("/health-insurance/{$comparison->id}")
            ->assertOk()
            ->assertSee('Left in the HSA, carried forward')
            ->assertSee('more than the 2026 family limit', false)
            ->assertSee('Rev. Proc. 2025-19');
    }

    public function test_the_overview_opens_the_break_even_chart_on_your_own_care(): void
    {
        $comparison = $this->comparison();
        [$alex, $sam] = HealthMember::factory()->count(2)->sequence(['name' => 'Alex', 'sort_order' => 0], ['name' => 'Sam', 'sort_order' => 1])
            ->create(['comparison_id' => $comparison->id]);
        $need = HealthCareNeed::factory()->create(['member_id' => $sam->id, 'name' => 'Therapy']);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Only plan']);

        $response = $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('If your care costs more, or less')
            ->assertSee('data-help="health-insurance-break-even"', false)
            ->assertSee('Only plan costs least however much care is billed.')
            // Above the chart only what a view holds fixed, and the default
            // view holds nothing, so its intro is there but hidden.
            ->assertSee('data-curve-intro  hidden', false)
            ->assertDontSee('Along the bottom', false)
            ->assertSee('Everyone&#039;s care', false)
            // Only someone who expects covered care has care of their own to walk.
            ->assertSee('value="care:'.$sam->id.'"', false)
            ->assertDontSee('value="care:'.$alex->id.'"', false)
            ->assertSee('value="need:'.$need->id.'"', false)
            ->assertSee('Sam · Therapy');

        preg_match('/data-curve="([^"]+)"/', $response->getContent(), $match);
        $curve = json_decode(html_entity_decode($match[1]), true);
        $this->assertSame('care', $curve['driver']);
        $this->assertSame('Only plan', $curve['series'][0]['name']);
        $this->assertSame(['low', 'medium', 'high'], array_keys($curve['markers'][array_key_first($curve['markers'])]));
    }

    public function test_the_break_even_chart_carries_its_reach_and_the_saved_scale(): void
    {
        $comparison = $this->comparison();
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        HealthCareNeed::factory()->create(['member_id' => $member->id]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);

        $response = $this->get("/health-insurance/{$comparison->id}")->assertOk();
        preg_match('/data-curve="([^"]+)"/', $response->getContent(), $match);
        $reaches = json_decode(html_entity_decode($match[1]), true)['reaches'];
        $this->assertNotEmpty($reaches);
        // Rendered at the top of the ladder, so the handle is placed before
        // the module runs (the range-input rule).
        $top = count($reaches) - 1;
        $response->assertSee('id="healthCurveReach"', false)
            ->assertSee('max="'.$top.'" step="1" value="'.$top.'"', false)
            // Log until the reader says otherwise: it shows both ends at once.
            ->assertSee('<option value="log" selected>', false);

        $this->putJson(route('settings.view-preference.update'), ['key' => 'health.curve_scale', 'value' => 'linear'])->assertOk();
        $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('<option value="linear" selected>', false);
    }

    public function test_the_other_curves_are_fetched_by_what_grows(): void
    {
        $comparison = $this->comparison();
        [$alex, $sam] = HealthMember::factory()->count(2)->create(['comparison_id' => $comparison->id]);
        $need = HealthCareNeed::factory()->create(['member_id' => $sam->id, 'service' => HealthService::MentalOutpatient]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);
        $url = route('health-insurance.curve', $comparison);

        $this->getJson("{$url}?driver=bill&member={$alex->id}&base=medium&service=imaging")->assertOk()
            ->assertJsonPath('driver', 'bill')
            ->assertJsonPath('origin', 'Your Medium year')
            ->assertJsonPath('noun', "of extra care on {$alex->name}");
        $this->getJson("{$url}?driver=need&need={$need->id}")->assertOk()
            ->assertJsonPath('unit', 'count')
            ->assertJsonPath('noun', 'session');
        $this->getJson("{$url}?driver=care&member={$sam->id}")->assertOk()->assertJsonPath('unit', 'money');
        // Alex expects no care, so there is none of theirs to walk.
        $this->getJson("{$url}?driver=care&member={$alex->id}")->assertNotFound();

        $this->getJson("{$url}?driver=bill&service=dental")->assertUnprocessable();
        $this->getJson("{$url}?driver=need")->assertUnprocessable();
    }

    public function test_a_curve_cannot_reach_into_another_comparison(): void
    {
        $comparison = $this->comparison();
        HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);
        $other = $this->comparison(['name' => 'Other']);
        $stranger = HealthMember::factory()->create(['comparison_id' => $other->id]);
        $strangersNeed = HealthCareNeed::factory()->create(['member_id' => $stranger->id]);
        $url = route('health-insurance.curve', $comparison);

        $this->getJson("{$url}?driver=bill&member={$stranger->id}")->assertNotFound();
        $this->getJson("{$url}?driver=need&need={$strangersNeed->id}")->assertNotFound();

        $theirs = HealthComparison::factory()->for(User::factory())->create();
        $this->getJson(route('health-insurance.curve', $theirs).'?driver=bill')->assertNotFound();
    }

    public function test_with_no_care_to_walk_the_chart_opens_on_one_bill_and_nobody_gets_none(): void
    {
        $comparison = $this->comparison();
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()->assertDontSee('id="healthCurveChart"', false);

        HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        $response = $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('id="healthCurveChart"', false)
            ->assertDontSee('optgroup label="Your care"', false)
            ->assertSee('<option value="bill" selected>', false);

        preg_match('/data-curve="([^"]+)"/', $response->getContent(), $match);
        $this->assertSame('bill', json_decode(html_entity_decode($match[1]), true)['driver']);
    }

    public function test_the_overview_answers_each_what_if_only_once_there_is_one(): void
    {
        $comparison = $this->comparison();
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Sam']);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Only plan']);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()->assertDontSee('If something happens');

        HealthScenario::factory()->create(['member_id' => $member->id, 'name' => 'A broken arm']);
        $response = $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('If something happens')
            ->assertSee('A broken arm')
            ->assertSee('Sam ·', false)
            ->assertSee('A broken arm: $', false);

        preg_match('/data-scenarios="([^"]+)"/', $response->getContent(), $match);
        $payload = json_decode(html_entity_decode($match[1]), true);
        $this->assertSame(['low', 'medium', 'high'], array_keys($payload['events'][0]['levels']));
    }

    public function test_the_simulation_runs_on_request_and_keeps_its_answer(): void
    {
        $comparison = $this->comparison();
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        HealthCareNeed::factory()->create(['member_id' => $member->id]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Only plan']);
        config(['finuoso.health.simulation.trials' => 50]);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('Over many possible years')
            ->assertSee('Simulate 50 years')
            ->assertSee('data-simulation-result hidden', false);

        $url = route('health-insurance.simulation', $comparison);
        $first = $this->getJson($url)->assertOk()
            ->assertJsonPath('trials', 50)
            ->assertJsonPath('plans.0.name', 'Only plan')
            ->assertJsonPath('plans.0.wins', 1)
            ->json();
        $this->assertStringStartsWith('Across 50 simulated years, Only plan costs', $first['summary']);
        $this->assertSame($first, $this->getJson($url)->json());

        $theirs = HealthComparison::factory()->for(User::factory())->create();
        $this->getJson(route('health-insurance.simulation', $theirs))->assertNotFound();
    }

    public function test_the_simulation_says_when_it_is_being_asked_too_often(): void
    {
        $comparison = $this->comparison();
        HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);
        config(['finuoso.health.simulation.trials' => 10, 'finuoso.limits.simulation_per_minute' => 1]);
        $url = route('health-insurance.simulation', $comparison);

        $this->getJson($url)->assertOk();
        $this->getJson($url)->assertStatus(429)
            ->assertJsonPath('message', 'That is as fast as this can be worked out — give it a moment and try again.');
    }

    public function test_the_multi_year_chart_appears_only_beside_an_hsa(): void
    {
        $comparison = $this->comparison(['hsa_allocation' => ['stocks' => 60, 'bonds' => 40, 'cash' => 0]]);
        HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);

        $this->get("/health-insurance/{$comparison->id}")->assertOk()->assertDontSee('id="healthOutlayChart"', false);

        HealthPlan::factory()->hdhp()->create(['comparison_id' => $comparison->id, 'hsa_employer' => 1000]);
        $this->get("/health-insurance/{$comparison->id}")->assertOk()
            ->assertSee('Over the years, with the HSA invested')
            ->assertSee('id="healthOutlayChart"', false)
            ->assertSee('60/40/0 stocks/bonds/cash mix', false)
            // The mix is edited in the Settings modal, filled with what is stored.
            ->assertSee('name="hsa_allocation[stocks]"', false);
    }

    public function test_the_plans_tab_lists_only_the_rows_that_differ_from_the_default(): void
    {
        $comparison = $this->comparison();
        HealthPlan::factory()->create([
            'comparison_id' => $comparison->id, 'name' => 'Copay plan',
            'benefits' => ['specialist' => ['rule' => 'copay', 'copay' => 40]],
        ]);

        $this->get("/health-insurance/{$comparison->id}/plans")
            ->assertOk()
            ->assertSee('Specialist visit')
            ->assertSee('$40 copay')
            ->assertDontSee('Imaging (CT, MRI, PET)</th>', false);
    }

    public function test_the_care_tab_groups_needs_by_person_with_count_cells(): void
    {
        $comparison = $this->comparison();
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Robin']);
        $need = HealthCareNeed::factory()->create(['member_id' => $member->id, 'name' => 'Allergist']);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);

        $this->get("/health-insurance/{$comparison->id}/care")
            ->assertOk()
            ->assertSee('Robin')
            ->assertSee('Allergist')
            ->assertSee('data-health-results', false)
            ->assertSee(route('health-insurance.needs.counts', $need), false)
            ->assertSee('Self-only coverage');
    }

    public function test_the_care_tab_splits_the_cost_by_person_for_a_household(): void
    {
        $comparison = $this->comparison();
        HealthPlan::factory()->create(['comparison_id' => $comparison->id]);
        HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Robin']);

        $this->get("/health-insurance/{$comparison->id}/care")->assertOk()->assertDontSee('id="healthPeopleChart"', false);

        HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Sky']);
        $this->get("/health-insurance/{$comparison->id}/care")->assertOk()
            ->assertSee('Who the cost falls on')
            ->assertSee('id="healthPeopleChart"', false);
    }

    public function test_the_navbar_links_the_planner(): void
    {
        $this->get('/dashboard')->assertOk()->assertSee(route('health-insurance.index'), false);
    }
}
