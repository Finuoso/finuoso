<?php

namespace App\Listeners;

use App\Support\RecentAuthentication;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * A passkey assertion is a strong authentication, so record it the way a password
 * confirmation or a Google sign-in is recorded. That is what lets a passwordless
 * account set its first password and manage its passkeys in the session it just
 * signed into — see App\Support\RecentAuthentication.
 *
 * The old laragear ceremony controller did this inline; with routes now owned by
 * the package, the event is the seam.
 *
 * Wired by Laravel's listener discovery off the PasskeyVerified type-hint below.
 * Do NOT also register it in AppServiceProvider — that registers it twice.
 */
class StampPasskeyVerification
{
    public function handle(PasskeyVerified $event): void
    {
        RecentAuthentication::stamp();
    }
}
