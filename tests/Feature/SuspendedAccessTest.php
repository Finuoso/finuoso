<?php

namespace Tests\Feature;

use App\Models\SocialIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Tests\TestCase;

/**
 * That a suspended account cannot get back in, by any of the three doors.
 *
 * Enforcement is split across three places on purpose — EnsureNotSuspended is
 * the chokepoint that catches everything including the passkey ceremony, which
 * has no app-side hook at all, while the password and Google paths refuse for
 * themselves so the reader is told the truth rather than signed in and then
 * thrown out. A lever with one door left open is worse than none, because it
 * will be believed.
 */
class SuspendedAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A failed login fires AlertOnAuthAnomaly; not what is under test.
        Mail::fake();
    }

    private function suspended(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'password' => Hash::make('the-real-password'),
            'suspended_at' => now(),
        ]);
    }

    public function test_an_open_session_is_refused_on_the_next_request(): void
    {
        $user = $this->signIn($this->suspended());

        $this->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_the_open_sessions_are_torn_down_too(): void
    {
        $user = $this->suspended();
        DB::table('sessions')->insert([
            'id' => 'elsewhere',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        $this->signIn($user);
        $this->get('/dashboard');

        // Every session, not only the one that made this request: three open
        // browsers lose all three at the first request from any of them.
        $this->assertDatabaseMissing('sessions', ['id' => 'elsewhere']);
    }

    public function test_the_remember_token_is_cycled_so_a_cookie_cannot_revive_them(): void
    {
        // The half that is easy to miss. A remember-me cookie is validated
        // against users.remember_token and never against a session row, so
        // deleting sessions alone would let the next request quietly mint a new
        // one and the suspension would be a suggestion.
        $user = $this->suspended(['remember_token' => 'still-valid']);

        $this->signIn($user);
        $this->get('/dashboard');

        $this->assertNotSame('still-valid', $user->fresh()->remember_token);
    }

    public function test_a_json_request_gets_401_so_the_page_navigates(): void
    {
        // resources/js/api.js already treats 401 as "session gone, go to
        // /login" and navigates — which is exactly what has happened. A 403
        // would be surfaced as an error on a page whose state is already dead.
        $this->signIn($this->suspended());

        $this->getJson('/guidance')->assertStatus(401);
    }

    public function test_password_sign_in_is_refused_and_says_why(): void
    {
        $user = $this->suspended(['email' => 'suspended@example.test']);

        $this->post('/login', [
            'email' => 'suspended@example.test',
            'password' => 'the-real-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->assertStringContainsString(
            'suspended',
            collect(session('errors')->get('email'))->implode(' '),
        );
    }

    public function test_a_wrong_password_still_gets_the_generic_error(): void
    {
        // The anti-oracle property. Checking suspension *before* the password
        // would turn /login into a way for any caller to learn which addresses
        // are suspended, which is a list of accounts worth attacking elsewhere.
        $this->suspended(['email' => 'suspended@example.test']);

        $this->post('/login', [
            'email' => 'suspended@example.test',
            'password' => 'not-the-password',
        ])->assertSessionHasErrors('email');

        $this->assertStringNotContainsString(
            'suspended',
            collect(session('errors')->get('email'))->implode(' '),
        );
    }

    public function test_google_sign_in_is_refused(): void
    {
        $user = $this->suspended(['email' => 'suspended@example.test']);
        SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);

        $oauthUser = (new OAuthUser)->map([
            'id' => 'google-123',
            'email' => $user->email,
            'name' => 'Person Example',
            'avatar' => 'https://example.com/avatar.png',
        ]);
        $oauthUser->user = ['email_verified' => true];
        Socialite::shouldReceive('driver->user')->andReturn($oauthUser);

        $this->get('/auth/google/callback')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_passkey_sign_in_is_caught_by_the_middleware(): void
    {
        // The honest shape. The package owns the ceremony and there is no
        // pre-authentication hook — PasskeyVerified fires after the fact, where
        // a listener cannot compose a response — so unlike the password and
        // Google paths this one is *not* refused at the door. It succeeds, and
        // the very next request is refused, because /passkeys/login redirects to
        // `/` and that is a web route.
        //
        // This is the whole reason EnsureNotSuspended is appended to the web
        // group rather than to the auth route group, which the passkey ceremony
        // sits outside of entirely. A future move would break it silently, and
        // this case is what would notice.
        $user = $this->suspended(['password' => null]);
        $passkey = $user->passkeys()->create([
            'name' => 'Passkey',
            'credential_id' => Str::random(32),
            'credential' => ['publicKey' => 'fake-key'],
        ]);

        event(new PasskeyVerified($user, $passkey));
        $this->actingAs($user);

        $this->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_the_health_endpoint_is_untouched(): void
    {
        // The assertion that catches EnsureNotSuspended being made global
        // instead of appended to the web group. /up is polled by the nginx
        // healthcheck and gated on by deploy.sh; a user lookup in front of it
        // costs a database connection on every poll.
        $this->signIn($this->suspended());

        $this->get('/up')->assertOk();
    }

    public function test_an_ordinary_account_is_unaffected(): void
    {
        $this->signIn(User::factory()->create());

        $this->get('/dashboard')->assertOk();
    }

    public function test_reinstating_lets_them_back_in(): void
    {
        $user = $this->suspended(['email' => 'back@example.test']);
        $user->forceFill(['suspended_at' => null])->save();

        $this->post('/login', [
            'email' => 'back@example.test',
            'password' => 'the-real-password',
        ]);

        $this->assertAuthenticatedAs($user);
    }
}
