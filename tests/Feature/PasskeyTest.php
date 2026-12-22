<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passkeys\Events\PasskeyVerified;
use Tests\TestCase;

class PasskeyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Minimal credential row; full register/verify ceremonies need a real
     * authenticator, so they are exercised manually in a browser.
     */
    private function fakeCredential(User $user, string $name = 'Passkey'): int
    {
        return $user->passkeys()->create([
            'name' => $name,
            'credential_id' => Str::random(32),
            'credential' => ['publicKey' => 'fake-key'],
        ])->getKey();
    }

    /**
     * Passkey management requires a recently-proved strong factor
     * (RequiresRecentAuthentication), which signing in during a test does not
     * stamp on its own.
     */
    private function withFreshFactor(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_register_options_require_authentication(): void
    {
        $this->getJson('/user/passkeys/options')->assertUnauthorized();
    }

    public function test_register_options_return_a_challenge(): void
    {
        $this->signIn();

        $this->withFreshFactor()
            ->getJson('/user/passkeys/options')
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge', 'user' => ['id']]]);
    }

    public function test_the_user_handle_survives_being_read_as_text(): void
    {
        // iOS Safari reads the handle as UTF-8 and mangles raw bytes, so a
        // passkey registered with a binary one could never sign in again.
        $this->signIn();

        $id = $this->withFreshFactor()->getJson('/user/passkeys/options')->json('options.user.id');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', base64_decode(strtr($id, '-_', '+/')));
    }

    public function test_login_options_are_available_to_guests(): void
    {
        // Discoverable credentials: no email-first step, so the challenge carries
        // no allowCredentials list and the login page can offer one button.
        $this->getJson('/passkeys/login/options')
            ->assertOk()
            ->assertJsonStructure(['options' => ['challenge']])
            ->assertJsonPath('options.allowCredentials', []);
    }

    public function test_settings_page_lists_passkeys(): void
    {
        $user = $this->signIn();
        $this->fakeCredential($user, 'Work laptop');

        $this->get('/settings/security')
            ->assertOk()
            ->assertSee('Work laptop');
    }

    public function test_passkey_can_be_removed_when_a_password_exists(): void
    {
        $user = $this->signIn();
        $id = $this->fakeCredential($user);

        $this->withFreshFactor()->delete("/user/passkeys/{$id}")->assertRedirect();

        $this->assertDatabaseMissing('passkeys', ['id' => $id]);
    }

    public function test_last_passkey_of_a_passwordless_account_cannot_be_removed(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $id = $this->fakeCredential($user);

        $this->withFreshFactor()
            ->delete("/user/passkeys/{$id}")
            ->assertSessionHasErrors('passkey');

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    }

    public function test_a_passwordless_account_can_remove_a_passkey_it_does_not_depend_on(): void
    {
        // The guard is "last way in", not "has a password" — a second passkey is
        // itself a way in, so the first becomes removable.
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $first = $this->fakeCredential($user);
        $this->fakeCredential($user);

        $this->withFreshFactor()->delete("/user/passkeys/{$first}")->assertRedirect();

        $this->assertDatabaseMissing('passkeys', ['id' => $first]);
    }

    public function test_cannot_remove_someone_elses_passkey(): void
    {
        $other = User::factory()->create();
        $id = $this->fakeCredential($other);

        $this->signIn();
        $this->withFreshFactor()->delete("/user/passkeys/{$id}")->assertForbidden();

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    }

    public function test_a_passwordless_account_can_reach_passkey_registration(): void
    {
        // The package's default management middleware is `password.confirm`, which
        // a null-password account can never satisfy — it would be locked out of the
        // one feature passwordless sign-in exists to provide.
        $this->signIn(User::factory()->create(['password' => null]));

        $this->withFreshFactor()->getJson('/user/passkeys/options')->assertOk();
    }

    public function test_a_stale_session_cannot_manage_passkeys(): void
    {
        // Enrolling a passkey grants permanent credentialed access, so a long-idle
        // stolen session must not be able to add one silently.
        $user = $this->signIn();
        $id = $this->fakeCredential($user);

        $stale = ['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1];

        $this->withSession($stale)->getJson('/user/passkeys/options')->assertForbidden();
        $this->withSession($stale)->delete("/user/passkeys/{$id}")->assertRedirect('/settings/security');

        $this->assertDatabaseHas('passkeys', ['id' => $id]);
    }

    public function test_a_stale_session_is_told_about_passkeys_not_two_factor(): void
    {
        // Fortify guards both surfaces with `password.confirm`, one alias for
        // two messages, so the middleware tells them apart by route.
        $this->signIn();
        $stale = ['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1];

        $this->withSession($stale)->getJson('/user/passkeys/options')
            ->assertForbidden()
            ->assertJsonPath('message', 'Please sign in again before changing your passkeys.');
        $this->withSession($stale)->postJson('/user/two-factor-authentication')
            ->assertForbidden()
            ->assertJsonPath('message', 'Please sign in again before changing two-factor authentication.');
    }

    public function test_fortify_runs_the_ceremonies_on_this_apps_settings(): void
    {
        // Fortify writes passkeys.* itself, from its own block or, for a key
        // that block lacks, from APP_URL, which would unbind every passkey.
        foreach (['relying_party_id', 'allowed_origins', 'user_handle_secret', 'timeout'] as $key) {
            $this->assertArrayHasKey($key, config('fortify.passkeys'));
            $this->assertSame(config("fortify.passkeys.{$key}"), config("passkeys.{$key}"), $key);
        }

        foreach (['passkey.registration-options', 'passkey.store', 'passkey.destroy'] as $route) {
            $this->assertContains('password.confirm', Route::getRoutes()->getByName($route)->gatherMiddleware(), $route);
        }
        foreach (['passkey.login-options', 'passkey.login', 'passkey.store'] as $route) {
            $this->assertContains('throttle:6,1', Route::getRoutes()->getByName($route)->gatherMiddleware(), $route);
        }
    }

    public function test_a_passkey_sign_in_counts_as_a_fresh_factor(): void
    {
        // What the old ceremony controller did inline; the event is now the seam,
        // and it is what lets a passwordless user set a password after signing in.
        $user = User::factory()->create(['password' => null]);
        $passkey = $user->passkeys()->create([
            'name' => 'Passkey',
            'credential_id' => Str::random(32),
            'credential' => ['publicKey' => 'fake-key'],
        ]);

        $this->travelTo(now(), function () use ($user, $passkey) {
            session(['auth.password_confirmed_at' => 0]);

            event(new PasskeyVerified($user, $passkey));

            $this->assertEqualsWithDelta(time(), session('auth.password_confirmed_at'), 2);
        });
    }
}
