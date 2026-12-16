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
 * The weekly digest: what the app would have said in person to someone who
 * has not signed in lately (finuoso:send-digest, App\Services\DigestComposer).
 *
 * Queued, as every user-facing send is, and built from plain strings rather
 * than models, so a queued copy says what was true when it was composed.
 *
 * @param  list<array{title: string, body: string, ctaLabel: string, ctaUrl: string}>  $items
 */
class DigestMail extends Mailable implements ShouldQueue
{
    use HasUnsubscribeLink, Queueable, SerializesModels;

    public function __construct(
        public array $items,
        /** EmailList::Digest->unsubscribeUrl() for the recipient. */
        public string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        $count = count($this->items);

        return new Envelope(
            subject: $count === 1 ? $this->items[0]['title'] : "{$count} things waiting in Finuoso",
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.digest');
    }
}
