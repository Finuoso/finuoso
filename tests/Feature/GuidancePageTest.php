<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Models\UserNudge;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The snapshot cache and the surface it made possible.
 *
 * The cache is asserted behaviourally rather than by counting queries: warm it,
 * change the underlying data behind its back, and check the page still says what
 * it said. That is the actual contract — a stale answer within the TTL — and it
 * cannot pass for the wrong reason the way a query count can.
 */
class GuidancePageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    // ------------------------------------------------------------------- cache

    public function test_the_snapshot_is_reused_across_requests(): void
    {
        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');

        // Behind the cache's back: no controller ran, so nothing dropped it.
        Category::factory()->for($this->user)->create();
        $this->startNewRequest();

        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');
    }

    public function test_the_snapshot_expires_with_the_ttl(): void
    {
        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');

        Category::factory()->for($this->user)->create();

        $this->travel((int) config('finuoso.guidance.cache_ttl') + 60)->seconds();
        $this->startNewRequest();

        $this->get('/dashboard')->assertOk()->assertDontSee('Set up your categories');
    }

    public function test_answering_a_nudge_drops_the_snapshot(): void
    {
        $this->get('/dashboard')->assertOk();
        $this->assertTrue(Cache::has($this->cacheKey()));

        $this->putJson('/guidance/set-up-categories', ['action' => 'snooze'])->assertOk();

        // Otherwise the surfaces would keep drawing it for the rest of the TTL,
        // which is the one staleness a user would read as the button not working.
        $this->assertFalse(Cache::has($this->cacheKey()));
    }

    public function test_turning_accounts_off_drops_the_snapshot(): void
    {
        $this->get('/dashboard')->assertOk();
        $this->assertTrue(Cache::has($this->cacheKey()));

        // The one settings write that changes *which rules exist*: a cached
        // snapshot would keep drawing an account-gated nudge whose CTA now 404s.
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);

        $this->assertFalse(Cache::has($this->cacheKey()));
    }

    public function test_guidance_turned_off_never_writes_an_entry(): void
    {
        $this->turnGuidanceOff();

        $this->get('/dashboard')->assertOk();

        $this->assertFalse(Cache::has($this->cacheKey()));
    }

    // -------------------------------------------------------------------- page

    public function test_the_page_lists_what_is_showing_and_hides_waiting_and_all_clear(): void
    {
        $this->get('/guidance')
            ->assertOk()
            ->assertSee('Showing now')
            ->assertSee('Set up categories')
            // Waiting and All clear are dropped from the page entirely — neither
            // names anything a reader can act on, and both only grow with the
            // registry. A rule waiting on a prerequisite (over-budget, with no
            // categories yet) must not appear under either label.
            ->assertDontSee('Waiting')
            ->assertDontSee('Categories running over budget')
            ->assertDontSee('All clear');
    }

    public function test_a_rule_the_user_has_satisfied_is_not_shown_at_all(): void
    {
        // Categories wake create-budget; a budget then answers it, landing it in
        // Quiet — a state the page no longer renders a section for.
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->for($category)->create(['year' => now()->year]);

        $this->get('/guidance')
            ->assertOk()
            ->assertDontSee('All clear')
            ->assertDontSee("Create this year's budget");
    }

    public function test_a_snoozed_but_still_true_rule_is_shown_as_dismissed(): void
    {
        UserNudge::factory()->for($this->user)->create([
            'key' => 'set-up-categories',
            'snoozed_until' => today()->addDays(10),
        ]);

        $this->get('/guidance')
            ->assertOk()
            ->assertSee('Dismissed')
            ->assertSee('Not now — back on '.today()->addDays(10)->isoFormat('D MMM YYYY').' if it still applies.')
            ->assertSee('Show this again');
    }

    public function test_a_dismissed_once_rule_says_it_will_not_return(): void
    {
        // set-up-categories is Cadence::Once, so nothing brings it back on its
        // own — which is exactly what earns the restore control its existence.
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'set-up-categories']);

        $this->get('/guidance')
            ->assertOk()
            ->assertSee('Dismissed')
            ->assertSee('Got it — this one will not come back on its own.');
    }

    public function test_a_dismissed_cycle_rule_is_checked_again_rather_than_back(): void
    {
        // create-budget is Annually: the answer lapses on Jan 1, but the rule only
        // speaks then if it still applies, so the page must not promise it back.
        Category::factory()->for($this->user)->create();
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'create-budget']);

        $this->get('/guidance')
            ->assertOk()
            ->assertSee('Got it — checked again from '.today()->addYear()->startOfYear()->isoFormat('D MMM YYYY').'.')
            ->assertDontSee('back on '.today()->addYear()->startOfYear()->isoFormat('D MMM YYYY'));
    }

    public function test_the_page_says_so_when_guidance_is_turned_off(): void
    {
        $this->turnGuidanceOff();

        $this->get('/guidance')
            ->assertOk()
            ->assertSee('Suggestions are turned off')
            ->assertDontSee('Showing now');
    }

    public function test_the_page_needs_a_signed_in_user(): void
    {
        auth()->logout();

        $this->get('/guidance')->assertRedirect('/login');
    }

    // ----------------------------------------------------------------- restore

    public function test_restore_reopens_a_dismissed_rule(): void
    {
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'set-up-categories']);

        $this->putJson('/guidance/set-up-categories', ['action' => 'restore'])
            ->assertOk()
            ->assertJson(['state' => UserNudge::STATE_OPEN]);

        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');
    }

    public function test_restore_is_not_blocked_by_a_rule_that_cannot_be_dismissed(): void
    {
        // dismissible() guards *waving guidance away*. Taking that back is the
        // opposite move, so the 403 must not apply to it.
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'set-up-categories']);

        $this->putJson('/guidance/set-up-categories', ['action' => 'restore'])->assertOk();
    }

    public function test_an_unknown_action_is_rejected(): void
    {
        $this->putJson('/guidance/set-up-categories', ['action' => 'obliterate'])
            ->assertStatus(422);
    }

    // ----------------------------------------------------------------- refresh

    public function test_refresh_recomputes_the_snapshot(): void
    {
        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');

        Category::factory()->for($this->user)->create();

        $this->post('/guidance/refresh')->assertRedirect(route('guidance.index'));

        $this->get('/dashboard')->assertOk()->assertDontSee('Set up your categories');
    }

    public function test_refresh_is_throttled(): void
    {
        $this->post('/guidance/refresh')->assertRedirect(route('guidance.index'))
            ->assertSessionHas('status', 'Suggestions rechecked.');

        // Recomputing is the expensive path this whole feature exists to avoid,
        // so the one button that forces it is held down between presses.
        $this->post('/guidance/refresh')->assertRedirect(route('guidance.index'))
            ->assertSessionHas('status', 'Just checked — give it a moment.');
    }

    public function test_the_refresh_button_carries_the_remaining_cooldown(): void
    {
        // The server renders the wait, so the limit is visible with JavaScript
        // off and the page's script only has to undo it when the clock runs out.
        $this->get('/guidance')->assertOk()->assertSee('data-refresh-in="0"', false);

        $this->post('/guidance/refresh');

        $this->get('/guidance')->assertOk()->assertDontSee('data-refresh-in="0"', false);
    }

    // ------------------------------------------------------------------ widget

    public function test_the_widget_caps_its_list_and_links_to_the_page(): void
    {
        config(['finuoso.guidance.widget_limit' => 1]);

        // Categories plus no budget puts at least two rules in play at once.
        Category::factory()->count(2)->for($this->user)->create();

        $html = $this->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('See all suggestions', $html);
        $this->assertStringContainsString(route('guidance.index'), $html);
    }

    /**
     * Deliberately a literal rather than a read of GuidanceEvaluator's private
     * constant: this failing is the tripwire that makes someone changing the
     * snapshot's shape notice the version, and a test that derived the key
     * would pass happily through a forgotten bump.
     */
    private function cacheKey(): string
    {
        // Written out rather than read off the constant on purpose: bumping
        // CACHE_VERSION is an obligation with a silent failure mode, and having
        // to change it here too is one more place the bump gets noticed.
        return 'guidance:v16:'.$this->user->id;
    }

    /**
     * Drop the evaluator's per-request memo, leaving the cache alone.
     *
     * GuidanceEvaluator is a container singleton so that the banner and the
     * widget share one evaluation per page load. In production the container
     * itself is per-request, so the memo dies with it; in a test the application
     * is booted once and outlives every $this->get(), so the memo would answer
     * the second request and a cache test would pass without the cache being
     * consulted at all. forgetInstance() is what makes these requests
     * independent — forget() would take the cached entry with it, which is the
     * very thing under test.
     */
    private function startNewRequest(): void
    {
        $this->app->forgetInstance(GuidanceEvaluator::class);
    }

    /**
     * ViewPreference is read-only; the value lives in the settings row's JSON
     * column, which is how GuidanceEvaluatorTest sets it too. The relation is
     * unset because it may already have been resolved with no row behind it.
     */
    private function turnGuidanceOff(): void
    {
        $this->user->settings()->create(['view_preferences' => ['guidance.enabled' => false]]);
        $this->user->unsetRelation('settings');
    }
}
