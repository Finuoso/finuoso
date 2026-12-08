<?php

namespace App\Events;

use App\Models\User;

/**
 * An account's email address changed, confirmed from the new inbox. `$user`
 * already carries the new address; `$previous` is the one it replaced.
 */
final class EmailChanged
{
    public function __construct(
        public readonly User $user,
        public readonly string $previous,
    ) {}
}
