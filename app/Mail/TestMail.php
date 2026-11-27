<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Deliberately not ShouldQueue: `finuoso:mail-test` needs the transport error
 * to surface in the console, not in failed_jobs.
 */
class TestMail extends Mailable
{
    public function __construct(
        public string $mailerName,
        public string $sentAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Finuoso mail test',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.test',
        );
    }
}
