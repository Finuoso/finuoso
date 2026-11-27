<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Administrators must have TOTP enrolled before the admin pages open.
 *
 * This is the app's answer to the "decide 2FA policy for admins" line that sat
 * open in the hosting operator's hardening checklist through two tiers. The design constraint that
 * shapes every case here is that it must never be a lockout: the admin surface
 * is the one that can invite strangers onto the platform, and refusing an
 * administrator who has not yet enrolled — with a 403, on an app whose only
 * administrator is exactly that person — would be a self-inflicted outage with
 * no recovery path short of tinker on the host.
 */
class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        'settings.status',
        'settings.invitations',
        'settings.users',
    ];

    private function admin(bool $withTotp = false, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['is_admin' => true]);

        if ($withTotp) {
            $user->forceFill([
                'two_factor_secret' => Crypt::encryptString('secret'),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }

        return $user;
    }

    public function test_an_admin_without_totp_is_redirected_not_refused(): void
    {
        $this->signIn($this->admin());

        foreach (self::PAGES as $page) {
            $this->get(route($page))
                ->assertRedirect(route('settings.security').'#two-factor')
                ->assertSessionHas('admin_2fa_required');
        }
    }

    public function test_an_admin_with_confirmed_totp_passes(): void
    {
        $this->signIn($this->admin(withTotp: true));
        RecentAuthentication::stamp();

        foreach (self::PAGES as $page) {
            $this->get(route($page))->assertOk();
        }
    }

    public function test_a_started_but_unconfirmed_enrollment_does_not_count(): void
    {
        // The case a raw two_factor_secret check would wave through. Fortify's
        // hasEnabledTwoFactorAuthentication() reads two_factor_confirmed_at
        // because config/fortify.php sets 'confirm' => true.
        $user = $this->admin();
        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString('secret'),
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->signIn($user);

        $this->get(route('settings.invitations'))
            ->assertRedirect(route('settings.security').'#two-factor');
    }

    public function test_a_non_admin_gets_403_and_is_not_redirected(): void
    {
        // Pins the middleware ordering. If RequiresTwoFactorForAdmins ran before
        // the `can:`, an ordinary user would be told to enroll 2FA for a page
        // they could never reach either way.
        $this->signIn(User::factory()->create(['is_admin' => false]));

        foreach (self::PAGES as $page) {
            $this->get(route($page))->assertForbidden();
        }
    }

    public function test_a_passkey_does_not_substitute_for_totp(): void
    {
        // Pins the recommendation so reversing it has to be deliberate.
        // /passkeys/login is a complete sign-in, so a passkey is an additional
        // single-factor door rather than a second factor — the opposite of what
        // this policy buys. See the middleware's docblock.
        $user = $this->admin();
        $user->passkeys()->create([
            'name' => 'Passkey',
            'credential_id' => Str::random(32),
            'credential' => ['publicKey' => 'fake-key'],
        ]);

        $this->signIn($user);

        $this->get(route('settings.users'))
            ->assertRedirect(route('settings.security').'#two-factor');
    }

    public function test_the_admin_keeps_their_own_account_entirely(): void
    {
        // The requirement is about the admin surface, not about the person. An
        // administrator who has not enrolled must not be locked out of their own
        // budget while they go and do it.
        $this->signIn($this->admin());

        $this->get('/dashboard')->assertOk();
        $this->get(route('settings.general'))->assertOk();
        $this->get(route('settings.security'))->assertOk();
    }

    public function test_the_security_page_is_reachable_so_the_redirect_can_land(): void
    {
        // The anti-loop property, the one /settings/data already records: a
        // guarded page whose guard sends you to a page that is itself guarded is
        // a redirect loop, and this redirect's whole purpose is to be fixable.
        $this->signIn($this->admin());

        $this->get(route('settings.security'))
            ->assertOk()
            ->assertSee('id="two-factor"', false);
    }

    public function test_a_passwordless_admin_can_reach_the_enrollment_endpoints(): void
    {
        // The real hazard in this change. Fortify puts `password.confirm` on its
        // two-factor routes whenever the feature's confirmPassword option is set
        // — and it is — so a Google- or passkey-only admin would be sent to
        // enroll, then bounced to a password form it can never satisfy, and
        // locked out of the admin surface for good. bootstrap/app.php rebinds
        // that alias onto RequiresRecentAuthentication for exactly this.
        $user = $this->admin(attributes: ['password' => null]);

        $this->signIn($user);
        RecentAuthentication::stamp();

        $this->postJson('/user/two-factor-authentication')->assertSuccessful();

        $this->assertNotNull($user->fresh()->two_factor_secret);
    }

    public function test_a_passwordless_admin_without_a_fresh_factor_is_told_to_sign_in(): void
    {
        // Not sent to a password form — told the truth. Same branch the
        // passkey and data surfaces already take.
        $user = $this->admin(attributes: ['password' => null]);

        $this->signIn($user);
        session()->forget('auth.password_confirmed_at');

        $this->postJson('/user/two-factor-authentication')->assertForbidden();

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_the_policy_can_be_turned_off(): void
    {
        // The operator lever for the one case where this design is wrong on a
        // live host. Default is on, deliberately against this repo's usual
        // off-by-default convention for operator settings.
        config()->set('finuoso.admin.require_two_factor', false);

        $this->signIn($this->admin());
        RecentAuthentication::stamp();

        $this->get(route('settings.invitations'))->assertOk();
    }
}
