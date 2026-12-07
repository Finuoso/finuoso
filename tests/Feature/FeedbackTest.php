<?php

namespace Tests\Feature;

use App\Mail\FeedbackMail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_in_user_can_send_feedback_using_account_info(): void
    {
        Mail::fake();
        config(['finuoso.feedback.email' => 'devs@example.com']);
        $user = $this->signIn();

        $this->post('/feedback', [
            'contact_mode' => 'account',
            'message' => 'The report page is great.',
        ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Thanks — your feedback has been sent.');

        Mail::assertQueued(FeedbackMail::class, function (FeedbackMail $mail) use ($user) {
            return $mail->hasTo('devs@example.com')
                && $mail->submitterName === $user->name
                && $mail->submitterEmail === $user->email
                && $mail->anonymous === false
                && $mail->message === 'The report page is great.'
                && $mail->hasReplyTo($user->email);
        });
    }

    public function test_alternate_contact_overrides_account_info(): void
    {
        Mail::fake();
        config(['finuoso.feedback.email' => 'devs@example.com']);
        $this->signIn();

        $this->post('/feedback', [
            'contact_mode' => 'alternate',
            'name' => 'Jamie',
            'email' => 'jamie@example.com',
            'message' => 'Please add a dark mode chart option.',
        ])->assertRedirect();

        Mail::assertQueued(FeedbackMail::class, function (FeedbackMail $mail) {
            return $mail->submitterName === 'Jamie'
                && $mail->submitterEmail === 'jamie@example.com'
                && $mail->anonymous === false
                && $mail->hasReplyTo('jamie@example.com');
        });
    }

    public function test_alternate_contact_requires_email(): void
    {
        Mail::fake();
        $this->signIn();

        $this->post('/feedback', [
            'contact_mode' => 'alternate',
            'name' => 'Jamie',
            'message' => 'Please add a dark mode chart option.',
        ])->assertSessionHasErrors('email');

        Mail::assertNothingOutgoing();
    }

    public function test_anonymous_submission_omits_identity(): void
    {
        Mail::fake();
        config(['finuoso.feedback.email' => 'devs@example.com']);
        $this->signIn();

        $this->post('/feedback', [
            'contact_mode' => 'anonymous',
            'message' => 'Just a thought.',
        ])->assertRedirect();

        Mail::assertQueued(FeedbackMail::class, function (FeedbackMail $mail) {
            return $mail->submitterName === null
                && $mail->submitterEmail === null
                && $mail->anonymous === true;
        });
    }

    public function test_message_is_required(): void
    {
        Mail::fake();
        $this->signIn();

        $this->post('/feedback', ['contact_mode' => 'account'])->assertSessionHasErrors('message');
        Mail::assertNothingOutgoing();
    }

    public function test_feedback_is_rate_limited_on_its_own(): void
    {
        // Every accepted post queues a mail through the operator's own Resend
        // account, so the global 300/min backstop is the wrong ceiling: one
        // signed-in user could spend the sending quota and the domain's
        // reputation without ever tripping it.
        Mail::fake();
        config(['finuoso.feedback.email' => 'devs@example.com']);
        $this->signIn();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/feedback', [
                'contact_mode' => 'anonymous',
                'message' => "Thought number {$i}.",
            ])->assertRedirect();
        }

        $this->post('/feedback', [
            'contact_mode' => 'anonymous',
            'message' => 'One too many.',
        ])->assertStatus(429);
    }

    public function test_guest_cannot_send_feedback(): void
    {
        $this->post('/feedback', ['contact_mode' => 'account', 'message' => 'Hello'])->assertRedirect('/login');
    }

    public function test_feedback_is_capped_per_day_not_only_per_minute(): void
    {
        // Five a minute alone allowed 7,200 mails a day from one account.
        Mail::fake();
        config(['finuoso.feedback.email' => 'devs@example.com']);
        $this->signIn();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 08:00:00'));

        for ($i = 0; $i < 20; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $this->travel(2)->minutes();
            }
            $this->post('/feedback', ['contact_mode' => 'account', 'message' => "Note {$i}"])->assertRedirect();
        }

        $this->travel(2)->minutes();
        $this->post('/feedback', ['contact_mode' => 'account', 'message' => 'One more'])->assertStatus(429);
        Mail::assertQueuedCount(20);
    }
}
