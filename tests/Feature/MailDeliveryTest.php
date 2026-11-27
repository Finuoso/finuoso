<?php

namespace Tests\Feature;

use App\Mail\InvitationMail;
use App\Mail\TestMail;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_notification_is_queued(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset@example.com']);

        $this->post('/forgot-password', ['email' => 'reset@example.com'])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPasswordNotification::class);
        $this->assertInstanceOf(ShouldQueue::class, new ResetPasswordNotification('token'));
    }

    public function test_password_reset_link_still_works_end_to_end(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $token = app('auth.password.broker')->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'reset@example.com',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(
            app('hash')->check('new-password-123', $user->fresh()->password)
        );
    }

    public function test_forgot_password_for_an_unknown_address_sends_nothing(): void
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'nobody@example.com']);

        Notification::assertNothingSent();
    }

    public function test_invitation_mail_renders_the_accept_url(): void
    {
        $inviter = User::factory()->create(['name' => 'Ada']);
        [$invitation] = Invitation::issue('friend@example.com', $inviter);

        $mail = new InvitationMail($invitation, 'https://example.test/invite/abc123');

        $mail->assertHasSubject('You are invited to Finuoso');
        $mail->assertSeeInHtml('https://example.test/invite/abc123', false);
        $mail->assertSeeInHtml('Ada');
        $mail->assertSeeInHtml('friend@example.com');
    }

    public function test_mail_test_command_sends_a_message(): void
    {
        Mail::fake();

        $this->artisan('finuoso:mail-test', ['email' => 'ops@example.com'])
            ->assertSuccessful();

        Mail::assertSent(TestMail::class, fn ($mail) => $mail->hasTo('ops@example.com'));
    }

    public function test_mail_test_command_rejects_a_bad_address(): void
    {
        Mail::fake();

        $this->artisan('finuoso:mail-test', ['email' => 'not-an-email'])
            ->assertFailed();

        Mail::assertNothingSent();
    }

    public function test_mail_test_command_fails_without_a_from_address(): void
    {
        Mail::fake();
        config(['mail.from.address' => null]);

        $this->artisan('finuoso:mail-test', ['email' => 'ops@example.com'])
            ->assertFailed();

        Mail::assertNothingSent();
    }

    public function test_invite_command_only_emails_with_the_send_flag(): void
    {
        Mail::fake();

        $this->artisan('finuoso:invite', ['email' => 'quiet@example.com'])
            ->assertSuccessful();
        Mail::assertNothingOutgoing();

        $this->artisan('finuoso:invite', ['email' => 'loud@example.com', '--send' => true])
            ->assertSuccessful();
        Mail::assertQueued(InvitationMail::class, fn ($mail) => $mail->hasTo('loud@example.com'));
    }
}
