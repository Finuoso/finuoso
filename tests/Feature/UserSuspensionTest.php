<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UserSuspender;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The operator's lever over an existing account.
 *
 * Before this existed the only response to an abusive or compromised beta
 * account was direct DB surgery on the production host — see the hosting operator's hardening checklist.
 */
class UserSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->adminWithTotp();
        // A second administrator, so the last-admin guard is not what every
        // other case in this file is quietly testing.
        User::factory()->create(['is_admin' => true]);
    }

    /**
     * Sign in as an administrator with a freshly proved factor.
     *
     * Every write on this page is behind RequiresRecentAuthentication:admin, and
     * actingAs() stamps nothing — so without this each case would be testing the
     * step-up guard rather than the thing it names. The guard has its own case
     * below, which deliberately does *not* call this.
     */
    /**
     * An administrator who can reach the admin pages at all — TOTP enrolled,
     * since RequiresTwoFactorForAdmins gates every route in this file.
     */
    private function adminWithTotp(): User
    {
        $user = User::factory()->create(['is_admin' => true]);

        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString('test-secret'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }

    private function signInFresh(?User $user = null): User
    {
        $user = $this->signIn($user ?? $this->admin);
        RecentAuthentication::stamp();

        return $user;
    }

    private function seedSession(User $user, string $id = 'sess-1'): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'x',
            'last_activity' => time(),
        ]);
    }

    public function test_suspending_stamps_the_column_and_clears_their_sessions(): void
    {
        $victim = User::factory()->create();
        $bystander = User::factory()->create();
        $this->seedSession($victim, 'theirs');
        $this->seedSession($bystander, 'someone-elses');

        $this->signInFresh();
        $this->post(route('settings.users.suspend', $victim))
            ->assertRedirect(route('settings.users'));

        $this->assertNotNull($victim->fresh()->suspended_at);
        $this->assertDatabaseMissing('sessions', ['id' => 'theirs']);

        // Only theirs. A lever that signs out the wrong people is a lever
        // nobody will reach for twice.
        $this->assertDatabaseHas('sessions', ['id' => 'someone-elses']);
    }

    public function test_suspending_cycles_the_remember_token(): void
    {
        // Deleting session rows alone is not enough: a remember-me cookie is
        // validated against this column and never against a session row, so
        // without cycling it the next request quietly mints a new session and
        // the suspension is a suggestion.
        $victim = User::factory()->create(['remember_token' => 'the-old-token']);

        $this->signInFresh();
        $this->post(route('settings.users.suspend', $victim));

        $this->assertNotSame('the-old-token', $victim->fresh()->remember_token);
    }

    public function test_reinstating_clears_the_column_but_restores_nothing(): void
    {
        $victim = User::factory()->create();
        $this->seedSession($victim);

        $this->signInFresh();
        $this->post(route('settings.users.suspend', $victim));
        $this->delete(route('settings.users.reinstate', $victim))
            ->assertRedirect(route('settings.users'));

        $this->assertNull($victim->fresh()->suspended_at);

        // Reversible, not transparent. Restoring a session revoked because the
        // account might be compromised would undo the half that mattered.
        $this->assertDatabaseCount('sessions', 0);
    }

    public function test_the_last_administrator_is_refused_by_the_service(): void
    {
        // Deliberately at the service rather than through the route, because
        // the route cannot reach this guard: `manage-users` requires an admin,
        // so whoever is posting is themselves an unsuspended administrator —
        // which means the target is never the last one. The only web request
        // that could trip it is an admin suspending themselves, and the self
        // guard catches that first.
        //
        // It still has to hold. The console has no such actor, and a future
        // caller (an API, a cleanup command) would have none either.
        User::query()->update(['is_admin' => false]);
        $sole = User::factory()->create(['is_admin' => true]);
        $actor = User::factory()->create();

        $this->expectExceptionMessage('only administrator account left');

        app(UserSuspender::class)->suspend($sole, $actor);
    }

    public function test_a_suspended_administrator_does_not_count_toward_the_roster(): void
    {
        // Otherwise the two guards are circumventable in sequence: suspend one
        // admin, and the other is suddenly "not the last" and can be suspended
        // too, leaving a deployment nobody can administer.
        User::query()->update(['is_admin' => false]);
        $first = User::factory()->create(['is_admin' => true]);
        $second = User::factory()->create(['is_admin' => true, 'suspended_at' => now()]);
        $actor = User::factory()->create();

        $this->assertTrue($second->fresh()->isSuspended());

        $this->expectExceptionMessage('only administrator account left');

        app(UserSuspender::class)->suspend($first, $actor);
    }

    public function test_an_admin_cannot_suspend_themselves(): void
    {
        $this->signInFresh();

        $this->post(route('settings.users.suspend', $this->admin))
            ->assertSessionHasErrors('user');

        $this->assertNull($this->admin->fresh()->suspended_at);
    }

    public function test_sessions_can_be_revoked_without_suspending(): void
    {
        // The compromised-account case where the account itself is fine.
        $victim = User::factory()->create();
        $this->seedSession($victim);

        $this->signInFresh();
        $this->delete(route('settings.users.sessions.destroy', $victim))
            ->assertRedirect(route('settings.users'));

        $this->assertDatabaseCount('sessions', 0);
        $this->assertNull($victim->fresh()->suspended_at);
    }

    public function test_a_non_admin_is_refused_every_action(): void
    {
        $victim = User::factory()->create();
        $this->signIn(User::factory()->create(['is_admin' => false]));

        $this->get(route('settings.users'))->assertForbidden();
        $this->post(route('settings.users.suspend', $victim))->assertForbidden();
        $this->delete(route('settings.users.reinstate', $victim))->assertForbidden();
        $this->delete(route('settings.users.sessions.destroy', $victim))->assertForbidden();

        $this->assertNull($victim->fresh()->suspended_at);
    }

    public function test_the_writes_need_a_recently_proved_factor(): void
    {
        $victim = User::factory()->create();

        $this->signIn($this->admin);
        session()->forget('auth.password_confirmed_at');

        // Sent to the confirmation form rather than bounced back with an error
        // the page offers no way to act on — the dead end a browser pass caught.
        // `url.intended` is the page, not the action, since an intended URL is
        // always replayed as a GET and resuming this POST would 405.
        $this->post(route('settings.users.suspend', $victim))
            ->assertRedirect(route('password.confirm'));

        $this->assertNull($victim->fresh()->suspended_at);
        $this->assertSame(route('settings.users'), session('url.intended'));
    }

    public function test_a_passwordless_admin_is_told_to_sign_in_rather_than_sent_to_a_form(): void
    {
        // The branch that keeps the fix from becoming its own lockout: a Google-
        // or passkey-only admin has no password and would meet a form it can
        // never satisfy.
        $victim = User::factory()->create();
        $admin = $this->adminWithTotp();
        $admin->forceFill(['password' => null])->save();

        $this->signIn($admin);
        session()->forget('auth.password_confirmed_at');

        $this->post(route('settings.users.suspend', $victim))
            ->assertRedirect(route('settings.users'))
            ->assertSessionHasErrors('admin');

        $this->assertNull($victim->fresh()->suspended_at);
    }

    public function test_the_page_itself_needs_no_fresh_factor(): void
    {
        // A guarded page whose guard falls back to that same page is a redirect
        // loop — the one /settings/data already records.
        $this->signIn($this->admin);
        session()->forget('auth.password_confirmed_at');

        $this->get(route('settings.users'))->assertOk();
    }

    /**
     * The actions cell cannot wrap, so on a phone it set the table's minimum width
     * and cut Email to a few characters a line; the rows stack below md instead
     * (the table-stack rule).
     */
    public function test_the_people_table_stacks_on_a_phone(): void
    {
        User::factory()->create();
        $this->signIn($this->admin);

        $this->get(route('settings.users'))
            ->assertOk()
            ->assertSee('table-stack', false)
            ->assertSee('stack-actions', false);
    }

    public function test_the_console_can_suspend_the_last_administrator_with_force(): void
    {
        User::query()->update(['is_admin' => false]);
        $sole = User::factory()->create(['is_admin' => true, 'email' => 'sole@example.test']);

        $this->artisan('finuoso:suspend', ['email' => 'sole@example.test'])
            ->assertExitCode(1);
        $this->assertNull($sole->fresh()->suspended_at);

        $this->artisan('finuoso:suspend', ['email' => 'sole@example.test', '--force' => true])
            ->assertExitCode(0);
        $this->assertNotNull($sole->fresh()->suspended_at);
    }
}
