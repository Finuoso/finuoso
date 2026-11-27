<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Deliberately not ShouldQueue, for the same reason TestMail isn't: this is the
 * alert that a queued job just failed permanently, and queueing it would hand
 * delivery to the very mechanism it is reporting on. A dead worker or a rejected
 * API key would swallow the alert exactly when it matters.
 *
 * Carries no job payload and no stack trace on purpose — invitation and
 * password-reset jobs serialize plaintext tokens and user addresses, and this
 * message goes to an operator mailbox outside the app.
 */
class JobFailedMail extends Mailable
{
    public function __construct(
        public string $appName,
        public string $jobName,
        public string $connectionName,
        public string $queueName,
        public string $exceptionClass,
        public string $exceptionMessage,
        public string $failedAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[{$this->appName}] Queued job failed: {$this->jobName}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.job-failed',
        );
    }
}
