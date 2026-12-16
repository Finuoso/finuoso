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
 * A bank feed has stopped and its owner has to act — or has been failing for
 * days. Sent by App\BankSync\AttentionNotifier, once per run of trouble.
 *
 * Carries the connection's name and the reason and nothing else: no balance,
 * no transaction, and never the credential. The reason is whatever the bank
 * sync service said, which is text a stranger wrote, so `reason()` defuses
 * Markdown before the template prints it — a markdown mailable would
 * otherwise turn "[click](https://…)" in a provider's message into a link.
 */
class BankConnectionAttentionMail extends Mailable implements ShouldQueue
{
    use HasUnsubscribeLink, Queueable, SerializesModels;

    public function __construct(
        public string $label,
        public string $reason,
        public string $since,
        /** True when nothing will sync until the owner acts; false when it is still retrying. */
        public bool $stopped,
        /** EmailList::Bank->unsubscribeUrl() for the recipient. */
        public string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->stopped
                ? "{$this->label} has stopped syncing"
                : "{$this->label} has not synced cleanly since {$this->since}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.bank-connection-attention',
            with: ['reasonText' => $this->reason()],
        );
    }

    public function reason(): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+!<>|~])/', '\\\\$1', $this->reason) ?? '';
    }
}
