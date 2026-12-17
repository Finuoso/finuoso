<?php

namespace App\Contracts;

use App\Models\User;
use App\Support\AccessLevel;

/**
 * Whether an account may change its data, or only read it.
 *
 * The one question the app asks before a write, and the seam an operator's own
 * package answers. The app binds OpenAccess, which always says full, so an
 * install with no package behaves exactly as if this did not exist. A package
 * binds its own implementation in its service provider; OpenAccess is bound
 * with singletonIf, so the package wins whichever provider registers first.
 *
 * Read-only is the only other answer on purpose. An account is never locked out
 * of its own data from here: reading, the data export, signing out and closing
 * the account stay open whatever an implementation says, which is the exit rule
 * in docs/access-rules.md and is enforced by EnsureAccountAccess, not left to
 * each package.
 */
interface AccountAccess
{
    public function levelFor(User $user): AccessLevel;
}
