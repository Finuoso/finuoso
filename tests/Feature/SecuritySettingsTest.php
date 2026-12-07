<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class SecuritySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_change_password_with_current_password(): void
    {
        $user = $this->signIn();

        $this->from('/settings/security')->put('/user/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect('/settings/security');

        $this->assertTrue(Hash::check('new-password-123', $user->refresh()->password));
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $this->signIn();

        $this->from('/settings/security')->put('/user/password', [
            'current_password' => 'not-my-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasErrorsIn('updatePassword', ['current_password']);
    }

    public function test_passwordless_account_can_set_a_first_password_after_fresh_auth(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null]));

        $this->get('/settings/security')->assertOk()->assertSee('Set password');

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->from('/settings/security')->put('/user/password', [
                'password' => 'first-password-123',
                'password_confirmation' => 'first-password-123',
            ])->assertRedirect('/settings/security');

        $this->assertTrue(Hash::check('first-password-123', $user->refresh()->password));
    }

    public function test_passwordless_first_password_requires_recent_authentication(): void
    {
        // A stolen idle session (no fresh strong factor) must not be able to plant
        // a first password on a Google/passkey-only account.
        $user = $this->signIn(User::factory()->create(['password' => null]));

        $this->from('/settings/security')->put('/user/password', [
            'password' => 'first-password-123',
            'password_confirmation' => 'first-password-123',
        ])->assertSessionHasErrorsIn('updatePassword', ['password']);

        $this->assertNull($user->refresh()->password);
    }

    /** Two other devices' session rows, as the database driver would hold them. */
    private function otherSessions(User $user): void
    {
        foreach (['laptop', 'phone'] as $id) {
            DB::table('sessions')->insert([
                'id' => "other-{$id}", 'user_id' => $user->id, 'ip_address' => '198.51.100.1',
                'user_agent' => 'Firefox', 'payload' => '', 'last_activity' => time(),
            ]);
        }
    }

    private function liveTokens(User $user): int
    {
        return DB::table('oauth_access_tokens')->where('user_id', $user->id)->where('revoked', false)->count();
    }

    public function test_signing_out_everywhere_else_ends_sessions_remember_me_and_apps_but_not_this_one(): void
    {
        [$user] = $this->apiToken();
        $this->signIn($user);
        $this->otherSessions($user);
        $token = $user->refresh()->remember_token;

        // No password asked: it only takes access away (the connected-app rule).
        $this->from('/settings/security')
            ->delete('/settings/security/other-sessions')
            ->assertRedirect('/settings/security')
            ->assertSessionHas('status', 'Signed out everywhere else: 2 other sessions, 1 app disconnected.');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertNotSame($token, $user->refresh()->remember_token);
        $this->assertSame(0, $this->liveTokens($user));
        $this->get('/settings/security')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_passwordless_account_can_sign_out_everywhere_else(): void
    {
        // It used to demand the password, which such an account does not have.
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $this->otherSessions($user);

        $this->get('/settings/security')
            ->assertOk()
            ->assertSee('Sign out everywhere else')
            ->assertDontSee('other_sessions_password');

        $this->delete('/settings/security/other-sessions')->assertRedirect('/settings/security');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_the_confirm_names_the_apps_that_will_be_disconnected(): void
    {
        [$user] = $this->apiToken();
        $this->signIn($user);

        $this->get('/settings/security')
            ->assertOk()
            ->assertSee('and disconnects Test client, which will have to be signed in again on its device', false);
    }

    public function test_this_devices_remember_me_survives_its_own_sign_out_of_the_others(): void
    {
        $user = $this->signIn();
        $user->forceFill(['remember_token' => 'old-token'])->save();
        $name = Auth::guard('web')->getRecallerName();
        $cookie = $user->id.'|old-token|'.Auth::guard('web')->hashPasswordForCookie($user->password);

        $response = $this->withCookie($name, $cookie)->delete('/settings/security/other-sessions');

        $fresh = $user->refresh()->remember_token;
        $this->assertNotSame('old-token', $fresh);
        $response->assertCookie($name);
        $this->assertStringStartsWith($user->id.'|'.$fresh.'|', $response->getCookie($name)->getValue());
    }

    public function test_changing_the_password_signs_out_everywhere_else(): void
    {
        [$user] = $this->apiToken();
        $user->forceFill(['password' => Hash::make('password')])->save();
        $this->signIn($user);
        $this->otherSessions($user);
        $token = $user->refresh()->remember_token;

        $this->from('/settings/security')->put('/user/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect('/settings/security');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertNotSame($token, $user->refresh()->remember_token);
        $this->assertSame(0, $this->liveTokens($user));
        $this->get('/settings/security')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_password_reset_signs_out_everywhere(): void
    {
        [$user] = $this->apiToken();
        $this->otherSessions($user);

        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'brand-new-password-1',
            'password_confirmation' => 'brand-new-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('brand-new-password-1', $user->refresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(0, $this->liveTokens($user));
    }
}
