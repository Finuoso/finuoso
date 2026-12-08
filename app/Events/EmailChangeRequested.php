<?php

namespace App\Events;

use App\Models\User;

/**
 * A signed-in user asked to move their account to a new address and a link went
 * to it. Logged to auth.log by LogAuthEvent; the address is the one they typed.
 */
final class EmailChangeRequested
{
    public function __construct(
        public readonly User $user,
        public readonly string $email,
    ) {}
}
