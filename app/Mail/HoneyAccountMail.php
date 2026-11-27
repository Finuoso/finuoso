<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A honey account was touched, which means the `users` table has been read by
 * somebody who should not have it. Its own mailable rather than another reason on
 * AuthAnomalyMail, because this is not an attempt but evidence of a breach that
 * has already happened, and the reader has to act on it differently.
 *
 * ShouldQueue for the AuthAnomalyMail reason: it fires inside an unauthenticated
 * request, and response time must not reveal that an alert was triggered.
 */
class HoneyAccountMail extends Mailable implements ShouldQueue
{
    use SerializesModels;

    public function __construct(
        public string $appName,
        public string $trigger,
        public string $email,
        public ?string $ip,
        public string $occurredAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[{$this->appName}] SECURITY: honey account touched ({$this->trigger}) — the users table may have leaked",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.honey-account',
        );
    }
}
