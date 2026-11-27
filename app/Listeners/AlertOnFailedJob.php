<?php

namespace App\Listeners;

use App\Mail\JobFailedMail;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the operator when a queued job exhausts its retries and lands in
 * failed_jobs. Invitations and password resets are both queued, so a bad Resend
 * key, an unverified sending domain, or a provider outage past three tries locks
 * people out of their accounts with nothing anywhere to see it.
 *
 * Wired by Laravel's listener discovery off the JobFailed type-hint below, NOT by
 * AppServiceProvider like LogAuthEvent — adding an explicit listen() as well would
 * register it twice and send two alerts for one failure.
 */
class AlertOnFailedJob
{
    /**
     * The exception message is what makes an alert actionable, but a serialized
     * provider response can run to kilobytes. Enough to name the cause.
     */
    private const MESSAGE_LIMIT = 1000;

    public function handle(JobFailed $event): void
    {
        $jobName = $event->job->resolveName();

        // The log entry is the record and is written unconditionally; the email is
        // the notification and may not survive whatever just broke. Order matters.
        Log::error('Queued job failed permanently', [
            'job' => $jobName,
            'connection' => $event->connectionName,
            'queue' => $event->job->getQueue(),
            'exception' => $event->exception::class,
            'message' => $event->exception->getMessage(),
        ]);

        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            return;
        }

        try {
            Mail::to($to)->send(new JobFailedMail(
                appName: config('app.name'),
                jobName: $jobName,
                connectionName: $event->connectionName,
                queueName: $event->job->getQueue() ?: 'default',
                exceptionClass: $event->exception::class,
                exceptionMessage: Str::limit($event->exception->getMessage(), self::MESSAGE_LIMIT),
                failedAt: now()->toDayDateTimeString(),
            ));
        } catch (Throwable $e) {
            // Never rethrow. This runs inside the worker's own failure handling, so
            // throwing here would replace the original exception with this one in
            // failed_jobs — losing the cause and reporting the messenger instead.
            // The most likely reason we are here at all is that mail is what broke.
            Log::error('Could not send the failed-job alert', [
                'job' => $jobName,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
