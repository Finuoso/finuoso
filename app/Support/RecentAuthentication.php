<?php

namespace App\Support;

/**
 * "Did this session recently prove a strong factor?" — the one definition,
 * shared by the first-password-set rule (App\Actions\Fortify\UpdateUserPassword)
 * and the passkey management guard (App\Http\Middleware\RequiresRecentAuthentication).
 *
 * Both grant permanent credentialed access, so neither may be reachable from a
 * stolen idle session. Password confirmation cannot be the test: passwords may be
 * null for Google/passkey-only accounts, and those users would be locked out of
 * the very features passwordless sign-in exists to provide. Instead every strong
 * factor stamps `auth.password_confirmed_at` — Laravel's own password
 * confirmation, a Google sign-in (SocialAuthController), and a passkey assertion
 * (App\Listeners\StampPasskeyVerification) — and this reads that one mark.
 */
class RecentAuthentication
{
    /**
     * Mirrors Laravel's password-confirmation window, so signing in again with
     * whatever method the account has always refreshes it.
     */
    public static function isRecent(): bool
    {
        $confirmedAt = (int) session('auth.password_confirmed_at', 0);

        return (time() - $confirmedAt) < config('auth.password_timeout');
    }

    /**
     * Record that the current session just proved a strong factor.
     */
    public static function stamp(): void
    {
        session(['auth.password_confirmed_at' => time()]);
    }
}
