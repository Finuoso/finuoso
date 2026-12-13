<?php

namespace Tests\Feature;

use App\Mail\InvitationMail;
use App\Models\Category;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private function signInAdmin(): User
    {
        return $this->signInAsAdmin();
    }

    public function test_admin_can_view_invitations_page(): void
    {
        $this->signInAdmin();

        $this->get('/settings/invitations')
            ->assertOk()
            ->assertSee('Invite someone');
    }

    public function test_non_admin_cannot_access_invitations(): void
    {
        $this->signIn();

        $this->get('/settings/invitations')->assertForbidden();
        $this->post('/settings/invitations', ['email' => 'x@example.com'])->assertForbidden();
    }

    public function test_admin_can_send_invitation(): void
    {
        Mail::fake();
        $this->signInAdmin();

        $this->post('/settings/invitations', ['email' => 'Friend@Example.com'])
            ->assertRedirect('/settings/invitations')
            ->assertSessionHas('inviteUrl');

        $this->assertDatabaseHas('invitations', ['email' => 'friend@example.com']);
        Mail::assertQueued(InvitationMail::class, fn ($mail) => $mail->hasTo('friend@example.com'));
    }

    public function test_duplicate_pending_invitation_is_rejected(): void
    {
        Mail::fake();
        $this->signInAdmin();
        Invitation::issue('friend@example.com');

        $this->post('/settings/invitations', ['email' => 'friend@example.com'])
            ->assertSessionHasErrors('email');
        Mail::assertNothingOutgoing();
    }

    public function test_inviting_an_existing_user_is_rejected(): void
    {
        Mail::fake();
        $admin = $this->signInAdmin();

        $this->post('/settings/invitations', ['email' => $admin->email])
            ->assertSessionHasErrors('email');
        Mail::assertNothingOutgoing();
    }

    public function test_guest_can_view_a_valid_invite(): void
    {
        [, $token] = Invitation::issue('new@example.com');

        $this->get("/invite/{$token}")
            ->assertOk()
            ->assertSee('new@example.com');
    }

    public function test_the_invite_page_says_what_creating_the_account_agrees_to(): void
    {
        // Beside the button that makes the agreement, covering the Google
        // route too, and naming the age the terms require.
        [, $token] = Invitation::issue('new@example.com');

        $this->get("/invite/{$token}")
            ->assertOk()
            ->assertSeeInOrder(['By creating an account', 'Terms of service', 'at least 18 years old', 'Create account'])
            ->assertSee('href="/terms"', false)
            ->assertSee('href="/privacy"', false);
    }

    public function test_the_agreement_names_google_where_google_is_offered(): void
    {
        config()->set('services.google.client_id', 'client-id');
        [, $token] = Invitation::issue('new@example.com');

        $this->get("/invite/{$token}")
            ->assertOk()
            ->assertSeeInOrder(['By creating an account', 'with a password or with Google', 'you agree to the'])
            ->assertSee('Continue with Google');
    }

    public function test_the_agreement_names_no_google_option_the_page_lacks(): void
    {
        // A self-hoster without Google sign-in: the button is gone, so the
        // sentence must not mention it, and the agreement itself still stands.
        config()->set('services.google.client_id', null);
        [, $token] = Invitation::issue('new@example.com');

        $this->get("/invite/{$token}")
            ->assertOk()
            ->assertDontSee('or with Google')
            ->assertDontSee('Continue with Google')
            ->assertSeeInOrder(['By creating an account', 'you agree to the', 'Terms of service', 'Create account'])
            ->assertSee('aria-describedby="invite-agreement"', false);
    }

    public function test_an_unpublished_document_is_named_without_a_dead_link(): void
    {
        config()->set('finuoso.about.links', [
            ['label' => 'Privacy policy', 'url' => '/privacy'],
            ['label' => 'Terms of service', 'url' => ''],
        ]);
        [, $token] = Invitation::issue('new@example.com');

        $this->get("/invite/{$token}")
            ->assertOk()
            ->assertSee('Terms of service')
            ->assertDontSee('href=""', false)
            ->assertSee('href="/privacy"', false);
    }

    public function test_expired_used_or_bogus_invites_404(): void
    {
        [$expired, $expiredToken] = Invitation::issue('old@example.com');
        $expired->update(['expires_at' => now()->subDay()]);

        [$used, $usedToken] = Invitation::issue('used@example.com');
        $used->update(['accepted_at' => now()]);

        $this->get("/invite/{$expiredToken}")->assertNotFound();
        $this->get("/invite/{$usedToken}")->assertNotFound();
        $this->get('/invite/not-a-real-token')->assertNotFound();
    }

    public function test_accepting_creates_a_ready_to_use_account(): void
    {
        [$invitation, $token] = Invitation::issue('new@example.com');

        $this->post("/invite/{$token}", [
            'name' => 'New User',
            'password' => 'super-secret-1',
            'password_confirmation' => 'super-secret-1',
        ])->assertRedirect(route('budget.setup.start'));

        $user = User::query()->where('email', 'new@example.com')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($invitation->refresh()->accepted_at);

        // Nothing is seeded: the account starts empty, and the first-run setup
        // it was sent to is the first thing the user meets, not a bounce onward.
        $this->assertSame(0, Category::query()->where('user_id', $user->id)->count());
        $this->get(route('budget.setup.start'))->assertOk()->assertSee('Finuoso: Set up')->assertSee('Step 1 of');
    }

    public function test_invite_for_an_existing_email_redirects_to_login(): void
    {
        $existing = User::factory()->create();
        [, $token] = Invitation::issue($existing->email);

        $this->get("/invite/{$token}")->assertRedirect('/login');
    }

    public function test_admin_can_revoke_a_pending_invitation(): void
    {
        $this->signInAdmin();
        [$invitation] = Invitation::issue('friend@example.com');

        $this->delete("/settings/invitations/{$invitation->id}")
            ->assertRedirect('/settings/invitations');
        $this->assertDatabaseMissing('invitations', ['id' => $invitation->id]);
    }

    public function test_console_command_creates_invitation_and_prints_url(): void
    {
        $this->artisan('finuoso:invite new@example.com')
            ->expectsOutputToContain('Accept URL: ')
            ->assertSuccessful();

        $this->assertDatabaseHas('invitations', ['email' => 'new@example.com']);
    }
}
