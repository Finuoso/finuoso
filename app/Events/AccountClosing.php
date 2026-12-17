<?php

namespace App\Events;

use App\Models\User;

/**
 * UserAccountDeleter is about to delete this account. Fired once its own
 * refusals have passed and before its transaction opens, while the user row and
 * everything hanging off it still exist.
 *
 * For a listener with something to undo outside the database, such as an
 * operator's package cancelling a subscription at a payment provider. Nothing in
 * the app listens. A listener must not throw to stop the delete: the account
 * owner asked for it, and the exit rule (docs/access-rules.md) says nothing an
 * operator adds may stand in the way. It runs before the transaction for the
 * same reason the deleter revokes bank links after it: a call to another
 * service cannot be rolled back, and holding a transaction open across one is
 * the pattern the deleter avoids.
 */
final class AccountClosing
{
    public function __construct(
        public readonly User $user,
    ) {}
}
