<?php

namespace App\Listeners;

use App\Mail\HoneyAccountMail;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The tripwire for a leaked `users` table. A honey account is a real row whose
 * address appears nowhere else — not in the repo, not in any mail, not on any page
 * — so anybody asking to sign in as it learned the address from the table itself.
 * That makes this the opposite of AlertOnAuthAnomaly: there is no threshold and
 * nothing to count, because a single touch is already the whole signal.
 *
 * Four events, because Fortify's custom authenticateUsing callback never fires
 * Attempting: Failed is a wrong password, Lockout is the throttle, Login is a
 * right one (which can only mean the attacker also controls the mailbox), and
 * PasswordResetLinkSent is somebody trying the reset route instead.
 *
 * The auth.log line is the record and is written every time, with no cooldown,
 * because the finuoso-honey fail2ban jail bans on it — a second source address
 * must be banned too, not suppressed. Only the mail is rate-limited.
 *
 * Registered explicitly in AppServiceProvider: the `object` type-hint fans four
 * event classes into one handler, which listener discovery cannot infer.
 */
class AlertOnHoneyAccount
{
    public function handle(object $event): void
    {
        [$trigger, $email] = match (true) {
            $event instanceof Failed => ['failed sign-in', $event->credentials['email'] ?? null],
            $event instanceof Lockout => ['sign-in throttled', $event->request->input('email')],
            $event instanceof Login => ['signed in', $event->user->email ?? null],
            $event instanceof PasswordResetLinkSent => ['password reset requested', $event->user->email ?? null],
            default => [null, null],
        };

        if ($trigger === null || ! is_string($email)) {
            return;
        }

        $email = strtolower(trim($email));

        if (! in_array($email, config('finuoso.alerts.honey_emails', []), true)) {
            return;
        }

        $ip = request()?->ip();

        // The exact message string is what the hosting operator's fail2ban jails
        // finuoso-honey.conf matches. Change it here and the jail stops banning
        // silently, while still reporting healthy with zero hits. The key order is
        // matched too: the filter spells out the whole context so a caller-typed
        // email on another line cannot forge this one.
        Log::channel('auth')->warning('Honey account touched', [
            'trigger' => $trigger,
            'email' => $email,
            'ip' => $ip,
        ]);

        $this->mail($trigger, $email, $ip);
    }

    private function mail(string $trigger, string $email, ?string $ip): void
    {
        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            return;
        }

        // Per source address, like AlertOnAuthAnomaly: someone replaying a leaked
        // table from one address sends one email, and a second address is still
        // heard straight away. Reuses that listener's cooldown setting rather than
        // adding a second knob for the same idea.
        $cooldown = max(1, (int) config('finuoso.alerts.auth.cooldown_minutes'));

        if (! Cache::add('honey-alert-sent:'.($ip ?? 'none'), true, $cooldown * 60)) {
            return;
        }

        try {
            Mail::to($to)->send(new HoneyAccountMail(
                appName: config('app.name'),
                trigger: $trigger,
                email: $email,
                ip: $ip,
                occurredAt: now()->toDayDateTimeString(),
            ));
        } catch (Throwable $e) {
            // Never rethrow: this runs inside the sign-in and reset requests, and
            // an exception would turn a probe into a 500 the prober can see.
            Log::error('Could not send the honey account alert', [
                'ip' => $ip,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
