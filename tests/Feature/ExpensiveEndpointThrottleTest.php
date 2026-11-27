<?php

namespace Tests\Feature;

use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The ceilings on the endpoints that cost real CPU.
 *
 * WebThrottleTest covers the 300/min backstop, AuthThrottleTest the
 * unauthenticated surface. These are the authenticated endpoints that compose a
 * real projection per request rather than reading one, and every case here
 * answered 200 forever before the limiters existed: on a 1 vCPU host that is a
 * self-inflicted availability risk needing no malice, only a curious user with
 * a slider.
 *
 * Buckets do not leak between cases — TestCase::setUp() calls Cache::flush() and
 * CACHE_STORE is array, so each test starts on a fresh allowance.
 */
class ExpensiveEndpointThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The production figures are 20 and 6. What is under test is the keying,
        // the scope and the 429's shape, none of which depend on the number, and
        // a test that spent the real allowance would be twenty page renders.
        config()->set('finuoso.limits.expensive_page_per_minute', 2);
        config()->set('finuoso.limits.simulation_per_minute', 2);

        // One run is a thousand full-horizon walks at the real setting.
        config()->set('finuoso.retirement.monte_carlo.trials', 20);
    }

    private function seedRetirement(): void
    {
        RetirementPlan::factory()->for(auth()->user())->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
        RetirementAccount::factory()->for(auth()->user())->create(['balance' => 250000]);
    }

    private function simulationUrl(float $spend = 4000): string
    {
        return '/retirement/simulation?'.http_build_query([
            'course' => 'current',
            'monthly_contribution' => 1200,
            'retirement_spend_monthly' => $spend,
        ]);
    }

    public function test_the_debt_overview_is_capped(): void
    {
        $this->signIn();

        $this->get('/debt-advisor')->assertOk();
        $this->get('/debt-advisor')->assertOk();
        $this->get('/debt-advisor')->assertStatus(429);
    }

    public function test_the_retirement_overview_is_capped(): void
    {
        $this->signIn();

        $this->get('/retirement')->assertOk();
        $this->get('/retirement')->assertOk();
        $this->get('/retirement')->assertStatus(429);
    }

    public function test_the_two_overviews_share_one_bucket(): void
    {
        // One limiter rather than one per page, deliberately: the cost is the
        // same shape and a caller alternating between them is the same caller.
        $this->signIn();

        $this->get('/debt-advisor')->assertOk();
        $this->get('/retirement')->assertOk();
        $this->get('/debt-advisor')->assertStatus(429);
    }

    public function test_an_ordinary_page_is_not_caught_by_the_page_limiter(): void
    {
        // The limiter is scoped to the routes that earn it. If this ever starts
        // 429ing, it has been attached to the group instead of the route.
        $this->signIn();

        for ($i = 0; $i < 5; $i++) {
            $this->get('/dashboard')->assertOk();
        }
    }

    public function test_the_page_ceiling_is_per_user(): void
    {
        // The mistake already made once with the login limiter: a shared bucket
        // would let one member of a household lock out the rest.
        $first = $this->signIn();
        $this->get('/debt-advisor')->assertOk();
        $this->get('/debt-advisor')->assertOk();
        $this->get('/debt-advisor')->assertStatus(429);

        $second = $this->signIn();
        $this->assertNotSame($first->id, $second->id);
        $this->get('/debt-advisor')->assertOk();
    }

    public function test_the_simulation_is_capped_on_its_own_budget(): void
    {
        $this->signIn();
        $this->seedRetirement();

        // Distinct figures each time, so the engine's own cache cannot be what
        // makes these cheap — this has to be the limiter.
        $this->getJson($this->simulationUrl(4000))->assertOk();
        $this->getJson($this->simulationUrl(4500))->assertOk();
        $this->getJson($this->simulationUrl(5000))->assertStatus(429);
    }

    public function test_the_simulation_refusal_carries_a_sentence_the_chart_can_print(): void
    {
        // resources/js/api.js reads body.message off any sub-500 response and
        // retirement-simulation.js prints it under the chart. Without the
        // limiter's response() callback the reader gets "Too Many Requests",
        // which reads as the feature being broken rather than as being busy.
        $this->signIn();
        $this->seedRetirement();

        $this->getJson($this->simulationUrl(4000))->assertOk();
        $this->getJson($this->simulationUrl(4500))->assertOk();

        $response = $this->getJson($this->simulationUrl(5000))->assertStatus(429);

        $this->assertStringContainsString(
            'give it a moment',
            $response->json('message') ?? '',
        );
    }

    public function test_the_simulation_has_its_own_bucket_not_the_page_one(): void
    {
        // Two budgets because they are two kinds of expensive. Spending the
        // page allowance must not close the button, or a reader who looked at
        // the Overview twice could not run the thing the Overview is for.
        $this->signIn();
        $this->seedRetirement();

        $this->get('/retirement')->assertOk();
        $this->get('/retirement')->assertOk();
        $this->get('/retirement')->assertStatus(429);

        $this->getJson($this->simulationUrl(4000))->assertOk();
    }

    public function test_the_handles_are_quantized_before_the_engine_runs(): void
    {
        // A caller walking cents would otherwise be a fresh thousand-walk
        // recompute and a fresh `cache` row per value. Rounding the input rather
        // than the cache key is what keeps "what was asked" and "what was
        // answered" one sentence — so the echo has to report the rounded figure.
        $this->signIn();
        $this->seedRetirement();

        $first = $this->getJson('/retirement/simulation?'.http_build_query([
            'course' => 'current',
            'monthly_contribution' => 1200.01,
            'retirement_spend_monthly' => 4000.01,
        ]))->assertOk()->json();

        // Cast because a whole-number float JSON-encodes without its decimal and
        // comes back an int; what is being pinned is the value, not the type.
        $this->assertSame(1200.0, (float) $first['contribution']);
        $this->assertSame(4000.0, (float) $first['spend']);

        $second = $this->getJson('/retirement/simulation?'.http_build_query([
            'course' => 'current',
            'monthly_contribution' => 1199.99,
            'retirement_spend_monthly' => 3999.99,
        ]))->assertOk()->json();

        // Same question, so the same answer — the determinism the Monte Carlo
        // rule wants, and the cache hit that makes the second press free.
        $this->assertSame($first['contribution'], $second['contribution']);
        $this->assertSame($first['spend'], $second['spend']);
        $this->assertSame($first['success_rate'], $second['success_rate']);
    }

    public function test_the_429_page_renders_for_a_browser(): void
    {
        // resources/views/errors/ did not exist before this, so a reader who hit
        // a ceiling got the stock Symfony page, which reads like the site is down.
        $this->signIn();

        $this->get('/debt-advisor')->assertOk();
        $this->get('/debt-advisor')->assertOk();

        $this->get('/debt-advisor')
            ->assertStatus(429)
            ->assertSee('One moment')
            ->assertSee('Back to Finuoso');
    }
}
