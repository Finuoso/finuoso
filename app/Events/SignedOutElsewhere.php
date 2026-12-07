<?php

namespace App\Events;

use App\Enums\RevocationReason;
use App\Models\User;

/**
 * SessionRevoker ended an account's other sessions, remember-me cookies and
 * connected apps. Fired so that LogAuthEvent writes the line, in the same
 * shape as every other auth.log entry, rather than a second writer of its own.
 *
 * It replaces the framework's OtherDeviceLogout, which only
 * Auth::logoutOtherDevices() fires and which nothing here calls since the
 * revoker took over: a password change, a reset and "Sign out everywhere
 * else" were all going unlogged.
 */
final class SignedOutElsewhere
{
    public function __construct(
        public readonly User $user,
        public readonly RevocationReason $reason,
        public readonly int $sessions,
        public readonly int $apps,
    ) {}
}
