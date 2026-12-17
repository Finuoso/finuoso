<?php

namespace Tests\Feature;

use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\InsuranceCoverageRunsOutRule;
use App\Guidance\Rules\InsuranceNoInsuredRule;
use App\Guidance\Rules\InsuranceUnderinsuredRule;
use App\Guidance\Severity;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The three life-insurance rules, and the property that lets a family of three
 * land at once: they are disjoint by construction, so a scenario draws at most
 * one of them.
 */
class InsuranceGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->year = (int) now()->year;
    }

    private function rule(string $class)
    {
        return app($class);
    }

    private function insured(string $name = 'Bryan'): InsuredPerson
    {
        return InsuredPerson::query()->firstOrCreate(['user_id' => $this->user->id, 'name' => $name]);
    }

    /**
     * A scenario needing $100,000 flat, with `$coverage` in force from a plan
     * whose term runs to `$termEndsIn` years out (null = no plan at all).
     */
    private function scenario(
        string $name = 'If Bryan dies',
        float $need = 100000,
        ?float $coverage = 100000,
        ?int $termEndsIn = 30,
        int $horizonYears = 25,
    ): InsuranceScenario {
        $plan = $coverage === null
            ? null
            : InsurancePolicyPlan::factory()->for($this->user)->create();

        $scenario = InsuranceScenario::factory()->for($this->user)->create([
            'name' => $name,
            'insured_id' => $this->insured()->id,
            'start_year' => $this->year,
            'end_year' => $this->year + $horizonYears,
            'policy_plan_id' => $plan?->id,
        ]);

        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => $need, 'growth_pct' => 0]);

        if ($plan !== null) {
            InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
                'insured_id' => $this->insured()->id,
                'coverage_amount' => $coverage,
                'start_year' => $this->year,
                'end_year' => $this->year + $termEndsIn,
            ]);
        }

        return $scenario;
    }

    // ----------------------------------------------------------- registration

    public function test_every_insurance_rule_is_registered(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        foreach ([
            'insurance-no-insured', 'insurance-coverage-runs-out', 'insurance-underinsured',
        ] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    /**
     * The registry is evaluated in full on the guidance page, so one rule
     * throwing on empty data takes the page down. These three each reach a
     * projector that walks a horizon, so an empty account is the case to pin.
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

        $this->assertTrue(true);
    }

    public function test_no_insurance_rule_speaks_before_the_planner_is_used(): void
    {
        foreach (app(GuidanceRegistry::class)->all() as $key => $rule) {
            if (! str_starts_with($key, 'insurance-')) {
                continue;
            }

            $this->assertNotNull(
                $rule->dormantReason($this->user),
                "[{$key}] is awake for a user who has never opened the insurance planner",
            );
        }
    }

    // -------------------------------------------------------------- no insured

    public function test_no_insured_fires_only_once_a_scenario_has_line_items(): void
    {
        $rule = $this->rule(InsuranceNoInsuredRule::class);

        $scenario = InsuranceScenario::factory()->for($this->user)->create([
            'name' => 'If Bryan dies', 'insured_id' => null,
        ]);

        // A scenario with nothing in it has no need, so there is nothing to say.
        $this->assertNotNull($rule->dormantReason($this->user));

        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000]);

        $this->assertNull($rule->dormantReason($this->user));

        $nudge = $rule->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertStringContainsString('If Bryan dies', $nudge->title);
        $this->assertSame($scenario->id, $nudge->context['scenario_id']);

        $scenario->update(['insured_id' => $this->insured()->id]);

        $this->assertNull($rule->evaluate($this->user));
    }

    /**
     * The reason this rule exists rather than being folded into the other two:
     * a scenario naming nobody counts *no* coverage, so it reports its whole
     * need as a gap. Reported as a shortfall it would tell a half-configured
     * user they are a million dollars short of cover they may well hold.
     */
    public function test_a_scenario_with_no_insured_draws_only_the_no_insured_rule(): void
    {
        $scenario = InsuranceScenario::factory()->for($this->user)->create([
            'insured_id' => null, 'start_year' => $this->year, 'end_year' => $this->year + 25,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000, 'growth_pct' => 0]);

        $this->assertNotNull($this->rule(InsuranceNoInsuredRule::class)->evaluate($this->user));
        $this->assertNotNull($this->rule(InsuranceUnderinsuredRule::class)->dormantReason($this->user));
        $this->assertNotNull($this->rule(InsuranceCoverageRunsOutRule::class)->dormantReason($this->user));
    }

    // --------------------------------------------------------- coverage cliff

    public function test_coverage_runs_out_fires_for_a_term_ending_before_the_need_does(): void
    {
        $this->scenario(termEndsIn: 4);

        $nudge = $this->rule(InsuranceCoverageRunsOutRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        // Named in the heading: a banner on the dashboard has no page around it to say so.
        $this->assertSame('Life insurance falls short from '.($this->year + 5), $nudge->title);
        $this->assertSame($this->year + 5, $nudge->context['first_gap_year']);
        $this->assertSame(100000.0, (float) $nudge->context['peak_gap']);
        // Covered today is the whole point: it fires before the gap opens.
        $this->assertStringContainsString('covered today', strtolower($nudge->body));
        // Level cover against a flat need is widest the year it stops, so the
        // peak year is the first gap year and must not be named twice.
        $this->assertSame(1, substr_count($nudge->body, (string) ($this->year + 5)));
    }

    public function test_coverage_runs_out_is_silent_for_cover_that_outlasts_the_need(): void
    {
        $this->scenario(termEndsIn: 30, horizonYears: 25);

        $this->assertNull($this->rule(InsuranceCoverageRunsOutRule::class)->evaluate($this->user));
    }

    /**
     * A cliff far enough out is not news once a year. See HORIZON_YEARS on the
     * rule for why the line is drawn at ten rather than the catalog's five.
     */
    public function test_a_distant_cliff_does_not_fire(): void
    {
        $this->scenario(termEndsIn: 15, horizonYears: 25);

        $this->assertNull($this->rule(InsuranceCoverageRunsOutRule::class)->evaluate($this->user));
    }

    public function test_the_soonest_cliff_leads_and_the_others_are_counted(): void
    {
        $this->scenario(name: 'Later', termEndsIn: 8);
        $this->scenario(name: 'Sooner', termEndsIn: 2);

        $nudge = $this->rule(InsuranceCoverageRunsOutRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Sooner', $nudge->body);
        $this->assertSame(2, $nudge->context['scenarios_affected']);
        $this->assertStringContainsString('1 other scenario has', $nudge->body);
    }

    // ------------------------------------------------------------ underinsured

    public function test_underinsured_fires_for_a_gap_open_today(): void
    {
        $this->scenario(need: 100000, coverage: 40000);

        $nudge = $this->rule(InsuranceUnderinsuredRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertSame('Your life insurance is $60,000.00 short', $nudge->title);
        $this->assertSame(60000.0, (float) $nudge->context['current_gap']);
    }

    public function test_the_no_coverage_baseline_is_reported_as_underinsured(): void
    {
        // Holding nothing against a real need is the plainest case there is, and
        // the copy must not assume a plan exists to fall short.
        $this->scenario(coverage: null);

        $nudge = $this->rule(InsuranceUnderinsuredRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('$100,000.00', $nudge->title);
    }

    public function test_the_largest_gap_leads(): void
    {
        $this->scenario(name: 'Smaller gap', need: 100000, coverage: 90000);
        $this->scenario(name: 'Bigger gap', need: 100000, coverage: 10000);

        $nudge = $this->rule(InsuranceUnderinsuredRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Bigger gap', $nudge->body);
        $this->assertSame(2, $nudge->context['scenarios_affected']);
    }

    /**
     * The disjointness the registry comment leans on: one requires a gap today,
     * the other requires none, so neither scenario below draws both.
     */
    public function test_the_two_coverage_rules_never_both_fire(): void
    {
        $runsOut = $this->rule(InsuranceCoverageRunsOutRule::class);
        $underinsured = $this->rule(InsuranceUnderinsuredRule::class);

        $this->scenario(name: 'Cliff ahead', termEndsIn: 3);

        $this->assertNotNull($runsOut->evaluate($this->user));
        $this->assertNull($underinsured->evaluate($this->user));

        InsuranceScenario::query()->delete();

        $this->scenario(name: 'Short today', need: 100000, coverage: 40000);

        $this->assertNull($runsOut->evaluate($this->user));
        $this->assertNotNull($underinsured->evaluate($this->user));
    }

    public function test_no_insurance_rule_reads_another_users_scenarios(): void
    {
        $other = User::factory()->create();
        $scenario = InsuranceScenario::factory()->for($other)->create(['insured_id' => null]);
        InsuranceLineItem::factory()->for($other)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 500000]);

        foreach ([InsuranceNoInsuredRule::class, InsuranceCoverageRunsOutRule::class, InsuranceUnderinsuredRule::class] as $class) {
            $rule = $this->rule($class);
            $this->assertNotNull($rule->dormantReason($this->user), $class.' woke for a foreign scenario');
        }
    }
}
