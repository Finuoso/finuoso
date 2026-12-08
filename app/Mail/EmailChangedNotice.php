<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to the address an account has just left. If the change was not the
 * owner's, this is how they hear of it: with the session that made it and the
 * new inbox both in other hands, the old inbox is the one place still theirs.
 */
class EmailChangedNotice extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $maskedEmail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Finuoso email address was changed',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.email-changed',
            with: ['support' => config('finuoso.about.support_contact')],
        );
    }
}
