<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function currentOtp(string $encryptedSecret): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($encryptedSecret));
    }

    public function test_enabling_requires_a_recently_proved_factor(): void
    {
        // 403 rather than Laravel's 423, and the change is deliberate:
        // bootstrap/app.php rebinds the `password.confirm` alias that Fortify
        // puts on these routes onto App\Http\Middleware\RequiresRecentAuthentication,
        // because a Google- or passkey-only account has no password to confirm
        // and would be locked out of enrolling TOTP for good — which admin 2FA
        // enforcement turns into a lockout from the admin surface.
        //
        // 403 is what that guard answers everywhere else (passkeys, social
        // linking, Settings → Your data), so this makes the four agree. The
        // browser half is unaffected: resources/js/api.js reads body.message off
        // any sub-500 response, and the security page prints it either way.
        $this->signIn();

        $this->postJson('/user/two-factor-authentication')->assertStatus(403);
    }

    public function test_full_enable_confirm_and_challenge_flow(): void
    {
        $user = $this->signIn();

        $this->post('/user/confirm-password', ['password' => 'password']);
        $this->post('/user/two-factor-authentication');

        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);

        // While pending, the settings page shows the QR code and setup key
        $this->get('/settings/security')
            ->assertOk()
            ->assertSee('Scan the QR code')
            ->assertSee('Recovery codes');

        $this->post('/user/confirmed-two-factor-authentication', [
            'code' => $this->currentOtp($user->two_factor_secret),
        ]);
        $this->assertNotNull($user->refresh()->two_factor_confirmed_at);

        // A fresh password login now stops at the two-factor challenge
        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->get('/two-factor-challenge')->assertOk()->assertSee('Two-factor authentication');

        // Fortify caches used codes to block replays; the confirmation above burned
        // the current 30-second window's code, so clear it to reuse the same OTP.
        Cache::flush();

        $this->post('/two-factor-challenge', [
            'code' => $this->currentOtp($user->two_factor_secret),
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_recovery_code_completes_the_challenge(): void
    {
        $user = $this->signIn();

        $this->post('/user/confirm-password', ['password' => 'password']);
        $this->post('/user/two-factor-authentication');
        $this->post('/user/confirmed-two-factor-authentication', [
            'code' => $this->currentOtp($user->refresh()->two_factor_secret),
        ]);

        $recoveryCode = $user->refresh()->recoveryCodes()[0];

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['recovery_code' => $recoveryCode])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        // The used code is rotated out
        $this->assertNotContains($recoveryCode, $user->refresh()->recoveryCodes());
    }

    public function test_invalid_challenge_code_is_rejected(): void
    {
        $user = $this->signIn();

        $this->post('/user/confirm-password', ['password' => 'password']);
        $this->post('/user/two-factor-authentication');
        $this->post('/user/confirmed-two-factor-authentication', [
            'code' => $this->currentOtp($user->refresh()->two_factor_secret),
        ]);

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_two_factor_can_be_disabled(): void
    {
        $user = $this->signIn();

        $this->post('/user/confirm-password', ['password' => 'password']);
        $this->post('/user/two-factor-authentication');
        $this->post('/user/confirmed-two-factor-authentication', [
            'code' => $this->currentOtp($user->refresh()->two_factor_secret),
        ]);

        $this->delete('/user/two-factor-authentication');

        $user->refresh();
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
    }
}
