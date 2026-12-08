<?php

namespace App\Mail;

use App\Models\EmailChange;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The confirmation link, sent to the address the account is moving to: opening
 * it is what proves that inbox is the reader's (App\Services\EmailChanger).
 */
class EmailChangeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $confirmUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Confirm your new email address for Finuoso',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.email-change',
            with: ['hours' => EmailChange::LIFETIME_HOURS],
        );
    }
}
