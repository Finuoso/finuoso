<?php

namespace App\Enums;

/**
 * The kinds of authentication event the operator's status page counts.
 *
 * A key in auth_event_counts, which stores (date, kind, total) and no identity
 * whatsoever — see the counts-never-rows rule in docs/status-reporting.md.
 * Adding a kind is one case here plus one arm of CountAuthEvent's match; there
 * is no migration, because the column is a plain string.
 *
 * **DistinctLogin is the one case not written once per event.** Every other
 * kind is incremented each time its event fires, so `Login` counts visits. A
 * visit count cannot tell ten people signing in once from one person signing in
 * ten times, which is the figure that actually matters once registration opens
 * — so DistinctLogin is incremented only on a user's *first* login of the day,
 * guarded by a cache marker that expires at midnight and is never persisted.
 * `Login` minus `DistinctLogin` is therefore repeat visits.
 *
 * It lives here rather than in a table of its own so that "people" and "visits"
 * are two rows of the same shape, read by the same series() call. A per-user
 * daily hash table was the obvious alternative and is the wrong trade: see the
 * rule doc for why hashing an integer user id is obfuscation rather than
 * anonymization on a host that keeps the salt beside the data.
 */
enum AuthEventKind: string
{
    case Login = 'login';
    case DistinctLogin = 'distinct_login';
    case FailedLogin = 'failed_login';
    case Lockout = 'lockout';
    case PasswordReset = 'password_reset';
    case TwoFactorFailed = 'two_factor_failed';
    // An app or device newly signed in through the client API — the first
    // token of a connection, never a refresh (ConnectedApps::isNewConnection).
    case AppConnected = 'app_connected';

    /** How the status page and the digest name this row. */
    public function label(): string
    {
        return match ($this) {
            self::Login => 'Sign-ins',
            self::DistinctLogin => 'People signing in',
            self::FailedLogin => 'Failed sign-ins',
            self::Lockout => 'Lockouts',
            self::PasswordReset => 'Password resets',
            self::TwoFactorFailed => '2FA challenges failed',
            self::AppConnected => 'Apps connected',
        };
    }

    /**
     * Whether a rising count here is a reason to look closer. Used only for
     * emphasis in the digest and on the page — nothing computes from it.
     */
    public function isAdverse(): bool
    {
        return match ($this) {
            self::FailedLogin, self::Lockout, self::TwoFactorFailed => true,
            self::Login, self::DistinctLogin, self::PasswordReset, self::AppConnected => false,
        };
    }
}
