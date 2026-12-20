<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The operator's notice that a page broke for someone (App\Listeners\AlertOnError).
 *
 * Not ShouldQueue, JobFailedMail's reason: the error being reported may be the
 * queue's, or the database the queue lives in, and a queued alert would wait
 * behind the thing it is about.
 *
 * Carries no stack trace, no request path or input and no address: a path can
 * hold a token, input is a reader's data, and this goes to a mailbox outside the
 * app. The user is named by id, which is enough to look them up on the host.
 */
class ErrorAlertMail extends Mailable
{
    public function __construct(
        public string $appName,
        public string $appUrl,
        public string $version,
        public string $exceptionClass,
        public string $message,
        public string $where,
        public ?string $request,
        public int|string|null $userId,
        public int $cooldownMinutes,
        public string $occurredAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[{$this->appName}] Error: ".class_basename($this->exceptionClass)." at {$this->where}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.error-alert',
        );
    }
}
