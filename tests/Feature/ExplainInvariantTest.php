<?php

namespace Tests\Feature;

use App\Explain\ExplainContext;
use App\Explain\ExplainRegistry;
use App\Explain\Explanation;
use App\Explain\ExplanationKind;
use App\Models\DebtAccount;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Services\HealthPlanCostCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The cross-cutting invariants of App\Explain, in the spirit of ModalFormTest
 * and FooterTest: this is the only enforcement the framework's central rule has.
 *
 * **An explainer narrates an already-computed value object and never
 * recalculates.** Nothing in the type system says so, and the failure is silent
 * — a modal that quietly disagrees with the number six inches above it still
 * renders perfectly, and costs exactly the credibility the feature was built to
 * earn. So the figures are compared against the *page's own view data*, which is
 * what the reader is actually looking at.
 *
 * Compared as numbers rather than as rendered strings on purpose. String-matching
 * the HTML would fail over a currency symbol or a precision choice while both
 * figures were right, and would pass whenever a page happened to render the
 * number somewhere this test did not look.
 */
class ExplainInvariantTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function registry(): ExplainRegistry
    {
        return app(ExplainRegistry::class);
    }

    /** @param array<string, mixed> $input */
    private function explain(string $key, array $input = []): ?Explanation
    {
        return $this->registry()->get($key)->explain(new ExplainContext($this->user, $input));
    }

    private function situation(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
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
            'allocation' => ['stocks' => 70, 'bonds' => 25, 'cash' => 5],
        ]);
    }

    private function debtSituation(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa',
            'balance' => 8000,
            'apr_pct' => 22,
            'minimum_payment' => 150,
        ]);

        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Car loan',
            'balance' => 15000,
            'apr_pct' => 6,
            'minimum_payment' => 300,
        ]);
    }

    private function scenario(): InsuranceScenario
    {
        $insured = InsuredPerson::factory()->for($this->user)->create(['name' => 'Bryan']);
        $scenario = InsuranceScenario::factory()->for($this->user)->create(['insured_id' => $insured->id]);

        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['name' => 'Final expenses', 'base_amount' => 25000, 'growth_pct' => 0]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->ongoing()->create(['name' => 'Living expenses', 'base_amount' => 40000, 'growth_pct' => 0]);

        return $scenario;
    }

    private function healthComparison(): HealthComparison
    {
        $comparison = HealthComparison::factory()->for($this->user)->create();
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Sam']);
        HealthCareNeed::factory()->create([
            'member_id' => $member->id, 'name' => 'Specialist', 'service' => 'specialist', 'unit_cost' => 400, 'medium_count' => 3,
        ]);
        HealthCareNeed::factory()->create([
            'member_id' => $member->id, 'name' => 'Glasses', 'service' => 'vision', 'unit_cost' => 250, 'medium_count' => 1, 'sort_order' => 1,
        ]);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'PPO', 'oop_max_individual' => 600]);

        return $comparison;
    }

    /** Every data-explain key a page renders, in document order. */
    private function keysOn(string $url): array
    {
        preg_match_all('/data-explain="([^"]+)"/', $this->get($url)->assertOk()->content(), $matches);

        return $matches[1];
    }

    // ---- Every link names something that exists ----------------------------

    public function test_every_explain_link_on_the_retirement_page_is_registered(): void
    {
        $this->situation();

        $keys = $this->keysOn('/retirement');

        $this->assertNotEmpty($keys, 'The retirement Overview should carry at least one explain link.');

        foreach ($keys as $key) {
            $this->assertTrue($this->registry()->has($key), "The retirement page links to an unregistered explainer [{$key}].");
        }
    }

    public function test_every_explain_link_on_the_needs_page_is_registered(): void
    {
        $scenario = $this->scenario();

        $keys = $this->keysOn("/life-insurance/{$scenario->id}/needs");

        $this->assertNotEmpty($keys, 'The needs analysis should carry an explain link.');

        foreach ($keys as $key) {
            $this->assertTrue($this->registry()->has($key), "The needs page links to an unregistered explainer [{$key}].");
        }
    }

    /**
     * A related() key that no longer resolves would render as a footer link that
     * 404s — the one dead end a dialog about trustworthiness cannot afford.
     */
    public function test_every_related_key_resolves(): void
    {
        $registry = $this->registry();

        foreach ($registry->all() as $key => $explainer) {
            foreach ($explainer->related() as $related) {
                $this->assertTrue($registry->has($related), "Explainer [{$key}] points at an unknown sibling [{$related}].");
            }
        }
    }

    // ---- The answers match the page ----------------------------------------

    /**
     * The central one. Each retirement explainer's answer is compared against
     * the figure RetirementController put in the view — the same array the
     * Outlook card prints from.
     */
    public function test_the_retirement_answers_match_the_page(): void
    {
        $this->situation();

        $projection = $this->get('/retirement')->assertOk()->viewData('projection');

        $this->assertSame(
            (float) $projection['health_score'],
            $this->explain('retirement.health')->answerAmount,
            'The health explainer disagrees with the score the card prints.',
        );

        $this->assertSame(
            (float) $projection['required_pot'],
            $this->explain('retirement.required-pot')->answerAmount,
            'The required-pot explainer disagrees with the figure the card prints.',
        );

        $this->assertSame(
            (float) $projection['sustainable_spend_monthly'],
            $this->explain('retirement.sustainable-spend')->answerAmount,
            'The sustainable-spend explainer disagrees with the figure the card prints.',
        );
    }

    public function test_the_insurance_answer_matches_the_grid(): void
    {
        $scenario = $this->scenario();

        $projection = $this->get("/life-insurance/{$scenario->id}/needs")->assertOk()->viewData('projection');

        $year = (int) date('Y');

        $this->assertSame(
            (float) $projection['insurance_needed'][$year],
            $this->explain('insurance.needed', ['scenario' => $scenario->id, 'year' => $year])->answerAmount,
            'The needs explainer disagrees with the grid it sits above.',
        );
    }

    public function test_every_explain_link_on_the_health_overview_is_registered(): void
    {
        $comparison = $this->healthComparison();
        $keys = $this->keysOn("/health-insurance/{$comparison->id}");

        $this->assertSame(['health.care-cost'], array_values(array_unique($keys)));
    }

    /** The care figure printed under each total, and the dialog behind it, are one number. */
    public function test_the_health_care_answer_matches_the_overview(): void
    {
        $comparison = $this->healthComparison()->load(['plans', 'members.needs.prices']);
        $plan = $comparison->plans->sole();
        $result = app(HealthPlanCostCalculator::class)->compare($comparison);

        $explanation = $this->explain('health.care-cost', ['comparison' => $comparison->id, 'plan' => $plan->id, 'level' => 'medium']);

        // $500 deductible, 20% after, $600 maximum: $400, then $100 + $60,
        // then only the $40 left under the cap. The glasses are outside the
        // plan and paid in full.
        $this->assertSame($result->estimate($plan->id, 'medium')->careCost(), $explanation->answerAmount);
        $this->assertSame(600.0 + 250.0, $explanation->answerAmount);
        $this->assertTrue($explanation->balances());
    }

    /** A mix of plans is explained person by person under the plan each is on, and still matches the grid. */
    public function test_the_health_care_answer_for_a_mix_of_plans_matches_the_overview(): void
    {
        $comparison = $this->healthComparison();
        $alex = HealthMember::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Alex', 'sort_order' => 1]);
        HealthCareNeed::factory()->create(['member_id' => $alex->id, 'name' => 'Therapy', 'service' => 'specialist', 'unit_cost' => 150, 'medium_count' => 4]);
        $ppo = $comparison->plans()->sole();
        $other = HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'HMO', 'sort_order' => 1]);
        $option = HealthCoverageOption::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Split']);
        HealthCoverageAssignment::factory()->create(['option_id' => $option->id, 'member_id' => $comparison->members()->where('name', 'Sam')->sole()->id, 'plan_id' => $ppo->id]);
        HealthCoverageAssignment::factory()->create(['option_id' => $option->id, 'member_id' => $alex->id, 'plan_id' => $other->id]);

        $result = app(HealthPlanCostCalculator::class)->compare($comparison->load(['plans', 'members.needs.prices', 'coverageOptions.assignments']));
        $explanation = $this->explain('health.care-cost', ['comparison' => $comparison->id, 'plan' => -$option->id, 'level' => 'medium']);

        $this->assertSame($result->estimate(-$option->id, 'medium')->careCost(), $explanation->answerAmount);
        $this->assertStringContainsString('under HMO', collect($explanation->rows)->firstWhere('label', 'Alex · Therapy')->note);
        $this->assertTrue($explanation->balances());
    }

    // ---- Every receipt adds up ---------------------------------------------

    /**
     * The claim a Receipt makes that a reader can check by eye, so it had better
     * hold. A receipt whose rows do not reach its own total produces exactly the
     * impression — that the app's numbers are arbitrary — this feature exists to
     * dispel.
     */
    public function test_every_receipt_reaches_its_own_answer(): void
    {
        $this->situation();
        $this->debtSituation();
        $scenario = $this->scenario();
        $this->healthComparison();

        $inputs = [
            'insurance.needed' => ['scenario' => $scenario->id],
            'retirement.simulation' => ['course' => 'current', 'retirement_spend_monthly' => 4200],
        ];

        $checked = 0;

        foreach ($this->registry()->all() as $key => $explainer) {
            $explanation = $this->explain($key, $inputs[$key] ?? []);

            $this->assertNotNull($explanation, "Explainer [{$key}] had nothing to say about a fully populated account.");
            $this->assertTrue($explanation->balances(), "Receipt [{$key}] does not add up to its own answer.");

            if ($explanation->kind === ExplanationKind::Receipt) {
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked, 'No receipt was exercised, so this test proved nothing.');
    }

    /**
     * The substituted formula line has to be arithmetic a reader can actually
     * do, because doing it is the only reason that line exists.
     *
     * It shipped once not doing so. The required pot read
     * "$1,527,936.23 = $2,562,855.94 − ( $4,937,870.51 ÷ $4.77 )", and anyone
     * who worked it through landed $272 off — the divisor was being *displayed*
     * rounded to two places while the real one had four. A panel called "show my
     * math" whose math does not check out is worse than no panel, so both
     * formulas now pre-divide and print every term at one precision.
     */
    public function test_every_substituted_formula_reconciles(): void
    {
        $this->situation();
        $this->debtSituation();
        $scenario = $this->scenario();
        $this->healthComparison();

        $inputs = [
            'insurance.needed' => ['scenario' => $scenario->id],
            'retirement.simulation' => ['course' => 'current', 'retirement_spend_monthly' => 4200],
        ];

        $checked = 0;

        foreach ($this->registry()->all() as $key => $explainer) {
            $formula = $this->explain($key, $inputs[$key] ?? [])->formula;

            if ($formula === null) {
                continue;
            }

            $tokens = preg_split('/\s+/u', trim($formula->substituted));

            $this->assertCount(5, $tokens, "Formula [{$key}] is not a three-term line this test can check: {$formula->substituted}");
            $this->assertSame('=', $tokens[1], "Formula [{$key}] does not read as an equation.");

            $money = fn (string $t) => (float) str_replace(['$', ',', "\u{2212}"], '', $t);

            $expected = $tokens[3] === '+'
                ? $money($tokens[2]) + $money($tokens[4])
                : $money($tokens[2]) - $money($tokens[4]);

            // A dollar or two of slack: the terms are rounded for display and
            // the answer is rounded independently of them. Wide enough to be
            // honest about rounding, far too narrow to admit the $272 above.
            $this->assertEqualsWithDelta(
                $expected,
                $money($tokens[0]),
                2.0,
                "Formula [{$key}] does not add up as printed: {$formula->substituted}",
            );

            $checked++;
        }

        $this->assertGreaterThan(0, $checked, 'No formula was exercised, so this test proved nothing.');
    }

    /**
     * Every explanation owes the reader the same three things whatever its kind:
     * a headline, one sentence saying how it was reached, and something they
     * could act on. A blank in any of them renders as an empty gap.
     */
    public function test_every_explanation_is_completely_written(): void
    {
        $this->situation();
        $this->debtSituation();
        $scenario = $this->scenario();
        $this->healthComparison();

        $inputs = [
            'insurance.needed' => ['scenario' => $scenario->id],
            'retirement.simulation' => ['course' => 'current', 'retirement_spend_monthly' => 4200],
        ];

        foreach ($this->registry()->all() as $key => $explainer) {
            $explanation = $this->explain($key, $inputs[$key] ?? []);

            $this->assertNotSame('', $explanation->answer, "Explainer [{$key}] has no answer.");
            $this->assertNotSame('', $explanation->answerLabel, "Explainer [{$key}] does not say what its answer is of.");
            $this->assertNotSame('', $explanation->summary, "Explainer [{$key}] does not say how it got there.");
            $this->assertNotSame('', $explanation->movesThis, "Explainer [{$key}] does not say what would change it.");
            $this->assertNotSame('', $explanation->title, "Explainer [{$key}] has no title.");
        }
    }
}
