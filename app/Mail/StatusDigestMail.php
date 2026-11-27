<?php

namespace App\Mail;

use App\Enums\AuthEventKind;
use App\Support\StatusReport;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The daily operator digest — see docs/status-reporting.md.
 *
 * **Deliberately not ShouldQueue**, the same exception TestMail makes and for a
 * sharper reason: this message reports on the queue. A digest saying "37 failed
 * jobs, worker backlog climbing" that is itself sitting in that backlog is the
 * one piece of mail in this app that must not be queued.
 *
 * Carries the whole StatusReport rather than a flattened array, so the mail and
 * the page quote the same figures by construction rather than by agreement.
 */
class StatusDigestMail extends Mailable
{
    public function __construct(
        public StatusReport $report,
        public string $appName,
        public string $statusUrl,
    ) {}

    public function envelope(): Envelope
    {
        $state = $this->report->overallState();

        // The state leads the subject line, because the whole value of a daily
        // mail is that the ordinary ones can be skimmed and the unusual one
        // cannot be mistaken for them.
        //
        // overallState, not worstLimitState: a backup that is not being reported
        // produces no LimitWatch at all — there is no honest number to put in one
        // — so the subject would otherwise read [OK] on precisely the morning it
        // must not. See StatusReport::overallState().
        return new Envelope(
            subject: sprintf(
                '[%s] %s status — %d users, %d signed in',
                strtoupper($state->value),
                $this->appName,
                $this->report->usersTotal,
                $this->report->count(AuthEventKind::DistinctLogin),
            ),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.status-digest');
    }
}
