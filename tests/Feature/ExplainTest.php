<?php

namespace Tests\Feature;

use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "show my math" endpoint: what it answers, what it refuses, and the two
 * ways a request can name something that is not there.
 */
class ExplainTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function situation(): RetirementPlan
    {
        $plan = RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'retirement_spend_monthly' => 4200,
        ]);

        RetirementAccount::factory()->for($this->user)->create([
            'name' => '401(k)',
            'balance' => 250000,
            'monthly_contribution' => 900,
            'employer_match_monthly' => 200,
            'expected_return_pct' => 6,
        ]);

        return $plan;
    }

    public function test_it_requires_a_signed_in_user(): void
    {
        auth()->logout();

        $this->getJson('/explain/retirement.health')->assertUnauthorized();
    }

    public function test_an_unknown_key_is_not_found(): void
    {
        $this->getJson('/explain/retirement.nonsense')->assertNotFound();
    }

    public function test_it_explains_the_health_score(): void
    {
        $this->situation();

        $response = $this->getJson('/explain/retirement.health')->assertOk();

        $response->assertJsonPath('key', 'retirement.health');
        $response->assertJsonPath('kind', 'rule');
        // A Rule owes the reader the test and the branch, so the line is not
        // optional decoration — it is the answer.
        $this->assertNotEmpty($response->json('rule_line'));
        $this->assertNotEmpty($response->json('summary'));
        $this->assertNotEmpty($response->json('rows'));
    }

    /**
     * The related list is how one link per card still reaches every explanation
     * on it, so an empty one would quietly strand two of the three.
     */
    public function test_it_offers_its_siblings(): void
    {
        $this->situation();

        $keys = array_column($this->getJson('/explain/retirement.health')->json('related'), 'key');

        $this->assertContains('retirement.required-pot', $keys);
        $this->assertContains('retirement.sustainable-spend', $keys);
        $this->assertNotContains('retirement.health', $keys, 'A card must not offer a link back to itself.');
    }

    /**
     * Null-is-not-zero, carried all the way out to the endpoint: nobody has said
     * what retirement costs, so there is no figure and nothing to explain about
     * one. A 404 rather than a dialog full of zeroes.
     */
    public function test_a_plan_with_no_stated_spend_has_nothing_to_explain(): void
    {
        RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => null]);

        $this->getJson('/explain/retirement.required-pot')->assertNotFound();
    }

    public function test_a_user_with_no_plan_at_all_has_nothing_to_explain(): void
    {
        $this->getJson('/explain/retirement.health')->assertNotFound();
    }

    public function test_the_simulation_explainer_validates_its_inputs(): void
    {
        $this->situation();

        // The same rules RetirementController@simulation applies. A modal that
        // took a handle position the chart would reject could describe a course
        // that cannot be drawn.
        $this->getJson('/explain/retirement.simulation?course=current')
            ->assertJsonValidationErrors('retirement_spend_monthly');
    }

    public function test_the_simulation_explainer_carries_no_formula(): void
    {
        $this->situation();

        $response = $this->getJson('/explain/retirement.simulation?course=current&retirement_spend_monthly=4200')
            ->assertOk();

        $response->assertJsonPath('kind', 'method');
        // A sampled percentile is not the output of an equation, and printing
        // one beside it would be a falsehood. See MonteCarloExplainer.
        $response->assertJsonPath('formula', null);
        $this->assertNotEmpty($response->json('caveats'));
    }

    public function test_an_unknown_course_is_not_found(): void
    {
        $this->situation();

        $this->getJson('/explain/retirement.simulation?course=nope&retirement_spend_monthly=4200')
            ->assertNotFound();
    }

    // ---- Debt: the payoff order and the rollover toggle ---------------------

    private function debts(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 8000, 'apr_pct' => 22, 'minimum_payment' => 150,
        ]);

        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car loan', 'balance' => 15000, 'apr_pct' => 6, 'minimum_payment' => 300,
        ]);
    }

    /**
     * Every sentence in this dialog has to agree with `debt_plan_settings.rollover`.
     *
     * The figures always did — `DebtPlanProjector::strategies()` hands the flag
     * straight to the calculator — while the prose described a finished debt's
     * payment cascading onto the next one whether or not the reader had
     * switched that off. It is the worst shape a copy bug can take here: the
     * number beside it was right, so nothing on screen contradicted it.
     */
    public function test_the_payoff_order_says_payments_roll_when_rollover_is_on(): void
    {
        $this->debts();
        DebtPlanSetting::forceCreate(['user_id' => $this->user->id, 'rollover' => true]);

        $response = $this->getJson('/explain/debt.payoff-order')->assertOk();

        $this->assertStringContainsString('moves down to the next', $response->json('summary'));
        $this->assertContains('Its payment rolls on', array_column($response->json('rows'), 'value'));
    }

    /**
     * The summary says the top row is where everything left over goes, so the
     * rows are ranked the way the extra is paid, not by when each debt clears:
     * the car loan finishes first on its own minimum and is still row two.
     */
    public function test_the_payoff_order_rows_are_ranked_the_way_the_extra_goes(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car loan', 'balance' => 7400, 'apr_pct' => 6, 'minimum_payment' => 250,
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 2600, 'apr_pct' => 22, 'minimum_payment' => 90,
        ]);
        DebtPlanSetting::forceCreate(['user_id' => $this->user->id, 'rollover' => true, 'extra_payment' => 0]);

        $labels = array_column($this->getJson('/explain/debt.payoff-order')->assertOk()->json('rows'), 'label');

        $this->assertSame(['1. Visa', '2. Car loan'], array_slice($labels, 0, 2));
    }

    public function test_the_payoff_order_never_promises_rolling_when_it_is_switched_off(): void
    {
        $this->debts();
        DebtPlanSetting::forceCreate(['user_id' => $this->user->id, 'rollover' => false]);

        $response = $this->getJson('/explain/debt.payoff-order')->assertOk();

        $summary = $response->json('summary');

        $this->assertStringContainsString('rolling switched off', $summary);
        $this->assertStringNotContainsString('moves down to the next', $summary);
        $this->assertContains('Its payment leaves the plan', array_column($response->json('rows'), 'value'));
    }

    /**
     * The card's own schedule legend is the other half of the same bug: a bold
     * cell means a payment stepped up, and with rolling off that can only be
     * the extra moving down the list or a promo rate ending — never the
     * finished debt's own payment, which `$reserved` has taken out of the pool
     * for good.
     */
    public function test_the_schedule_legend_follows_the_rollover_setting(): void
    {
        $this->debts();
        $settings = DebtPlanSetting::forceCreate(['user_id' => $this->user->id, 'rollover' => true]);

        $this->get('/debt-advisor/debts')->assertOk()->assertSee("finished debt's payment rolling in", false);

        $settings->update(['rollover' => false]);

        $page = $this->get('/debt-advisor/debts')->assertOk();
        $page->assertDontSee("finished debt's payment rolling in", false);
        $page->assertSee('the extra moving down the list', false);
    }

    // ---- Retirement: what the two halves of the projected pot actually hold --

    /**
     * `basis()` puts the employer match in `a` — "everything that happens
     * whether or not another cent goes in" — while `outlook()` feeds the
     * contribution variable from `monthly_contribution` alone. This class
     * shipped with both labels the wrong way round, annotating the
     * contribution row as including a match it excludes.
     */
    public function test_the_projected_pot_does_not_claim_the_match_is_in_the_contribution(): void
    {
        $this->situation();

        $response = $this->getJson('/explain/retirement.projected-pot')->assertOk();

        $rows = collect($response->json('rows'))->keyBy('label');

        $this->assertSame('$900.00 a month', $rows['What you put in every month']['value']);
        $this->assertStringNotContainsString('employer match', $rows['What you put in every month']['note']);
        $this->assertSame('$200.00 a month', $rows['What your employer adds']['value']);
        $this->assertStringNotContainsString(
            'already saved, grown by itself',
            $response->json('formula.symbolic'),
            'The first term carries the match and any milestone too, so it must not be named for balances alone.',
        );
    }

    /** Below the full-match level the math names the match paid and the match left unpaid. */
    public function test_the_projected_pot_names_the_match_left_unclaimed(): void
    {
        $this->situation();
        RetirementAccount::forUser()->firstOrFail()->update(['employer_match_rate_pct' => 10]);

        $rows = collect($this->getJson('/explain/retirement.projected-pot')->assertOk()->json('rows'))->keyBy('label');

        // 10% of $900 is $90 of a $200 limit.
        $this->assertSame('$90.00 a month', $rows['What your employer adds']['value']);
        $this->assertSame('$110.00 a month', $rows['Employer match left unclaimed']['value']);
    }

    /**
     * The allocation dialog describes the *portfolio*, through the same
     * `blendedAllocation()` the current course reads its σ from — and its null
     * is passed straight through rather than worked around.
     *
     * An account without a stated mix is what makes the engine fall back to the
     * return curve and use no mix at all, so answering here in that state would
     * put a confident mix-derived figure under a chart drawn from something
     * else. The first cut of this class took "the first account that states
     * one", which answered in exactly that case and described one account
     * rather than the weighted whole.
     */
    public function test_the_allocation_explainer_is_silent_when_the_engine_uses_no_mix(): void
    {
        $this->situation();

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Brokerage', 'balance' => 50000, 'expected_return_pct' => 5, 'allocation' => null,
        ]);

        RetirementAccount::forUser()->where('name', '401(k)')
            ->update(['allocation' => json_encode(['stocks' => 70, 'bonds' => 25, 'cash' => 5])]);

        $this->getJson('/explain/retirement.allocation')->assertNotFound();
    }

    public function test_the_allocation_explainer_weights_the_whole_portfolio(): void
    {
        $this->situation();

        // 250k at 100/0/0 against 250k at 0/100/0 is a 50/50 portfolio — and
        // nothing like whichever single account sorts first.
        RetirementAccount::forUser()->where('name', '401(k)')
            ->update(['allocation' => json_encode(['stocks' => 100, 'bonds' => 0, 'cash' => 0])]);

        RetirementAccount::factory()->for($this->user)->create([
            'name' => 'Bond fund',
            'balance' => 250000,
            'expected_return_pct' => 4,
            'allocation' => ['stocks' => 0, 'bonds' => 100, 'cash' => 0],
        ]);

        $response = $this->getJson('/explain/retirement.allocation')->assertOk();

        $labels = array_column($response->json('rows'), 'label');

        $this->assertContains('Stocks — 50% of the mix', $labels);
        $this->assertContains('Bonds — 50% of the mix', $labels);
    }

    // ---- Insurance ---------------------------------------------------------

    private function scenario(): InsuranceScenario
    {
        $insured = InsuredPerson::factory()->for($this->user)->create(['name' => 'Bryan']);

        return InsuranceScenario::factory()->for($this->user)->create(['insured_id' => $insured->id]);
    }

    public function test_it_explains_the_insurance_need_as_a_receipt(): void
    {
        $scenario = $this->scenario();

        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['name' => 'Final expenses', 'base_amount' => 25000, 'growth_pct' => 0]);

        $response = $this->getJson('/explain/insurance.needed?scenario='.$scenario->id)->assertOk();

        $response->assertJsonPath('kind', 'receipt');
        $this->assertContains('Final expenses', array_column($response->json('rows'), 'label'));
    }

    public function test_a_scenario_with_no_line_items_has_nothing_to_explain(): void
    {
        $scenario = $this->scenario();

        $this->getJson('/explain/insurance.needed?scenario='.$scenario->id)->assertNotFound();
    }

    /**
     * Another user's scenario id simply never matches forUser(), so it reads as
     * "no scenario" rather than reaching across. The failure this guards is a
     * receipt itemising someone else's mortgage.
     */
    public function test_it_never_explains_another_users_scenario(): void
    {
        $other = User::factory()->create();
        $insured = InsuredPerson::factory()->for($other)->create();
        $scenario = InsuranceScenario::factory()->for($other)->create(['insured_id' => $insured->id]);

        InsuranceLineItem::factory()->for($other)->for($scenario, 'scenario')->costAtDeath()->create();

        $this->getJson('/explain/insurance.needed?scenario='.$scenario->id)->assertNotFound();
    }
}
