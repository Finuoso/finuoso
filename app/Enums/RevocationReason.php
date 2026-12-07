<?php

namespace App\Enums;

/**
 * Why SessionRevoker signed an account out everywhere. The value is the
 * `reason` on auth.log's "Signed out elsewhere" line, which log tooling reads,
 * so treat the backing strings as an interface.
 */
enum RevocationReason: string
{
    /** The owner's Settings → Security → Sign out everywhere else. */
    case Owner = 'owner';

    /** A signed-in owner choosing a new password (UpdateUserPassword). */
    case PasswordChange = 'password_change';

    /**
     * A guest proving the mailbox (ResetUserPassword). The line that matters
     * most: if the mailbox was the thing compromised, its ip is the attacker's.
     */
    case PasswordReset = 'password_reset';

    /** An administrator's "sign out everywhere" on /settings/users, without suspending. */
    case Operator = 'operator';

    /**
     * The operator's suspension, or the throttle-strike rule's. Writes no line
     * of its own: UserSuspender already logs "Account suspended" for the act.
     */
    case Suspension = 'suspension';

    public function logged(): bool
    {
        return $this !== self::Suspension;
    }
}
