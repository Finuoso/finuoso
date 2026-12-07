<?php

namespace App\Listeners;

use App\Mail\AuthAnomalyMail;
use App\Support\ThrottleKey;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the operator when someone is working on an account, rather than leaving it
 * to be discovered in storage/logs/auth.log by whoever thinks to look. LogAuthEvent
 * already writes every attempt down; this decides when a run of them is worth
 * interrupting a person for.
 *
 * Complements the fail2ban jails in the hosting operator's fail2ban jails rather than duplicating
 * them: those drop the traffic, this is what says it happened. Keep the threshold
 * below finuoso-auth's maxretry, or the ban ends the attempt before the alert is
 * ever earned and the mailbox stays quiet through a real attack.
 *
 * Registered explicitly in AppServiceProvider alongside LogAuthEvent, and the
 * `object` type-hint is deliberate: it fans two event classes into one handler,
 * which listener discovery cannot infer — and, more to the point, cannot register
 * a second time behind our back.
 */
class AlertOnAuthAnomaly
{
    /**
     * A submitted username is unvalidated request input and goes into an email, so
     * cap it. Long enough for any real address.
     */
    private const EMAIL_LIMIT = 120;

    public function handle(object $event): void
    {
        [$reason, $email] = match (true) {
            // A lockout is already the throttle's considered opinion that this is
            // an attack, so it needs no counting of our own. Dormant while
            // config('fortify.limiters.login') names a limiter, as it does here:
            // Fortify then throttles with the route middleware and skips
            // EnsureLoginIsNotThrottled, the only thing that fires Lockout. Kept
            // so that taking the named limiter out does not also lose the alert.
            $event instanceof Lockout => ['lockout', $event->request->input('email')],
            $event instanceof Failed => ['failed', $event->credentials['email'] ?? null],
            default => [null, null],
        };

        if ($reason === null) {
            return;
        }

        // No request means an artisan command or a test invoking the event
        // directly. There is no address to attribute it to and nothing to ban.
        $ip = request()?->ip();

        if (blank($ip)) {
            return;
        }

        $window = max(1, (int) config('finuoso.alerts.auth.window_minutes'));
        $threshold = max(1, (int) config('finuoso.alerts.auth.failed_threshold'));

        // RateLimiter rather than a hand-rolled counter: it already owns the
        // expiring-window semantics, and it is the same store the throttles use.
        // Counted per /64 for IPv6, as the login limiter is (ThrottleKey).
        $attempts = RateLimiter::hit('auth-anomaly:'.ThrottleKey::forAddress($ip), $window * 60);

        if ($reason === 'failed' && $attempts < $threshold) {
            return;
        }

        $this->report($reason, $ip, $email, $attempts, $window);
    }

    /**
     * Log unconditionally, mail if there is somewhere to mail to and we have not
     * just done so. Order matters, the same way it does in AlertOnFailedJob: the
     * log is the record and must not depend on the mailer working.
     */
    private function report(string $reason, string $ip, ?string $email, int $attempts, int $window): void
    {
        $cooldown = max(1, (int) config('finuoso.alerts.auth.cooldown_minutes'));

        // Cache::add is atomic and returns false when the key is already there, so
        // this is both the cooldown and the check for it. Without it, an attacker
        // running past the threshold would send one email per further attempt —
        // turning our own alerting into the flood. Keyed per address, so a second
        // source is still heard straight away.
        if (! Cache::add('auth-anomaly-sent:'.$ip, true, $cooldown * 60)) {
            return;
        }

        Log::channel('auth')->warning('Authentication anomaly', [
            'reason' => $reason,
            'ip' => $ip,
            'email' => $email,
            'attempts' => $attempts,
            'window_minutes' => $window,
        ]);

        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            return;
        }

        // The cooldown is per address, so an attacker rotating addresses earned
        // one email per ten failures — a flood in the operator's inbox, drawn on
        // the same sending quota password resets and invitations need. Every
        // anomaly is still logged above; past this many an hour, only logged.
        if (! RateLimiter::attempt('auth-anomaly-mail', max(1, (int) config('finuoso.alerts.auth.max_mails_per_hour')), fn () => true, 3600)) {
            return;
        }

        try {
            Mail::to($to)->send(new AuthAnomalyMail(
                appName: config('app.name'),
                reason: $reason,
                ip: $ip,
                email: $email === null ? null : Str::limit($email, self::EMAIL_LIMIT),
                attempts: $attempts,
                windowMinutes: $window,
                cooldownMinutes: $cooldown,
                occurredAt: now()->toDayDateTimeString(),
            ));
        } catch (Throwable $e) {
            // Never rethrow. This runs inside the login request, and an exception
            // here would turn a failed sign-in into a 500 — handing an attacker a
            // way to break the login page for everyone by attacking it.
            Log::error('Could not send the authentication anomaly alert', [
                'ip' => $ip,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
