<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Invitation;
use App\Models\SocialIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Tests\TestCase;

class SocialAuthTest extends TestCase
{
    use RefreshDatabase;

    private function mockGoogleUser(
        string $id = 'google-123',
        string $email = 'person@example.com',
        string $name = 'Person Example',
        bool $emailVerified = true,
    ): void {
        $oauthUser = (new OAuthUser)->map([
            'id' => $id,
            'email' => $email,
            'name' => $name,
            'avatar' => 'https://example.com/avatar.png',
        ]);
        $oauthUser->user = ['email_verified' => $emailVerified];

        Socialite::shouldReceive('driver->user')->andReturn($oauthUser);
    }

    /**
     * Linking/unlinking a social identity requires a recently-proved strong
     * factor (RequiresRecentAuthentication, same rule as passkey management —
     * see PasskeyTest), which signing in during a test does not stamp on its
     * own.
     */
    private function withFreshFactor(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_unsupported_provider_404s(): void
    {
        $this->get('/auth/github/redirect')->assertNotFound();
        $this->get('/auth/github/callback')->assertNotFound();
    }

    public function test_known_identity_signs_in(): void
    {
        $user = User::factory()->create();
        SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);
        $this->mockGoogleUser(email: $user->email);

        $this->get('/auth/google/callback')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_signed_in_user_links_google_from_settings(): void
    {
        $user = $this->signIn();
        $this->mockGoogleUser(email: $user->email);

        $this->withFreshFactor()->get('/auth/google/callback')->assertRedirect('/settings/security');

        $this->assertDatabaseHas('social_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
        ]);
    }

    public function test_linking_without_a_fresh_factor_is_refused(): void
    {
        $user = $this->signIn();
        $this->mockGoogleUser(email: $user->email);

        // No withFreshFactor() — a stolen idle session must not be able to
        // attach a new sign-in method.
        $this->get('/auth/google/callback')
            ->assertRedirect('/settings/security')
            ->assertSessionHasErrors('social');

        $this->assertDatabaseMissing('social_identities', ['user_id' => $user->id]);
    }

    public function test_redirect_for_linking_without_a_fresh_factor_is_refused(): void
    {
        $this->signIn();

        // Blocked before the round trip to the provider even starts.
        $this->get('/auth/google/redirect')
            ->assertRedirect('/settings/security')
            ->assertSessionHasErrors('social');
    }

    public function test_redirect_for_linking_with_a_fresh_factor_proceeds_to_the_provider(): void
    {
        $this->signIn();

        $this->withFreshFactor()->get('/auth/google/redirect')
            ->assertRedirectContains('accounts.google.com');
    }

    public function test_google_sign_in_does_not_remember_by_default(): void
    {
        // The factory seeds a remember_token by default (unrelated to any
        // login), so it has to be cleared here to tell "never set" apart
        // from "already had one".
        $user = User::factory()->create(['remember_token' => null]);
        SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);
        $this->mockGoogleUser(email: $user->email);

        $this->get('/auth/google/callback');

        $this->assertNull($user->fresh()->remember_token);
    }

    public function test_google_sign_in_honors_a_requested_remember_me(): void
    {
        $user = User::factory()->create(['remember_token' => null]);
        SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);
        $this->mockGoogleUser(email: $user->email);

        // redirect() is what stashes the choice for callback() to read back;
        // seed the session the same way rather than driving a real OAuth
        // round trip through Socialite here.
        $this->withSession(['social.remember' => true])->get('/auth/google/callback');

        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_invite_flow_via_google_creates_account(): void
    {
        [, $token] = Invitation::issue('invited@example.com');
        $this->mockGoogleUser(email: 'invited@example.com', name: 'Invited Person');

        $this->withSession(['invite_token' => $token])
            ->get('/auth/google/callback')
            ->assertRedirect(route('budget.setup.start'));

        $user = User::query()->where('email', 'invited@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNull($user->password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
        // Same as the password invite path: no categories are seeded.
        $this->assertSame(0, Category::query()->where('user_id', $user->id)->count());
    }

    public function test_invite_flow_rejects_mismatched_google_email(): void
    {
        [, $token] = Invitation::issue('invited@example.com');
        $this->mockGoogleUser(email: 'someone-else@example.com');

        $this->withSession(['invite_token' => $token])
            ->get('/auth/google/callback')
            ->assertRedirect("/invite/{$token}");

        $this->assertGuest();
        $this->assertNull(User::query()->where('email', 'someone-else@example.com')->first());
    }

    public function test_verified_email_match_is_not_auto_linked(): void
    {
        // Even a provider-verified email matching an existing account must not be
        // silently linked and signed in: whoever controls the mailbox would
        // otherwise take over the account. Linking is opt-in from settings.
        User::factory()->create(['email' => 'person@example.com']);
        $this->mockGoogleUser(email: 'Person@Example.com');

        $this->get('/auth/google/callback')
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseCount('social_identities', 0);
    }

    public function test_unverified_email_match_does_not_auto_link(): void
    {
        User::factory()->create(['email' => 'person@example.com']);
        $this->mockGoogleUser(email: 'person@example.com', emailVerified: false);

        $this->get('/auth/google/callback')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseCount('social_identities', 0);
    }

    public function test_linked_sign_in_still_challenges_an_enrolled_second_factor(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => encrypt('THISISASECRETKEY'),
            'two_factor_confirmed_at' => now(),
        ])->save();
        SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);
        $this->mockGoogleUser(email: $user->email);

        $this->get('/auth/google/callback')
            ->assertRedirect(route('two-factor.login'));

        // Not signed in yet — the TOTP challenge still stands in the way.
        $this->assertGuest();
        $this->assertSame($user->id, session('login.id'));
    }

    public function test_unknown_google_account_is_turned_away(): void
    {
        $this->mockGoogleUser(email: 'stranger@example.com');

        $this->get('/auth/google/callback')
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_unlink_refuses_to_remove_the_only_way_in(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $identity = SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);

        $this->withFreshFactor()->delete("/settings/security/social/{$identity->id}")
            ->assertSessionHasErrors('social');
        $this->assertDatabaseHas('social_identities', ['id' => $identity->id]);
    }

    public function test_unlink_works_when_a_password_exists(): void
    {
        $user = $this->signIn();
        $identity = SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);

        $this->withFreshFactor()->delete("/settings/security/social/{$identity->id}")
            ->assertRedirect('/settings/security');
        $this->assertDatabaseMissing('social_identities', ['id' => $identity->id]);
    }

    public function test_unlink_without_a_fresh_factor_is_refused(): void
    {
        $user = $this->signIn();
        $identity = SocialIdentity::query()->forceCreate([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $user->email,
        ]);

        // No withFreshFactor() — a stolen idle session must not be able to
        // detach a sign-in method either.
        $this->delete("/settings/security/social/{$identity->id}")
            ->assertSessionHasErrors('social');
        $this->assertDatabaseHas('social_identities', ['id' => $identity->id]);
    }

    public function test_cannot_unlink_someone_elses_identity(): void
    {
        $other = User::factory()->create();
        $identity = SocialIdentity::query()->forceCreate([
            'user_id' => $other->id,
            'provider' => 'google',
            'provider_id' => 'google-123',
            'email' => $other->email,
        ]);

        $this->signIn();
        $this->withFreshFactor()->delete("/settings/security/social/{$identity->id}")->assertNotFound();
    }
}
