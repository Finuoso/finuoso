<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The TokenMismatchException handler in bootstrap/app.php, and the flash partial
 * both layouts carry for it.
 *
 * A form's CSRF token is a snapshot of the session that rendered it, so a page
 * left open past SESSION_LIFETIME posts a token nothing matches. The stock 419
 * page is a dead end — no link back, and everything typed is gone — which is the
 * failure this turns into a redirect that says what happened.
 *
 * The exception is raised directly rather than by posting a wrong token, because
 * PreventRequestForgery short-circuits itself whenever the app is running its own
 * tests: there is no token to get wrong in here. What is under test is the
 * handler's contract, and that is the shape it actually has.
 */
class PageExpiredTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->post('/test-expired-token', function () {
            throw new TokenMismatchException('CSRF token mismatch.');
        });
    }

    public function test_a_guest_is_sent_back_to_the_sign_in_page_rather_than_a_419(): void
    {
        $this->post('/test-expired-token', ['email' => 'reader@example.test'])
            ->assertRedirect('/login')
            ->assertSessionHas('page_expired');
    }

    public function test_the_email_survives_so_it_need_not_be_typed_again(): void
    {
        // The whole cost of the old behavior was landing on a blank form having
        // already filled one in. A password manager refills the password; nothing
        // refills a hand-typed address.
        $this->post('/test-expired-token', ['email' => 'reader@example.test'])
            ->assertSessionHasInput('email', 'reader@example.test');
    }

    public function test_the_submitted_password_is_never_flashed(): void
    {
        // Flashed input is written to the session store and read back by old().
        // A near-miss password is as sensitive as the real one and has no business
        // being persisted anywhere — the same rule AuthAlertTest pins for the
        // anomaly mail.
        $response = $this->post('/test-expired-token', [
            'email' => 'reader@example.test',
            'password' => 'hunter2',
            'password_confirmation' => 'hunter2',
        ]);

        $response->assertSessionMissing('_old_input.password');
        $response->assertSessionMissing('_old_input.password_confirmation');
        $this->assertStringNotContainsString('hunter2', json_encode(session()->all()));
    }

    public function test_a_signed_in_user_goes_back_to_the_page_they_posted_from(): void
    {
        // Their session is alive — only the token went stale, which is what a
        // second tab signing in does. Sending them to /login would bounce them
        // off RedirectIfAuthenticated to their landing page, silently discarding
        // the page they were actually working on.
        $this->signIn();

        $this->from('/savings-goals')
            ->post('/test-expired-token', ['name' => 'Roof'])
            ->assertRedirect('/savings-goals')
            ->assertSessionHas('page_expired');
    }

    public function test_an_off_site_referer_does_not_become_the_redirect_target(): void
    {
        // url()->previous() falls back to the Referer header, and this handler's
        // own traffic is precisely the cross-origin posts where that header is
        // chosen by whoever built the form — so taking it unchecked turned an
        // expired page into an open redirect. `from()` sets the header without
        // seeding the session's previous URL, which is that exact shape.
        $this->signIn();

        $this->from('https://evil.example/harvest')
            ->post('/test-expired-token', ['name' => 'Roof'])
            ->assertRedirect(route('home'))
            ->assertSessionHas('page_expired');
    }

    public function test_ajax_callers_still_get_the_status_code(): void
    {
        // resources/js/api.js reads a 419 as "this page is stale, go sign in" and
        // navigates itself. Handing it a 302 to follow would replace that with a
        // login page parsed as JSON.
        $this->signIn();

        $this->postJson('/test-expired-token', ['name' => 'Roof'])->assertStatus(419);
    }

    public function test_both_layouts_render_the_message(): void
    {
        // The redirect can land on any page in the app, so the partial belongs to
        // the layouts rather than to any one view — the footer's reasoning.
        $this->withSession(['page_expired' => 'Session expired message.'])
            ->get('/login')
            ->assertOk()
            ->assertSee('Session expired message.');

        $this->actingAs(User::factory()->create())
            ->withSession(['page_expired' => 'Session expired message.'])
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Session expired message.');
    }

    public function test_the_sign_in_page_carries_the_pre_emptive_warning(): void
    {
        // The other half: resources/js/session-expiry.js reveals this before a
        // password is spent on a form that cannot accept it. Its own behavior is
        // covered by resources/js/session-expiry.test.js — what is pinned here is
        // that the element and the lifetime it measures against are actually
        // rendered, since the JS is a no-op without them.
        config(['session.lifetime' => 120]);

        $this->get('/login')
            ->assertOk()
            ->assertSee('id="sessionExpiryWarning"', false)
            ->assertSee('data-lifetime-minutes="120"', false);
    }
}
