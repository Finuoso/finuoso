<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The operator's half of the throttle-strike rule: an account was suspended
 * automatically (or, for an administrator, would have been).
 *
 * ShouldQueue for the AuthAnomalyMail reason — it fires inside the request that
 * tripped it, and that request should not wait on the mail provider. Carries
 * identity and addresses only, never anything the account holds, which is the
 * same bound AdminUserRow draws around /settings/users.
 */
class AbuseSuspensionMail extends Mailable implements ShouldQueue
{
    use SerializesModels;

    /**
     * @param  list<string>  $ips
     */
    public function __construct(
        public string $appName,
        public int $userId,
        public string $email,
        public string $reason,
        public array $ips,
        public bool $suspended,
        public string $occurredAt,
    ) {}

    public function envelope(): Envelope
    {
        $summary = $this->suspended
            ? "account suspended automatically ({$this->email})"
            : "administrator account rate-limited persistently ({$this->email})";

        return new Envelope(
            subject: "[{$this->appName}] Security: {$summary}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.abuse-suspension',
        );
    }
}
