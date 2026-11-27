<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FeedbackMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?string $submitterName,
        public ?string $submitterEmail,
        public string $message,
        public bool $anonymous,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Finuoso feedback'.($this->anonymous ? ' (anonymous)' : ''),
            replyTo: $this->submitterEmail ? [$this->submitterEmail] : [],
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.feedback',
        );
    }
}
