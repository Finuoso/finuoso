<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    public function test_signing_out_other_sessions_requires_the_correct_password(): void
    {
        $this->signIn();

        $this->from('/settings/security')
            ->delete('/settings/security/other-sessions', ['password' => 'wrong'])
            ->assertSessionHasErrors('password');

        $this->from('/settings/security')
            ->delete('/settings/security/other-sessions', ['password' => 'password'])
            ->assertRedirect('/settings/security')
            ->assertSessionHas('status', 'Other sessions signed out.');
    }
}
