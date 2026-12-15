<?php

namespace App\Listeners;

use App\Events\EmailChanged;
use App\Events\EmailChangeRequested;
use App\Events\SignedOutElsewhere;
use App\Services\ConnectedApps;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passport\Events\AccessTokenCreated;

/**
 * Audit trail for authentication activity → storage/logs/auth.log.
 * Registered for each event class in AppServiceProvider.
 */
class LogAuthEvent
{
    public function handle(object $event): void
    {
        // A refresh is the same connection checking in, hourly per phone; only
        // the first token of a connection is an event worth a line.
        if ($event instanceof AccessTokenCreated && ! ConnectedApps::isNewConnection($event)) {
            return;
        }

        [$level, $message, $context] = match (true) {
            $event instanceof Login => ['info', 'Login', $this->userContext($event->user)],
            $event instanceof Logout => ['info', 'Logout', $this->userContext($event->user)],
            $event instanceof Failed => ['warning', 'Failed login', ['email' => self::scrub($event->credentials['email'] ?? null)]],
            $event instanceof Lockout => ['warning', 'Login throttled', ['email' => self::scrub($event->request->input('email'))]],
            $event instanceof PasswordReset => ['info', 'Password reset', $this->userContext($event->user)],
            // INFO, and never worded like the three WARNING lines the ban jails
            // match: its ip is often the owner's own, recovering the account.
            $event instanceof SignedOutElsewhere => ['info', 'Signed out elsewhere', $this->userContext($event->user) + [
                'reason' => $event->reason->value,
                'sessions' => $event->sessions,
                'apps' => $event->apps,
            ]],
            // INFO, and worded unlike the jails' lines for the same reason. The
            // requested address is one the user typed, so it is scrubbed.
            $event instanceof EmailChangeRequested => ['info', 'Email change requested', $this->userContext($event->user) + [
                'new_email' => self::scrub($event->email),
            ]],
            $event instanceof EmailChanged => ['info', 'Email changed', $this->userContext($event->user) + [
                'previous_email' => $event->previous,
            ]],
            $event instanceof TwoFactorAuthenticationConfirmed => ['info', '2FA enabled', $this->userContext($event->user)],
            $event instanceof TwoFactorAuthenticationDisabled => ['info', '2FA disabled', $this->userContext($event->user)],
            $event instanceof TwoFactorAuthenticationFailed => ['warning', '2FA challenge failed', $this->userContext($event->user)],
            $event instanceof PasskeyRegistered => ['info', 'Passkey registered', $this->userContext($event->user)],
            $event instanceof PasskeyDeleted => ['info', 'Passkey removed', $this->userContext($event->user)],
            $event instanceof AccessTokenCreated => ['info', 'App connected', [
                'user_id' => $event->userId,
                'client' => DB::table('oauth_clients')->where('id', $event->clientId)->value('name'),
            ]],
            default => ['info', class_basename($event), []],
        };

        Log::channel('auth')->{$level}($message, $context + ['ip' => request()?->ip()]);
    }

    private function userContext($user): array
    {
        return ['user_id' => $user->id ?? null, 'email' => $user->email ?? null];
    }

    /**
     * An unauthenticated caller chooses the `email` on a failed login and on a
     * lockout, and it is written verbatim into a line-oriented log that two
     * things then parse: AlertOnAuthAnomaly, and fail2ban's `finuoso-auth` jail.
     * A newline in it forges whole entries in both — a real attacker's address
     * can be buried under invented lines, or an innocent one framed for a ban.
     * So control characters come out before the value is logged.
     *
     * Public because AlertOnAuthAnomaly writes the login-cap line with the
     * same scrubbed address. Only the *value* is touched. The three message strings above are matched
     * by the hosting operator's fail2ban jails, and changing one disables
     * that jail silently.
     */
    public static function scrub(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Also bound the length: the field is attacker-sized, and an unbounded
        // one is its own way to make the log unreadable.
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '', 0, 320);
    }
}
