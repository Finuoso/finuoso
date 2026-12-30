<?php

namespace Tests\Feature;

use App\Enums\InsuranceLineItemKind;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuranceYearOverride;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\Situation;
use App\Models\User;
use App\Services\InsuranceNeedsProjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LifeInsurancePageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function scenario(array $attributes = []): InsuranceScenario
    {
        return InsuranceScenario::factory()->for($this->user)->create(
            $attributes + ['insured_id' => $this->insured()->id],
        );
    }

    /** The household's default insured — reused so policies and scenarios match. */
    private function insured(string $name = 'Bryan'): InsuredPerson
    {
        return InsuredPerson::query()->firstOrCreate(['user_id' => $this->user->id, 'name' => $name]);
    }

    public function test_page_prompts_for_scenario_when_none_exists(): void
    {
        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('Life Insurance Planner')
            ->assertSee('Create a scenario')
            // The switcher still renders with nothing to switch to, because its
            // last item is now the only way to create the first scenario.
            ->assertSee('No scenarios yet')
            ->assertSee(route('insurance.scenarios.index'), false);
    }

    // ------------------------------------------------------------ manage screen

    /**
     * Every scenario side by side, so they can be compared without switching —
     * stats only, since the chart is what the Overview tab is for.
     */
    public function test_manage_screen_lists_every_scenario_with_its_headline_figures(): void
    {
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Current coverage']);
        $first = $this->scenario(['name' => 'If Bryan dies', 'policy_plan_id' => $plan->id]);
        $this->scenario(['name' => 'If Partner dies', 'policy_plan_id' => null]);
        InsuranceLineItem::factory()->for($this->user)->for($first, 'scenario')
            ->costAtDeath()->create(['base_amount' => 500000, 'growth_pct' => 0]);

        $this->get(route('insurance.scenarios.index'))
            ->assertOk()
            ->assertSee('If Bryan dies')
            ->assertSee('If Partner dies')
            ->assertSee('Needed today')
            ->assertSee('Coverage gap today')
            ->assertSee('$500,000.00')
            // The scenario with no active plan reads as the baseline, not as broken.
            ->assertSee('No coverage')
            ->assertSee('Add Scenario')
            ->assertSee('Edit')
            // Stats only: no chart on this screen, at any scenario count.
            ->assertDontSee('id="coverageChart"', false);
    }

    /**
     * The planner summarizes the need by kind and compares every plan that
     * covers this scenario's insured, and links to both drill-downs. The
     * per-year detail is the needs page's job and the individual policies are
     * the plans page's.
     */
    public function test_page_renders_need_composition_and_every_plan(): void
    {
        $active = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Current coverage']);
        $quote = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Quote 20yr']);
        $scenario = $this->scenario(['policy_plan_id' => $active->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['name' => 'Annual Expenses']);
        foreach ([$active, $quote] as $plan) {
            InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
                ->create(['name' => 'Employer Group Term', 'insured_id' => $this->insured()->id]);
        }

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee($scenario->name)
            ->assertSee('What makes up the need')
            ->assertSee('Ongoing costs (cumulative)')
            ->assertSee('Insurance needed today')
            ->assertSee(route('life-insurance.needs', $scenario), false)
            ->assertSee(route('insurance.plans.index', $scenario), false)
            // Every plan covering Bryan is compared, not just the active one,
            // and the active one is the one Outlook speaks for.
            ->assertSee('Current coverage')
            ->assertSee('Quote 20yr')
            ->assertSee('Coverage on <strong>Bryan</strong>', false)
            ->assertSee('Coverage Plans')
            // The 41-column grid and the individual policies both moved out.
            ->assertDontSee('insurance-grid', false)
            ->assertDontSee('Annual Expenses')
            ->assertDontSee('Employer Group Term');
    }

    /**
     * No active plan is the "No coverage" baseline — a choice, not a gap in the
     * data — so it reads as one, and it carries the Active badge itself.
     */
    public function test_planner_reports_no_coverage_as_the_baseline(): void
    {
        $scenario = $this->scenario(['policy_plan_id' => null]);
        $quote = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Quote 20yr']);
        InsurancePolicy::factory()->for($this->user)->for($quote, 'plan')
            ->create(['insured_id' => $this->insured()->id]);

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('baseline, so the gap above is your')
            ->assertSeeInOrder(['No coverage', 'baseline', 'Active'])
            ->assertSee('Quote 20yr');
    }

    /** Making the baseline active clears the scenario's plan rather than 422ing. */
    public function test_the_no_coverage_baseline_can_be_made_active(): void
    {
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = $this->scenario(['policy_plan_id' => $plan->id]);

        $this->post(route('insurance.scenarios.plan', $scenario), ['policy_plan_id' => ''])
            ->assertRedirect();

        $this->assertNull($scenario->fresh()->policy_plan_id);
    }

    // -------------------------------------------------------------- the insured

    /**
     * The rule the whole insured link exists for: a scenario is one person's
     * death, so a policy on somebody else is not coverage against it.
     */
    public function test_only_policies_on_the_scenarios_insured_count_as_coverage(): void
    {
        $bryan = $this->insured();
        $partner = $this->insured('Partner');
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Household coverage']);
        $scenario = $this->scenario(['policy_plan_id' => $plan->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 500000, 'growth_pct' => 0]);

        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $bryan->id, 'coverage_amount' => 100000, 'type' => 'term',
            'start_year' => $scenario->start_year, 'end_year' => $scenario->end_year,
        ]);
        // Written on the partner, in the very same plan: must not count here.
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $partner->id, 'coverage_amount' => 900000, 'type' => 'term',
            'start_year' => $scenario->start_year, 'end_year' => $scenario->end_year,
        ]);

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('$100,000.00')
            ->assertDontSee('$1,000,000.00');
    }

    /**
     * A plan holding nothing for this insured is listed at zero but draws no
     * line: absent from the chart, present in the list. It has to be listed,
     * because such a plan can be the *active* one and its Active badge needs a
     * row to sit on — but plotting a flat zero series would be noise.
     */
    public function test_a_plan_with_nothing_for_the_insured_is_listed_but_draws_no_series(): void
    {
        $covering = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Covers Bryan']);
        $elsewhere = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Partner only']);
        $scenario = $this->scenario(['policy_plan_id' => $covering->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->costAtDeath()->create();

        InsurancePolicy::factory()->for($this->user)->for($covering, 'plan')
            ->create(['insured_id' => $this->insured()->id]);
        InsurancePolicy::factory()->for($this->user)->for($elsewhere, 'plan')
            ->create(['insured_id' => $this->insured('Partner')->id]);

        $response = $this->get('/life-insurance')->assertOk();

        $response->assertSee('Covers Bryan');
        // Listed, with the reason it contributes nothing.
        $response->assertSee('Partner only');
        $response->assertSee('no policies on Bryan');

        // But absent from the chart payload — the plan surrendered its slot, and
        // the payload is filtered server-side so it never ships a zeros-array.
        $payload = Str::after($response->getContent(), 'drawChart(');
        $this->assertStringContainsString('Covers Bryan', $payload);
        $this->assertStringNotContainsString('Partner only', $payload);
    }

    public function test_scenario_without_an_insured_prompts_instead_of_showing_coverage(): void
    {
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)
            ->create(['insured_id' => null, 'policy_plan_id' => $plan->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->costAtDeath()->create();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create();

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('No insured assigned')
            // The need is insured-agnostic, so it still computes and still shows.
            ->assertSee('Insurance needed today');
    }

    public function test_scenario_stores_a_new_insured_by_name_and_reuses_an_existing_one(): void
    {
        $this->post('/insurance-scenarios', [
            'name' => 'If Dana dies', 'insured_name' => 'Dana',
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertRedirect();

        $dana = InsuredPerson::where('user_id', $this->user->id)->where('name', 'Dana')->firstOrFail();
        $this->assertSame($dana->id, InsuranceScenario::firstOrFail()->insured_id);

        // Same person, differently cased — must not become a second record, or
        // the scenario and the policies would stop matching.
        $this->post('/insurance-scenarios', [
            'name' => 'If Dana dies again', 'insured_name' => 'dana',
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertRedirect();

        $this->assertSame(1, InsuredPerson::where('user_id', $this->user->id)->count());
    }

    /** The picker's "Someone else…" sentinel must not reach the integer rule. */
    public function test_new_person_sentinel_is_accepted_alongside_a_name(): void
    {
        $this->post('/insurance-scenarios', [
            'name' => 'If Dana dies', 'insured_id' => '__new', 'insured_name' => 'Dana',
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Dana', InsuranceScenario::firstOrFail()->insured->name);
    }

    public function test_scenario_requires_an_insured(): void
    {
        $this->postJson('/insurance-scenarios', [
            'name' => 'Nameless', 'start_year' => 2026, 'end_year' => 2048,
        ])->assertStatus(422)->assertJsonValidationErrors('insured_id');
    }

    public function test_a_foreign_insured_cannot_be_assigned(): void
    {
        $foreign = InsuredPerson::factory()->create();

        $this->postJson('/insurance-scenarios', [
            'name' => 'Borrowed', 'insured_id' => $foreign->id,
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertStatus(422)->assertJsonValidationErrors('insured_id');
    }

    public function test_plans_page_makes_a_plan_active_for_the_scenario(): void
    {
        $scenario = $this->scenario(['policy_plan_id' => null]);
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Current coverage']);

        $url = route('insurance.plans.index', $scenario);
        $this->get($url)->assertOk()
            ->assertSee('Make active')
            // The header rides along; the chart does not — it is the Overview's.
            ->assertSee($scenario->name)
            ->assertDontSee('id="coverageChart"', false)
            // With no plan active, the baseline holds the Active badge.
            ->assertSeeInOrder(['No coverage', 'Active'], false);

        $this->from($url)->post("/insurance-scenarios/{$scenario->id}/policy-plan", ['policy_plan_id' => $plan->id])
            ->assertRedirect($url);
        $this->assertSame($plan->id, $scenario->refresh()->policy_plan_id);

        $this->get($url)->assertOk()->assertSee('Active');
    }

    /**
     * A user's first plan is what they hold, so creating it adopts it — the
     * planner reporting a full gap until you find "Make active" is not intuitive.
     * A later plan must not repoint, since by then a null policy_plan_id is the
     * deliberate "No coverage" choice rather than an unanswered question.
     */
    public function test_the_first_plan_becomes_active_but_a_later_one_does_not(): void
    {
        $scenario = $this->scenario(['policy_plan_id' => null]);

        $this->post('/insurance-policy-plans', ['name' => 'Current coverage', 'scenario_id' => $scenario->id]);
        $first = InsurancePolicyPlan::where('name', 'Current coverage')->sole();
        $this->assertSame($first->id, $scenario->refresh()->policy_plan_id);

        // Park it back on the baseline, then add a quote to compare.
        $scenario->update(['policy_plan_id' => null]);
        $this->post('/insurance-policy-plans', ['name' => 'Quote 20yr', 'scenario_id' => $scenario->id]);

        $this->assertNull($scenario->refresh()->policy_plan_id);
    }

    public function test_page_embeds_the_coverage_chart_and_its_payload(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['base_amount' => 10000, 'growth_pct' => 0]);

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('Coverage vs. Need')
            ->assertSee('id="coverageChart"', false)
            // @js emits JSON.parse('…') with the quotes escaped, so assert on that
            // form — plain "insurance_needed" used to match the grid's data-total
            // attribute instead, which now lives on the needs page.
            ->assertSee('drawChart(JSON.parse(', false)
            ->assertSee('\\u0022insurance_needed\\u0022', false)
            ->assertSee('renderInsuranceChart', false);
    }

    public function test_needs_page_renders_the_full_grid(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['name' => 'Annual Expenses']);

        $this->get(route('life-insurance.needs', $scenario))
            ->assertOk()
            ->assertSee('Needs Analysis')
            ->assertSee('Annual Expenses')
            ->assertSee('insurance-grid', false)
            ->assertSee('2030')
            ->assertSee('Add Line Item')
            // On a phone the header's two adds fold into one Add and a chooser, and
            // the explain link keeps only its ? (the action chooser rule).
            ->assertSee('data-bs-target="#needsAddChooser"', false)
            ->assertSee('data-chooser-action="Add common items"', false)
            ->assertSee('explain-link-collapse-md', false)
            // The tab strip carries the trip back, so the card header does not.
            ->assertSee(route('life-insurance.index', $scenario), false)
            ->assertDontSee('data-summary=', false);
    }

    /**
     * A projected year and the tracking worksheet's ledger ghost draw the same
     * shape — a figure as a placeholder over an empty box — and mean opposite
     * things: this one is the value in force and is only ever *overridden*,
     * that one is an offer standing outside the sheet until its ✓ accepts it.
     * They shared the has-ghost class and its italic stylesheet rule until they
     * were split apart, which is the one thing this pins. The other half is in
     * TrackingGhostTest.
     */
    public function test_projected_years_carry_their_own_class_and_an_override_marks_itself(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['base_amount' => 10000, 'growth_pct' => 0]);

        $response = $this->get(route('life-insurance.needs', $scenario))
            ->assertOk()
            ->assertSee('currency-input projected', false)
            ->assertDontSee('has-ghost', false);

        // Every year is projected until one is overridden, and only that one
        // changes: .override is the marker for a figure the user typed.
        $this->assertSame(5, substr_count($response->getContent(), 'currency-input projected'));

        $this->putJson("/insurance-line-items/{$item->id}/overrides/2028", ['amount' => 500])->assertOk();

        $response = $this->get(route('life-insurance.needs', $scenario))
            ->assertOk()
            ->assertSee('currency-input override', false)
            ->assertDontSee('has-ghost', false);

        $this->assertSame(4, substr_count($response->getContent(), 'currency-input projected'));
    }

    /**
     * Kind decides both the sign of a figure and whether it is charged once or
     * every remaining year, so the picker explains the selected one rather than
     * describing all five at once. The copy has to reach the browser as data on
     * the options — syncItemFields() reads it from there — so a kind whose
     * description never rendered would leave the help text blank on selection,
     * which nothing else would catch.
     */
    public function test_kind_picker_carries_a_description_and_effect_for_every_kind(): void
    {
        $scenario = $this->scenario();

        $response = $this->get(route('life-insurance.needs', $scenario))->assertOk();

        foreach (InsuranceLineItemKind::cases() as $kind) {
            $response->assertSee('data-description="'.e($kind->description()).'"', false);
            $response->assertSee('data-effect="'.e($kind->effect()).'"', false);
        }

        // The kind a new item opens on is rendered under the picker, so the
        // modal is never briefly describing a kind other than its selection.
        $response->assertSee(InsuranceLineItemKind::CostAtDeath->description(), false);
        $response->assertSee('id="itemKindHelp"', false);
        $response->assertSee('id="itemKindEffect"', false);
    }

    /**
     * The five flexible fields say so. Interest APR and Monthly payment are the
     * ones that matter — "both blank" is a meaningful state (carry the balance
     * flat), and a bold label with no marker reads as required.
     */
    public function test_the_optional_line_item_fields_are_marked_optional(): void
    {
        $scenario = $this->scenario();

        $response = $this->get(route('life-insurance.needs', $scenario))->assertOk();

        foreach (['itemGrowth', 'itemApr', 'itemMonthly', 'itemLink', 'itemNote'] as $field) {
            $this->assertMatchesRegularExpression(
                '/for="'.$field.'">[^<]*<span class="text-muted fw-normal">\(optional\)<\/span>/',
                $response->getContent(),
                "{$field} is not marked optional",
            );
        }
    }

    /** A row added in the grid opens at the guided setup's 3%/yr, not 0%. */
    public function test_a_new_line_item_opens_at_three_percent_growth(): void
    {
        $scenario = $this->scenario();

        $content = $this->get(route('life-insurance.needs', $scenario))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/id="itemGrowth" name="growth_pct" value="3"\s+data-default="3"/', $content);
        $this->assertStringContainsString('growthField.value = isEdit ? t.dataset.growth : growthField.dataset.default;', $content);
    }

    /**
     * Every note icon on these screens opens a popover that shows the note and
     * hands off to the record's own edit modal. Two halves are pinned here: the
     * trigger opts in and carries its text as data (a `title` would come back as
     * the popover's *header*), and `data-note-edit` names an id that is actually
     * on the page — a selector pointing at nothing is a dead Edit button, and
     * nothing else would catch it.
     */
    public function test_note_icons_carry_their_text_and_a_live_edit_target(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030, 'note' => 'Worst case']);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['name' => 'Annual Expenses', 'note' => 'Excludes the mortgage']);
        InsuranceYearOverride::factory()->for($this->user)->for($item, 'lineItem')
            ->create(['year' => 2027, 'note' => 'College starts']);

        $plan = InsurancePolicyPlan::factory()->for($this->user)
            ->create(['name' => 'Current coverage', 'note' => 'Through work']);
        $policy = InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')
            ->create(['name' => 'Group term', 'note' => 'Ends at retirement']);

        // The needs grid: a cell note on its button, and the line item's badge
        // outside the name button — a nested <button> would be invalid markup and
        // the item modal's toggle would swallow its click.
        $this->get(route('life-insurance.needs', $scenario))
            ->assertOk()
            ->assertSee('data-note="College starts"', false)
            ->assertSee('id="itemBtn'.$item->id.'"', false)
            ->assertSeeInOrder([
                '</button>',
                'data-note-edit="#itemBtn'.$item->id.'"',
            ], false)
            ->assertDontSee('title="Excludes the mortgage"', false);

        $this->get(route('insurance.plans.index', $scenario))
            ->assertOk()
            ->assertSee('data-note-edit="#editPlan'.$plan->id.'"', false)
            ->assertSee('id="editPlan'.$plan->id.'"', false)
            ->assertSee('data-note-edit="#editPolicy'.$policy->id.'"', false)
            ->assertSee('id="editPolicy'.$policy->id.'"', false)
            ->assertDontSee('title="Through work"', false);

        $this->get(route('insurance.scenarios.index'))
            ->assertOk()
            ->assertSee('data-note="Worst case"', false)
            ->assertSee('data-note-edit="#editScenario'.$scenario->id.'"', false)
            ->assertSee('id="editScenario'.$scenario->id.'"', false)
            ->assertDontSee('title="Worst case"', false);
    }

    // ------------------------------------------------------ the coverage cliff

    /**
     * The gap this feature closes: cover that meets the need this year and
     * stops meeting it later used to report as plainly "Covered" on every
     * surface, with the fact visible only in a column four cards down the page.
     */
    public function test_outlook_reports_the_year_cover_stops_keeping_up(): void
    {
        $year = (int) now()->year;
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create(['name' => 'Current coverage']);
        $scenario = $this->scenario([
            'name' => 'If Bryan dies', 'start_year' => $year, 'end_year' => $year + 5,
            'policy_plan_id' => $plan->id,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'name' => 'Term 20', 'insured_id' => $this->insured()->id,
            'coverage_amount' => 100000, 'start_year' => $year, 'end_year' => $year + 2,
        ]);

        $this->get('/life-insurance')
            ->assertOk()
            // The tile gives its slot to the live question ...
            ->assertSee('Underinsured from (cover stops keeping up)')
            ->assertSee((string) ($year + 3))
            ->assertDontSee('Self-insured from (need reaches $0)')
            // ... and the sentence carries the working, including the figure to
            // buy against, which is never today's gap in this case.
            ->assertSee('Covered today, but your cover falls short from')
            ->assertSee('$100,000.00');
    }

    /**
     * The complement, and the reason the tile falls back rather than being
     * replaced: with no cliff, "when can I stop paying premiums?" is the useful
     * question and the self-insured year is its answer.
     */
    public function test_outlook_keeps_the_self_insured_tile_when_nothing_runs_out(): void
    {
        $year = (int) now()->year;
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = $this->scenario([
            'start_year' => $year, 'end_year' => $year + 5, 'policy_plan_id' => $plan->id,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $this->insured()->id, 'coverage_amount' => 100000,
            'start_year' => $year, 'end_year' => $year + 30,
        ]);

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('Self-insured from (need reaches $0)')
            ->assertDontSee('Underinsured from (cover stops keeping up)')
            ->assertDontSee('your cover falls short from');
    }

    /**
     * No needs and no policies is a scenario nobody has described yet. Its gap
     * is $0 only because nothing is entered, so neither the Outlook, the
     * coverage table nor the manage screen may call it covered or name a
     * self-insured year — it used to read "Covered" and "Self-insured from 2027".
     */
    public function test_an_empty_scenario_is_not_set_up_rather_than_covered(): void
    {
        $year = (int) now()->year;
        $this->scenario(['start_year' => $year + 1, 'end_year' => $year + 20, 'policy_plan_id' => null]);

        foreach (['/life-insurance', route('insurance.scenarios.index')] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('Covered')
                ->assertDontSee((string) ($year + 1).'</div>', false)
                ->assertSee('Coverage gap today');
        }

        $this->get('/life-insurance')
            ->assertSee('add needs to compute it')
            // The baseline row's "covers the need" column has nothing to claim either.
            ->assertDontSee('through '.($year + 20));
        $this->get(route('insurance.scenarios.index'))->assertSee('no needs yet');
    }

    /** The manage screen takes the same fall-back; it is the same four figures. */
    public function test_manage_screen_reports_the_cliff_too(): void
    {
        $year = (int) now()->year;
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = $this->scenario([
            'start_year' => $year, 'end_year' => $year + 5, 'policy_plan_id' => $plan->id,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $this->insured()->id, 'coverage_amount' => 100000,
            'start_year' => $year, 'end_year' => $year + 2,
        ]);

        $this->get(route('insurance.scenarios.index'))
            ->assertOk()
            ->assertSee('Underinsured from')
            ->assertDontSee('Self-insured from');
    }

    /**
     * The three screens are one surface, so they are tabs: the strip renders on
     * all of them with the right one marked current, and the summary belongs to
     * the Overview alone — the other two are for editing, and you flip back to
     * see what an edit did rather than scrolling past the numbers every time.
     */
    public function test_the_three_screens_render_as_tabs_and_only_the_overview_summarises(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['name' => 'Annual Expenses']);

        $this->get('/life-insurance')
            ->assertOk()
            ->assertSee('nav-tabs', false)
            ->assertSeeInOrder(['id="outlook"', 'id="coverageChart"', 'What makes up the need'], false);

        foreach ([route('life-insurance.needs', $scenario), route('insurance.plans.index', $scenario)] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('nav-tabs', false)
                ->assertSee('Needs Analysis')
                ->assertSee('Coverage Plans')
                // No summary, no back-link, no "Results ↓" jump.
                ->assertDontSee('id="outlook"', false)
                ->assertDontSee('id="coverageChart"', false)
                ->assertDontSee('href="#outlook"', false)
                ->assertDontSee('&larr; Overview', false);
        }
    }

    /** Needs Analysis is the one tab whose route requires a scenario. */
    public function test_the_needs_tab_is_disabled_when_there_is_no_scenario(): void
    {
        $this->get(route('insurance.plans.index'))
            ->assertOk()
            ->assertSee('nav-tabs', false)
            ->assertSee('No scenarios yet')
            ->assertSee('nav-link disabled', false);
    }

    public function test_needs_page_rejects_a_foreign_scenario(): void
    {
        $other = InsuranceScenario::factory()->for(User::factory())->create();

        $this->get(route('life-insurance.needs', $other))->assertNotFound();
    }

    public function test_scenario_selects_and_clears_its_policy_plan(): void
    {
        $scenario = $this->scenario();
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();

        $this->from("/life-insurance/{$scenario->id}")
            ->post("/insurance-scenarios/{$scenario->id}/policy-plan", ['policy_plan_id' => $plan->id])
            ->assertRedirect("/life-insurance/{$scenario->id}");
        $this->assertSame($plan->id, $scenario->refresh()->policy_plan_id);

        $this->post("/insurance-scenarios/{$scenario->id}/policy-plan", ['policy_plan_id' => null])
            ->assertRedirect();
        $this->assertNull($scenario->refresh()->policy_plan_id);
    }

    public function test_scenario_cannot_select_a_foreign_policy_plan(): void
    {
        $scenario = $this->scenario();
        $foreignPlan = InsurancePolicyPlan::factory()->create();

        $this->postJson("/insurance-scenarios/{$scenario->id}/policy-plan", ['policy_plan_id' => $foreignPlan->id])
            ->assertStatus(422);
    }

    public function test_scenario_crud(): void
    {
        $this->post('/insurance-scenarios', [
            'name' => 'If Bryan dies', 'insured_name' => 'Bryan',
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertRedirect();

        $scenario = InsuranceScenario::firstOrFail();
        $this->assertSame($this->user->id, $scenario->user_id);

        // Edit and Remove are reached from the manage screen, so a rename returns
        // there rather than bouncing into the scenario, and a delete lands on the
        // list rather than on whichever scenario happens to be first.
        $manage = route('insurance.scenarios.index');
        $this->from($manage)->put("/insurance-scenarios/{$scenario->id}", [
            'name' => 'If Bryan dies', 'insured_id' => $scenario->insured_id,
            'start_year' => 2026, 'end_year' => 2050,
        ])->assertRedirect($manage);
        $this->assertSame(2050, $scenario->refresh()->end_year);

        $this->delete("/insurance-scenarios/{$scenario->id}")->assertRedirect($manage);
        $this->assertSame(0, InsuranceScenario::count());
    }

    public function test_scenario_name_must_be_unique_per_user(): void
    {
        $this->scenario(['name' => 'If Bryan dies']);

        $this->postJson('/insurance-scenarios', [
            'name' => 'If Bryan dies', 'insured_name' => 'Bryan',
            'start_year' => 2026, 'end_year' => 2048,
        ])->assertStatus(422);
    }

    public function test_scenario_horizon_is_validated(): void
    {
        $this->postJson('/insurance-scenarios', [
            'name' => 'Backwards', 'insured_name' => 'Bryan', 'start_year' => 2030, 'end_year' => 2026,
        ])->assertStatus(422);

        $this->postJson('/insurance-scenarios', [
            'name' => 'Too long', 'insured_name' => 'Bryan', 'start_year' => 2026, 'end_year' => 2090,
        ])->assertStatus(422);
    }

    public function test_deleting_a_scenario_cascades_to_children_but_keeps_policy_plans(): void
    {
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = $this->scenario(['policy_plan_id' => $plan->id]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->create();
        InsuranceYearOverride::factory()->for($this->user)->for($item, 'lineItem')->create();
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create();

        $this->delete("/insurance-scenarios/{$scenario->id}")->assertRedirect();

        $this->assertSame(0, InsuranceLineItem::count());
        $this->assertSame(0, InsuranceYearOverride::count());
        // The plan is independent of the scenario and survives with its policies
        $this->assertSame(1, InsurancePolicyPlan::count());
        $this->assertSame(1, InsurancePolicy::count());
    }

    public function test_line_item_crud(): void
    {
        $scenario = $this->scenario();
        // Line items are only edited from the grid, so a save returns there
        // rather than bouncing back to the Overview. No fragment: the grid is
        // the top of its own tab.
        $grid = "/life-insurance/{$scenario->id}/needs";

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Final Expenses', 'kind' => 'cost_at_death',
            'base_amount' => 14000, 'growth_pct' => 2,
        ])->assertRedirect($grid);

        $item = InsuranceLineItem::firstOrFail();
        $this->assertSame($this->user->id, $item->user_id);

        $this->put("/insurance-line-items/{$item->id}", [
            'name' => 'Final Expenses', 'kind' => 'cost_at_death',
            'base_amount' => 15000, 'growth_pct' => 2.5,
        ])->assertRedirect($grid);
        $this->assertSame('15000.00', $item->refresh()->base_amount);

        $this->delete("/insurance-line-items/{$item->id}")->assertRedirect();
        $this->assertSame(0, InsuranceLineItem::count());
    }

    // --- Row order: dragged within a kind's section, never typed. ---

    /** @return list<string> the section's names in grid order */
    private function sectionNames(InsuranceScenario $scenario, InsuranceLineItemKind $kind): array
    {
        return InsuranceLineItem::where('scenario_id', $scenario->id)->where('kind', $kind)
            ->orderBy('sort_order')->pluck('name')->all();
    }

    private function lineItem(InsuranceScenario $scenario, string $name, InsuranceLineItemKind $kind, int $position): InsuranceLineItem
    {
        return InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->create(['name' => $name, 'kind' => $kind, 'sort_order' => $position]);
    }

    public function test_a_new_line_item_joins_the_end_of_its_section(): void
    {
        $scenario = $this->scenario();
        $this->lineItem($scenario, 'Funeral', InsuranceLineItemKind::CostAtDeath, 0);
        $this->lineItem($scenario, 'Probate', InsuranceLineItemKind::CostAtDeath, 4);
        $this->lineItem($scenario, 'Mortgage', InsuranceLineItemKind::Liability, 9);

        // A posted sort_order is no longer an input; the server places the row.
        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Estate taxes', 'kind' => 'cost_at_death', 'base_amount' => 5000, 'sort_order' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(5, InsuranceLineItem::where('name', 'Estate taxes')->sole()->sort_order);
        $this->assertSame(['Funeral', 'Probate', 'Estate taxes'], $this->sectionNames($scenario, InsuranceLineItemKind::CostAtDeath));
    }

    public function test_editing_a_line_item_keeps_its_place_unless_its_kind_changes(): void
    {
        $scenario = $this->scenario();
        $funeral = $this->lineItem($scenario, 'Funeral', InsuranceLineItemKind::CostAtDeath, 3);
        $this->lineItem($scenario, 'Mortgage', InsuranceLineItemKind::Liability, 0);
        $this->lineItem($scenario, 'Car loan', InsuranceLineItemKind::Liability, 1);

        $this->put("/insurance-line-items/{$funeral->id}", [
            'name' => 'Funeral costs', 'kind' => 'cost_at_death', 'base_amount' => 15000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3, $funeral->refresh()->sort_order);

        // Now a liability: its old position belonged to another section.
        $this->put("/insurance-line-items/{$funeral->id}", [
            'name' => 'Funeral loan', 'kind' => 'liability', 'base_amount' => 15000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Mortgage', 'Car loan', 'Funeral loan'], $this->sectionNames($scenario, InsuranceLineItemKind::Liability));
    }

    public function test_a_section_is_reordered_by_dragging(): void
    {
        $scenario = $this->scenario();
        $a = $this->lineItem($scenario, 'Funeral', InsuranceLineItemKind::CostAtDeath, 0);
        $b = $this->lineItem($scenario, 'Probate', InsuranceLineItemKind::CostAtDeath, 1);
        $c = $this->lineItem($scenario, 'Estate taxes', InsuranceLineItemKind::CostAtDeath, 2);
        $other = $this->lineItem($scenario, 'Mortgage', InsuranceLineItemKind::Liability, 0);

        $this->putJson(route('insurance.items.order', $scenario), [
            'kind' => 'cost_at_death', 'ids' => [$c->id, $a->id, $b->id],
        ])->assertOk();

        $this->assertSame(['Estate taxes', 'Funeral', 'Probate'], $this->sectionNames($scenario, InsuranceLineItemKind::CostAtDeath));
        $this->assertSame(0, $other->refresh()->sort_order, 'another section is untouched');

        // The grid draws that order, one tbody per section, each row with a handle.
        $html = $this->get(route('life-insurance.needs', $scenario))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, '<tbody data-kind='));
        $this->assertSame(4, substr_count($html, 'class="drag-handle"'));
        $this->assertLessThan(strpos($html, 'data-item-id="'.$a->id.'"'), strpos($html, 'data-item-id="'.$c->id.'"'));
    }

    public function test_reordering_refuses_anything_but_exactly_one_section(): void
    {
        $scenario = $this->scenario();
        $a = $this->lineItem($scenario, 'Funeral', InsuranceLineItemKind::CostAtDeath, 0);
        $b = $this->lineItem($scenario, 'Probate', InsuranceLineItemKind::CostAtDeath, 1);
        $mortgage = $this->lineItem($scenario, 'Mortgage', InsuranceLineItemKind::Liability, 0);
        $url = route('insurance.items.order', $scenario);

        // Incomplete, a row from another section, and a row from another scenario.
        $elsewhere = $this->lineItem($this->scenario(), 'Funeral', InsuranceLineItemKind::CostAtDeath, 0);
        $this->putJson($url, ['kind' => 'cost_at_death', 'ids' => [$b->id]])->assertUnprocessable();
        $this->putJson($url, ['kind' => 'cost_at_death', 'ids' => [$b->id, $a->id, $mortgage->id]])->assertUnprocessable();
        $this->putJson($url, ['kind' => 'cost_at_death', 'ids' => [$b->id, $elsewhere->id]])->assertUnprocessable();
        $this->assertSame(['Funeral', 'Probate'], $this->sectionNames($scenario, InsuranceLineItemKind::CostAtDeath));

        // Somebody else's scenario is not there at all.
        $foreign = InsuranceScenario::factory()->create();
        $this->putJson(route('insurance.items.order', $foreign), ['kind' => 'cost_at_death', 'ids' => []])->assertNotFound();
    }

    /**
     * The growth field is marked "(optional)" in the modal, so clearing it has to
     * save. Blank means no growth, which is what 0 already stores — the column is
     * NOT NULL default 0 and never sees a null.
     */
    public function test_blank_growth_stores_no_growth_rather_than_failing(): void
    {
        $scenario = $this->scenario();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Final Expenses', 'kind' => 'cost_at_death',
            'base_amount' => 14000, 'growth_pct' => null,
        ])->assertRedirect("/life-insurance/{$scenario->id}/needs")->assertSessionHasNoErrors();

        $this->assertSame('0.0000', InsuranceLineItem::firstOrFail()->growth_pct);

        // Omitted entirely, which is what a disabled field would post.
        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Estate Costs', 'kind' => 'cost_at_death', 'base_amount' => 900,
        ])->assertSessionHasNoErrors();

        $this->assertSame('0.0000', InsuranceLineItem::where('name', 'Estate Costs')->firstOrFail()->growth_pct);
    }

    public function test_liability_item_stores_amortization_terms(): void
    {
        $scenario = $this->scenario();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Car Loan', 'kind' => 'liability',
            'base_amount' => 18000, 'growth_pct' => 0,
            'apr_pct' => 6.5, 'monthly_payment' => 450,
        ])->assertRedirect();

        $item = InsuranceLineItem::firstOrFail();
        $this->assertSame('6.5000', $item->apr_pct);
        $this->assertSame('450.00', $item->monthly_payment);
    }

    /**
     * The modal hides the growth field for a liability and forces 0, but that
     * was JavaScript alone — a hand-posted body stored whatever it carried.
     */
    public function test_growth_is_discarded_for_a_liability(): void
    {
        $scenario = $this->scenario();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Car Loan', 'kind' => 'liability',
            'base_amount' => 18000, 'growth_pct' => 5,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $item = InsuranceLineItem::firstOrFail();
        $this->assertSame('0.0000', $item->growth_pct);

        $this->put("/insurance-line-items/{$item->id}", [
            'name' => 'Car Loan', 'kind' => 'liability',
            'base_amount' => 18000, 'growth_pct' => 3,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('0.0000', $item->refresh()->growth_pct);
    }

    public function test_amortization_terms_are_discarded_unless_item_is_a_standalone_liability(): void
    {
        $scenario = $this->scenario();
        $debt = DebtAccount::factory()->for($this->user)->create();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Final Expenses', 'kind' => 'cost_at_death',
            'base_amount' => 14000, 'growth_pct' => 0,
            'apr_pct' => 6.5, 'monthly_payment' => 450,
        ])->assertRedirect();
        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Mortgage', 'kind' => 'liability',
            'base_amount' => 0, 'growth_pct' => 0,
            'apr_pct' => 6.5, 'monthly_payment' => 450,
            'linked_type' => 'debt_account', 'linked_id' => $debt->id,
        ])->assertRedirect();

        foreach (InsuranceLineItem::all() as $item) {
            $this->assertNull($item->apr_pct, $item->name);
            $this->assertNull($item->monthly_payment, $item->name);
        }
    }

    public function test_liability_can_link_a_ledger_account(): void
    {
        $scenario = $this->scenario();
        $account = Account::factory()->for($this->user)->create();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Credit Card', 'kind' => 'liability',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'account', 'linked_id' => $account->id,
        ])->assertRedirect();

        $item = InsuranceLineItem::firstOrFail();
        $this->assertSame('account', $item->linked_type->value);
        $this->assertSame($account->id, $item->linked_id);
    }

    public function test_line_item_account_link_must_belong_to_the_user(): void
    {
        $scenario = $this->scenario();
        $foreignAccount = Account::factory()->create();

        $this->postJson("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Credit Card', 'kind' => 'liability',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'account', 'linked_id' => $foreignAccount->id,
        ])->assertStatus(422);
    }

    /**
     * The whole kind × link matrix, accepted or refused, in one table.
     *
     * The server half of the picker's filtering: a hidden option is a
     * convenience, and this is the rule. Every pairing is listed rather than
     * the interesting ones, because the failure this replaces was a pairing
     * nobody had thought to forbid — an alternate income drawing a retirement
     * *balance*, which the projector then suffix-summed once per remaining year.
     */
    public function test_every_kind_link_pairing_is_accepted_or_refused_per_the_matrix(): void
    {
        $scenario = $this->scenario();
        $account = Account::factory()->for($this->user)->create();
        $debt = DebtAccount::factory()->for($this->user)->create();
        RetirementPlan::factory()->for($this->user)->create();

        $allowed = [
            'liability' => ['debt_account', 'account'],
            'asset' => ['account', 'retirement_total'],
            'alternate_income' => ['retirement_income'],
            'cost_at_death' => [],
            'ongoing_cost' => [],
        ];

        foreach ($allowed as $kind => $links) {
            foreach (['debt_account', 'account', 'retirement_total', 'retirement_income'] as $link) {
                $response = $this->postJson("/insurance-scenarios/{$scenario->id}/line-items", [
                    'name' => 'Row', 'kind' => $kind, 'base_amount' => 0, 'growth_pct' => 0,
                    'linked_type' => $link,
                    'linked_id' => match ($link) {
                        'debt_account' => $debt->id,
                        'account' => $account->id,
                        default => null,
                    },
                ]);

                $expected = in_array($link, $links, true) ? 302 : 422;
                $response->assertStatus($expected, "kind={$kind} link={$link}");
            }
        }
    }

    public function test_out_of_matrix_link_saved_before_the_rule_reads_as_broken(): void
    {
        // The whole treatment for rows that predate the matrix: no migration
        // rewrites them, the arithmetic simply stops and the row asks to be
        // re-pointed. Written straight to the table, since validation now
        // refuses to create one.
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2028]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->create([
            'name' => 'Retirement as income', 'kind' => 'alternate_income',
            'base_amount' => 1000, 'growth_pct' => 0,
            'linked_type' => 'retirement_total',
        ]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 500000]);

        $this->get("/life-insurance/{$scenario->id}/needs")->assertOk();

        $projection = app(InsuranceNeedsProjector::class)->project(
            $scenario,
            $scenario->lineItems()->with('yearOverrides')->get(),
            collect(), collect(),
            RetirementAccount::forUser()->get(),
            collect(),
            null,
            RetirementPlan::forUser()->first(),
        );

        $row = $projection['rows'][0];
        $this->assertTrue($row['link_broken']);
        // base_amount, not the $500k balance counted once per remaining year
        $this->assertSame(1000.0, $row['values'][2026]);
    }

    public function test_year_window_is_stored_and_must_not_run_backwards(): void
    {
        $scenario = $this->scenario();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Tuition', 'kind' => 'ongoing_cost',
            'base_amount' => 30000, 'growth_pct' => 3,
            'start_year' => 2042, 'end_year' => 2045,
        ])->assertRedirect();

        $item = InsuranceLineItem::firstOrFail();
        $this->assertSame(2042, $item->start_year);
        $this->assertSame(2045, $item->end_year);

        $this->postJson("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Backwards', 'kind' => 'ongoing_cost',
            'base_amount' => 100, 'growth_pct' => 0,
            'start_year' => 2045, 'end_year' => 2042,
        ])->assertStatus(422)->assertJsonValidationErrors('end_year');
    }

    public function test_a_link_that_owns_its_timing_drops_the_window_and_keeps_the_rate(): void
    {
        // The window is cleared on the way in rather than ignored on the way
        // out, so the stored row says what it means.
        $scenario = $this->scenario();
        RetirementPlan::factory()->for($this->user)->create();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Drawdown', 'kind' => 'alternate_income',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'retirement_income', 'withdrawal_pct' => 3.5,
            'start_year' => 2050, 'end_year' => 2060,
        ])->assertRedirect();

        $item = InsuranceLineItem::firstOrFail();
        $this->assertEquals(3.5, $item->withdrawal_pct);
        $this->assertNull($item->start_year);
        $this->assertNull($item->end_year);
    }

    public function test_withdrawal_rate_is_dropped_when_the_link_is_not_a_drawdown(): void
    {
        $scenario = $this->scenario();
        $account = Account::factory()->for($this->user)->create();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Cash', 'kind' => 'asset',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'account', 'linked_id' => $account->id,
            'withdrawal_pct' => 9,
        ])->assertRedirect();

        $this->assertNull(InsuranceLineItem::firstOrFail()->withdrawal_pct);
    }

    public function test_line_item_debt_link_must_belong_to_the_user(): void
    {
        $scenario = $this->scenario();
        $foreignDebt = DebtAccount::factory()->create();

        $this->postJson("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Mortgage', 'kind' => 'liability',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'debt_account', 'linked_id' => $foreignDebt->id,
        ])->assertStatus(422);
    }

    public function test_line_item_non_debt_link_discards_linked_id(): void
    {
        $scenario = $this->scenario();
        $debt = DebtAccount::factory()->for($this->user)->create();

        $this->post("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Savings', 'kind' => 'asset',
            'base_amount' => 0, 'growth_pct' => 0,
            'linked_type' => 'retirement_total', 'linked_id' => $debt->id,
        ])->assertRedirect();

        $this->assertNull(InsuranceLineItem::firstOrFail()->linked_id);
    }

    public function test_the_return_on_the_payout_defaults_to_four_percent_and_can_be_changed(): void
    {
        $insured = $this->insured();
        $this->post('/insurance-scenarios', [
            'name' => 'If Sam dies', 'insured_id' => $insured->id, 'start_year' => 2026, 'end_year' => 2050,
        ])->assertRedirect();
        $scenario = InsuranceScenario::where('name', 'If Sam dies')->sole();
        $this->assertSame('4.00', $scenario->payout_return_pct);

        $this->put("/insurance-scenarios/{$scenario->id}", [
            'name' => 'If Sam dies', 'insured_id' => $insured->id, 'start_year' => 2026, 'end_year' => 2050,
            'payout_return_pct' => '5.5',
        ])->assertRedirect();
        $this->assertSame('5.50', $scenario->fresh()->payout_return_pct);

        $this->put("/insurance-scenarios/{$scenario->id}", [
            'name' => 'If Sam dies', 'insured_id' => $insured->id, 'start_year' => 2026, 'end_year' => 2050,
            'payout_return_pct' => '25',
        ])->assertSessionHasErrors('payout_return_pct');
    }

    public function test_the_outlook_leads_with_todays_value_and_names_the_future_dollar_total(): void
    {
        $scenario = $this->scenario(['start_year' => (int) now()->year, 'end_year' => (int) now()->year + 2]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['base_amount' => 10000, 'growth_pct' => 0]);

        $this->get(route('life-insurance.index', $scenario))->assertOk()
            ->assertSeeInOrder(['$28,860.95', 'Insurance needed today', '$30,000.00', 'in future dollars', 'at 4% a year on the payout'], false);
    }

    public function test_override_upsert_stores_and_returns_recomputed_projection(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['base_amount' => 10000, 'growth_pct' => 0]);

        $response = $this->putJson("/insurance-line-items/{$item->id}/overrides/2028", ['amount' => 500])
            ->assertOk()
            ->assertJsonPath('amount', '500.00');

        // Suffix sums re-baked from the override: 2028 on grows from 500. In
        // future dollars that is three years of it; the need itself discounts
        // the two later years at the default 4% return on the payout.
        $future = $response->json('projection.insurance_needed_future');
        $this->assertEqualsWithDelta(500 * 3, $future['2028'] ?? $future[2028], 0.001);
        $needed = $response->json('projection.insurance_needed');
        $this->assertEqualsWithDelta(500 + 500 / 1.04 + 500 / 1.04 ** 2, $needed['2028'] ?? $needed[2028], 0.01);
        $this->assertSame(1, InsuranceYearOverride::count());
    }

    public function test_override_note_only_request_preserves_amount(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->ongoing()->create();

        $this->putJson("/insurance-line-items/{$item->id}/overrides/2027", ['amount' => 123.45])->assertOk();
        $this->putJson("/insurance-line-items/{$item->id}/overrides/2027", ['note' => 'College starts'])
            ->assertOk()
            ->assertJsonPath('amount', '123.45')
            ->assertJsonPath('note', 'College starts');

        $override = InsuranceYearOverride::firstOrFail();
        $this->assertSame('123.45', $override->amount);
        $this->assertSame('College starts', $override->note);
    }

    public function test_override_explicit_zero_is_stored(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->ongoing()->create();

        $this->putJson("/insurance-line-items/{$item->id}/overrides/2027", ['amount' => 0])
            ->assertOk()
            ->assertJsonPath('amount', '0.00');

        $this->assertSame(1, InsuranceYearOverride::count());
    }

    public function test_override_clearing_both_fields_deletes_the_row(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->ongoing()->create();
        InsuranceYearOverride::factory()->for($this->user)->for($item, 'lineItem')
            ->create(['year' => 2027, 'amount' => 100, 'note' => null]);

        $this->putJson("/insurance-line-items/{$item->id}/overrides/2027", ['amount' => null])
            ->assertOk()
            ->assertJsonPath('amount', null);

        $this->assertSame(0, InsuranceYearOverride::count());
    }

    public function test_override_outside_the_horizon_is_rejected(): void
    {
        $scenario = $this->scenario(['start_year' => 2026, 'end_year' => 2030]);
        $item = InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->create();

        $this->putJson("/insurance-line-items/{$item->id}/overrides/2031", ['amount' => 100])
            ->assertNotFound();
    }

    public function test_foreign_records_are_not_accessible(): void
    {
        $foreignScenario = InsuranceScenario::factory()->create();
        $foreignItem = InsuranceLineItem::factory()->create();
        $foreignPolicy = InsurancePolicy::factory()->create();

        $this->get("/life-insurance/{$foreignScenario->id}")->assertNotFound();
        $this->put("/insurance-scenarios/{$foreignScenario->id}", [
            'name' => 'X', 'start_year' => 2026, 'end_year' => 2030,
        ])->assertNotFound();
        $this->post("/insurance-scenarios/{$foreignScenario->id}/line-items", [
            'name' => 'X', 'kind' => 'asset', 'base_amount' => 0, 'growth_pct' => 0,
        ])->assertNotFound();
        $this->put("/insurance-line-items/{$foreignItem->id}", [
            'name' => 'X', 'kind' => 'asset', 'base_amount' => 0, 'growth_pct' => 0,
        ])->assertNotFound();
        $this->putJson("/insurance-line-items/{$foreignItem->id}/overrides/".$foreignItem->scenario->start_year, [
            'amount' => 1,
        ])->assertNotFound();
        $this->put("/insurance-policies/{$foreignPolicy->id}", [
            'name' => 'X', 'insured' => 'X', 'coverage_amount' => 1,
            'start_year' => 2026, 'end_year' => 2030,
        ])->assertNotFound();
        $this->post("/insurance-scenarios/{$foreignScenario->id}/policy-plan", [
            'policy_plan_id' => null,
        ])->assertNotFound();
    }

    public function test_the_retirement_asset_link_agrees_with_the_retirement_page_pot(): void
    {
        // Two features read one account: the retirement page's pot at
        // retirement and the insurance grid's linked asset in the same year.
        // A pre-tax account counts after the retirement tax on both, or the
        // insurance need comes out short by the tax. Born on January 1, because
        // the grid values a year on that day and the page on the birthday: any
        // later birthday is a month apart on some days of the month.
        $plan = RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-01',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'retirement_spend_monthly' => 4200,
            'retirement_tax_rate_pct' => 15,
        ]);
        RetirementAccount::factory()->for($this->user)->create([
            'name' => '401(k)', 'balance' => 200000, 'monthly_contribution' => 800,
            'employer_match_monthly' => 0, 'expected_return_pct' => 6, 'tax_treatment' => 'pre_tax',
        ]);
        $pot = (float) $this->get('/retirement')->assertOk()->viewData('projection')['projected_total'];
        $retireYear = $plan->birth_date->copy()->addYears(65)->year;

        $scenario = $this->scenario(['start_year' => now()->year, 'end_year' => $retireYear + 2]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->linkedToRetirementTotal()->asset()->create(['name' => 'Retirement savings']);

        $row = collect($this->get("/life-insurance/{$scenario->id}/needs")->assertOk()->viewData('projection')['rows'])
            ->firstWhere('name', 'Retirement savings');

        $this->assertFalse($row['link_broken']);
        $this->assertEqualsWithDelta($pot, $row['values'][$retireYear], 0.01);
    }

    public function test_the_insured_picker_offers_the_people_in_the_situation(): void
    {
        $this->user->forceFill(['name' => 'Linda'])->save();
        Situation::factory()->for($this->user)->create(['has_partner' => true, 'child_birth_years' => [2015, 2015, 1990]]);

        // Each is another way into the name box, with a name to start from.
        $this->get('/life-insurance/scenarios')->assertOk()
            ->assertSeeInOrder([
                '<option value="__new" data-name="Linda">&plus; You</option>',
                '<option value="__new" data-name="Partner">&plus; Your partner</option>',
                '<option value="__new" data-name="Child born 1990">&plus; Your child, born 1990</option>',
                '<option value="__new" data-name="Child born 2015">&plus; Your child, born 2015</option>',
                '<option value="__new" data-name="Child born 2015 (2)">&plus; Your child, born 2015 (2)</option>',
                '<option value="__new">&plus; Someone else&hellip;</option>',
            ], false);

        // Once on the list, a person is chosen from it rather than offered again.
        InsuredPerson::factory()->for($this->user)->create(['name' => 'linda']);
        $this->get('/life-insurance/scenarios')->assertOk()->assertDontSee('data-name="Linda"', false);
    }

    public function test_the_insured_picker_offers_nobody_the_situation_has_not_named(): void
    {
        $this->get('/life-insurance/scenarios')->assertOk()
            ->assertSee('&plus; You</option>', false)
            ->assertDontSee('Your partner')
            ->assertDontSee('Your child,');
    }
}
