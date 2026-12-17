<?php

namespace App\Support;

use App\Contracts\AccountAccess;
use App\Models\User;

/**
 * The app's own answer to AccountAccess: every account has full access. What
 * every install runs unless an operator's package binds something else.
 */
final class OpenAccess implements AccountAccess
{
    public function levelFor(User $user): AccessLevel
    {
        return AccessLevel::full();
    }
}
