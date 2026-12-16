<?php

namespace App\Mail;

use App\Mail\Concerns\HasUnsubscribeLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * What changed in one version, mailed to every user who has not opted out.
 *
 * Queued, unlike TestMail and JobFailedMail: docker/deploy.sh runs
 * finuoso:announce-release inside a deploy, and it must hand off in the time it
 * takes to write N rows to the jobs table rather than block the deploy on N
 * round trips to the mail provider.
 *
 * @param  list<string>  $notes  One changelog entry's notes — that version's only.
 * @param  string  $unsubscribeUrl  EmailList::Release->unsubscribeUrl() for the recipient.
 */
class ReleaseNotesMail extends Mailable implements ShouldQueue
{
    use HasUnsubscribeLink, Queueable, SerializesModels;

    public function __construct(
        public string $version,
        public array $notes,
        public string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "What's new in Finuoso {$this->version}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.release-notes',
        );
    }
}
