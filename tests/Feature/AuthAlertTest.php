<?php

namespace Tests\Feature;

use App\Mail\AuthAnomalyMail;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * App\Listeners\AlertOnAuthAnomaly. Its job is to be quiet during ordinary use and
 * to say something exactly once when a run of failures starts — the second half
 * matters as much as the first, since an alert per attempt would make the mailbox
 * useless during the attack it is reporting.
 */
class AuthAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'finuoso.alerts.email' => 'operator@example.test',
            'finuoso.alerts.auth.failed_threshold' => 5,
            'finuoso.alerts.auth.window_minutes' => 15,
            'finuoso.alerts.auth.cooldown_minutes' => 60,
        ]);
    }

    private function failedLogin(string $email = 'victim@example.test'): void
    {
        // Dispatched directly rather than driven through /login: the login limiter
        // would cut the run off well before the threshold, and what is under test
        // here is the counting, not the throttle. AuthThrottleTest covers that.
        event(new Failed('web', null, ['email' => $email]));
    }

    public function test_a_burst_of_failures_alerts_once_it_crosses_the_threshold(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->failedLogin();
        }

        Mail::assertNothingQueued();

        $this->failedLogin();

        Mail::assertQueued(AuthAnomalyMail::class, function (AuthAnomalyMail $mail) {
            return $mail->reason === 'failed'
                && $mail->attempts === 5
                && $mail->email === 'victim@example.test';
        });
    }

    public function test_a_sustained_attack_still_sends_only_one_alert(): void
    {
        // The cooldown is the whole reason this is safe to enable. Without it, an
        // attacker past the threshold sends one email per further attempt, and our
        // own alerting becomes the flood.
        for ($i = 0; $i < 40; $i++) {
            $this->failedLogin();
        }

        Mail::assertQueuedCount(1);
    }

    public function test_an_ordinary_mistyped_password_is_silent(): void
    {
        // The alert has to be worth reading. Someone getting it wrong twice is not
        // an incident.
        $this->failedLogin();
        $this->failedLogin();

        Mail::assertNothingQueued();
    }

    public function test_a_lockout_alerts_immediately(): void
    {
        // A lockout is the throttle's own verdict that this is an attack, so it
        // needs no counting of ours — and it can arrive on the very first event
        // this listener sees.
        event(new Lockout(request()));

        Mail::assertQueued(AuthAnomalyMail::class, function (AuthAnomalyMail $mail) {
            return $mail->reason === 'lockout';
        });
    }

    public function test_nothing_is_mailed_when_no_alert_address_is_configured(): void
    {
        // Blank ALERT_EMAIL degrades to log-only, the same contract AlertOnFailedJob
        // honours. A deployment without it must not fail, or queue, or throw.
        config(['finuoso.alerts.email' => '']);

        for ($i = 0; $i < 10; $i++) {
            $this->failedLogin();
        }

        Mail::assertNothingQueued();
    }

    public function test_a_second_source_address_is_heard_immediately(): void
    {
        // The cooldown is keyed per address, not globally: one noisy attacker must
        // not buy every other attacker an hour of silence.
        for ($i = 0; $i < 5; $i++) {
            $this->failedLogin();
        }

        Mail::assertQueuedCount(1);

        // Rebinding the container's request, not withServerVariables(): that only
        // applies to calls made through $this->get()/post(), and the listener reads
        // the request the container currently holds.
        $this->app->instance('request', Request::create('/login', 'POST', server: [
            'REMOTE_ADDR' => '203.0.113.55',
        ]));

        for ($i = 0; $i < 5; $i++) {
            $this->failedLogin();
        }

        Mail::assertQueuedCount(2);
    }

    public function test_rotating_addresses_cannot_flood_the_operator_inbox(): void
    {
        // The per-address cooldown alone sent one email per address; the hourly
        // cap holds the total, while every anomaly is still logged.
        config(['finuoso.alerts.auth.max_mails_per_hour' => 3]);

        for ($source = 1; $source <= 5; $source++) {
            $this->app->instance('request', Request::create('/login', 'POST', server: [
                'REMOTE_ADDR' => "203.0.113.{$source}",
            ]));
            for ($i = 0; $i < 5; $i++) {
                $this->failedLogin();
            }
        }

        Mail::assertQueuedCount(3);
    }

    public function test_the_alert_never_carries_the_submitted_password(): void
    {
        // This mail goes to a mailbox outside the application. A near-miss password
        // is as sensitive as the real one, and Failed carries the whole credentials
        // array — including it.
        event(new Failed('web', null, [
            'email' => 'victim@example.test',
            'password' => 'hunter2-almost',
        ]));

        for ($i = 0; $i < 4; $i++) {
            $this->failedLogin();
        }

        Mail::assertQueued(AuthAnomalyMail::class, function (AuthAnomalyMail $mail) {
            $rendered = $mail->render();

            return ! str_contains($rendered, 'hunter2-almost')
                && ! str_contains(json_encode(get_object_vars($mail)), 'hunter2-almost');
        });
    }
}
