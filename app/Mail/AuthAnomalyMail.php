<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * ShouldQueue — the opposite of JobFailedMail, and for the opposite reason. That
 * one refuses to queue because it reports on the queue itself. This one fires
 * inside an unauthenticated login POST, so sending it inline would block that
 * request on the Resend API: it would slow the login page for everyone under
 * attack, and make response time leak whether an alert was just triggered.
 *
 * Carries the address that was tried but never the password that was tried with
 * it, and no credentials array — the whole point is that this goes to a mailbox
 * outside the application.
 */
class AuthAnomalyMail extends Mailable implements ShouldQueue
{
    use SerializesModels;

    public function __construct(
        public string $appName,
        public string $reason,
        public string $ip,
        public ?string $email,
        public int $attempts,
        public int $windowMinutes,
        public int $cooldownMinutes,
        public string $occurredAt,
    ) {}

    public function envelope(): Envelope
    {
        $summary = match ($this->reason) {
            'lockout' => 'sign-in locked out',
            'account_cap' => 'one account reached its sign-in cap',
            default => 'repeated failed sign-ins',
        };

        return new Envelope(
            subject: "[{$this->appName}] Security: {$summary} from {$this->ip}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.auth-anomaly',
        );
    }
}
