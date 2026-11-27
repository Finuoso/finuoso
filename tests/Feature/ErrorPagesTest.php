<?php

namespace Tests\Feature;

use App\Models\Account;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * No reader meets the stock Symfony error page: every 4xx without a page of
 * its own renders errors/4xx.blade.php inside the app, and every 5xx renders
 * the standalone errors/5xx.blade.php. Run with debug off, which is what
 * production shows — with it on, Laravel draws its own debug page instead.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    public function test_an_unknown_address_is_a_404_with_a_way_back(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee("We couldn't find that page")
            ->assertSee('Back to Finuoso')
            ->assertSee(route('home'), false)
            ->assertDontSee('<nav class="navbar', false);
    }

    public function test_a_write_to_an_unknown_address_stays_a_404(): void
    {
        // A catch-all GET route (Route::fallback) was tried so a signed-in
        // reader's 404 would open inside the app, and it turned this into a 405:
        // the router saw a route for the path, just not for the method. A miss
        // is a 404 whatever the method, and only a real wrong-method is a 405.
        $this->signIn();

        $this->post('/no-such-page')->assertNotFound();
        $this->put('/no-such-page')->assertNotFound();
    }

    public function test_a_404_inside_a_route_renders_inside_the_app_even_when_its_model_did_not_bind(): void
    {
        // Somebody else's account: the binding refuses it, so the route's
        // {account} is still the raw id when the app layout draws the 404.
        // The navbar's open-ledger highlight called ->is() on it and turned the
        // 404 into a 500.
        // An account of the reader's own, so the menu loop holding that
        // highlight has a row to draw.
        $user = $this->signIn();
        Account::factory()->for($user)->create();
        $theirs = Account::factory()->create();

        $this->get(route('ledger.index', $theirs->id))
            ->assertNotFound()
            ->assertSee("We couldn't find that page");
    }

    public function test_a_form_posted_to_an_address_that_does_not_take_it_says_nothing_was_saved_and_is_logged(): void
    {
        // The dev incident of 2026-10-28: a form reached /health-care-needs/87
        // without its spoofed PUT. /debts/{debt} takes PUT and DELETE only.
        Log::spy();
        $user = $this->signIn();

        $this->post('/debts/1', ['name' => 'x'])
            ->assertStatus(405)
            ->assertSee("That didn't go through")
            ->assertSee('Nothing was saved.')
            ->assertSee('Back to Finuoso')
            // Never the developer's message, which names the route.
            ->assertDontSee('Supported methods');

        Log::shouldHaveReceived('warning')->with('Method not allowed', Mockery::on(
            fn (array $context) => $context['method'] === 'POST' && $context['path'] === '/debts/1' && $context['user_id'] === $user->id,
        ))->once();
    }

    public function test_a_page_the_reader_may_not_open_is_a_403_inside_the_app(): void
    {
        $this->signIn();

        $this->get(route('settings.invitations'))
            ->assertForbidden()
            ->assertSee("You can't open this page")
            ->assertSee('Back to Finuoso');
    }

    public function test_json_callers_still_get_json(): void
    {
        $this->signIn();

        $this->postJson('/debts/1')->assertStatus(405)->assertJsonStructure(['message']);
        $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_a_crash_renders_the_standalone_page_and_never_the_exception(): void
    {
        Route::middleware('web')->get('/__test-crash', fn () => throw new RuntimeException('secret detail from the crash'));
        $this->signIn();

        $this->get('/__test-crash')
            ->assertStatus(500)
            ->assertSee('Something went wrong on our side')
            ->assertSee('Back to Finuoso')
            ->assertSee('Error 500')
            ->assertDontSee('secret detail from the crash')
            ->assertDontSee('<nav class="navbar', false);
    }

    public function test_maintenance_says_so(): void
    {
        Route::get('/__test-down', fn () => abort(503));

        $this->get('/__test-down')
            ->assertStatus(503)
            ->assertSee('Finuoso is being updated');
    }

    public function test_the_5xx_page_reads_nothing_that_could_be_what_failed(): void
    {
        // A 500 is often the database, the session or the asset build, and a
        // page that needs any of them to draw itself falls back to the stock
        // page. Pinned on the source, since a render in a healthy test cannot
        // show the page surviving a dead database.
        $source = file_get_contents(resource_path('views/errors/5xx.blade.php'));
        $template = preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        foreach (['@extends', '@include', '@vite', '<x-', 'auth(', 'route(', 'asset(', '@csrf', 'csrf_token', 'session(', '<script'] as $needle) {
            $this->assertStringNotContainsString($needle, $template, "errors/5xx must stand alone, but uses {$needle}");
        }
    }

    public function test_every_status_laravel_ships_a_page_for_is_overridden(): void
    {
        // Laravel's own errors:: namespace carries 401…503, and an exact status
        // wins over errors/4xx and errors/5xx — so without a file of the app's
        // own, a 404 or a 500 still drew the stock page. A framework upgrade
        // that ships one more status fails here rather than in production.
        $shipped = glob(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/[0-9]*.blade.php'));
        $this->assertNotEmpty($shipped);

        foreach ($shipped as $file) {
            $status = basename($file, '.blade.php');
            $this->assertFileExists(resource_path("views/errors/{$status}.blade.php"), "errors/{$status} is Laravel's stock page");
        }
    }

    public function test_csp_reports_are_not_held_to_a_csrf_token(): void
    {
        // The browser posts reports with no token. The forgery check stands
        // down under tests, which is how every report drawing a 419 → 302 in a
        // real browser went unnoticed; this reads the exclusion itself.
        $middleware = $this->app->make(PreventRequestForgery::class);

        $this->assertContains('csp-report', $middleware->getExcludedPaths());
    }
}
