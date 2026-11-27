<?php

namespace Tests\Feature;

use App\Mail\JobFailedMail;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class FailedJobAlertTest extends TestCase
{
    private function jobFailed(string $name = 'App\Mail\InvitationMail'): JobFailed
    {
        $job = $this->createMock(Job::class);
        $job->method('resolveName')->willReturn($name);
        $job->method('getQueue')->willReturn('default');

        return new JobFailed('database', $job, new RuntimeException('Resend rejected the API key'));
    }

    public function test_a_failed_job_alerts_the_operator(): void
    {
        Mail::fake();
        config(['finuoso.alerts.email' => 'ops@example.com']);

        Event::dispatch($this->jobFailed());

        Mail::assertSent(JobFailedMail::class, fn ($mail) => $mail->hasTo('ops@example.com'));
    }

    public function test_one_failure_sends_exactly_one_alert(): void
    {
        // Listener discovery already wires this off the JobFailed type-hint, so an
        // explicit Event::listen in AppServiceProvider would double-register it and
        // send two emails per failure. This is the guard against re-adding one.
        Mail::fake();
        config(['finuoso.alerts.email' => 'ops@example.com']);

        Event::dispatch($this->jobFailed());

        Mail::assertSentCount(1);
    }

    public function test_the_alert_is_not_queued(): void
    {
        // Queueing the alert would hand delivery to the mechanism it is reporting
        // on: a dead worker would swallow the notice that the worker is dead.
        $this->assertNotInstanceOf(ShouldQueue::class, new JobFailedMail(
            'Finuoso', 'SomeJob', 'database', 'default', 'RuntimeException', 'boom', 'now'
        ));
    }

    public function test_the_alert_names_the_job_and_the_cause(): void
    {
        $mail = new JobFailedMail(
            appName: 'Finuoso',
            jobName: 'App\Mail\InvitationMail',
            connectionName: 'database',
            queueName: 'default',
            exceptionClass: 'RuntimeException',
            exceptionMessage: 'Resend rejected the API key',
            failedAt: 'Tue, Aug 5, 2026 9:00 AM',
        );

        $mail->assertHasSubject('[Finuoso] Queued job failed: App\Mail\InvitationMail');
        $mail->assertSeeInHtml('Resend rejected the API key');
        $mail->assertSeeInHtml('queue:failed');
    }

    public function test_no_alert_address_means_log_only(): void
    {
        Mail::fake();
        config(['finuoso.alerts.email' => '']);

        Log::shouldReceive('error')
            ->once()
            ->with('Queued job failed permanently', \Mockery::type('array'));

        Event::dispatch($this->jobFailed());

        Mail::assertNothingSent();
    }

    public function test_a_broken_mailer_is_logged_rather_than_thrown(): void
    {
        // This listener runs inside the worker's own failure handling. Throwing
        // here would replace the original exception in failed_jobs with this one,
        // reporting the messenger instead of the cause — and a broken mailer is
        // the single most likely reason we are in this path at all.
        config(['finuoso.alerts.email' => 'ops@example.com']);

        Mail::shouldReceive('to->send')->andThrow(new RuntimeException('SMTP unreachable'));

        Log::shouldReceive('error')->once()->with('Queued job failed permanently', \Mockery::type('array'));
        Log::shouldReceive('error')->once()->with('Could not send the failed-job alert', \Mockery::type('array'));

        Event::dispatch($this->jobFailed());
    }
}
