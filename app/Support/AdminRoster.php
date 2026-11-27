<?php

namespace App\Support;

use App\Models\User;

/**
 * Who can still administer this deployment.
 *
 * One fact, asked by two services that must never disagree about it:
 * App\Services\UserAccountDeleter refuses to close the last administrator's
 * account, and App\Services\UserSuspender refuses to suspend it. Each keeps its
 * own sentence — "closing it" and "suspending it" read differently to whoever
 * is being refused — but the *fact* lives here, because two copies of a
 * predicate this consequential is two copies that can drift apart, and the
 * drift would only show up as a deployment nobody can administer.
 *
 * Why it matters at all: `is_admin` gates `manage-invitations`, `manage-users`
 * and `view-system-status`, and this app has no public registration. An
 * admin-less deployment cannot create another account by any route short of the
 * console, which is a locked door rather than an inconvenience.
 */
class AdminRoster
{
    /**
     * Whether anyone can administer this deployment at all — the question
     * App\Support\FirstRunSetup asks to decide whether /setup is open. Suspended
     * administrators do not count, for the reason isLastAdmin() gives.
     */
    public static function hasActiveAdmin(): bool
    {
        return User::query()
            ->where('is_admin', true)
            ->whereNull('suspended_at')
            ->exists();
    }

    /**
     * Whether this user is the only administrator left standing.
     *
     * A *suspended* administrator does not count toward the roster: they cannot
     * sign in, so an account that could only be reached by suspending them is
     * not reachable. That is what stops the two guards being circumventable in
     * sequence — suspend one admin, then the other is suddenly "not the last"
     * and can be suspended too, leaving nobody.
     */
    public static function isLastAdmin(User $user): bool
    {
        if (! $user->is_admin) {
            return false;
        }

        return ! User::query()
            ->where('is_admin', true)
            ->whereNull('suspended_at')
            ->whereKeyNot($user->id)
            ->exists();
    }
}
