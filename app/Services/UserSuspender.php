<?php

namespace App\Services;

use App\Models\User;
use App\Support\AdminRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Closes and reopens an account's doors, on the operator's say-so.
 *
 * The UserAccountDeleter shape, deliberately: the two are the operator's and the
 * user's ends of the same question, and a reader who has understood one should
 * recognise the other. The difference in kind is that this one destroys nothing
 * — no row is touched beyond a timestamp, so reinstating restores the account
 * whole. That is why suspension rather than deletion is the lever: the first
 * move against a compromised account and against an abusive one is the same,
 * end access now and decide later, and it must not foreclose the decision.
 */
class UserSuspender
{
    /**
     * Why this account may not be suspended, or null if it may be.
     *
     * A *reason* rather than a boolean, the blockedBecause() convention, because
     * the screen prints it beside a disabled button.
     */
    public function blockedBecause(User $user, User $by): ?string
    {
        if ($user->is($by)) {
            return 'This is your own account. Suspending it would sign you out and leave you '
                .'unable to undo it from here — ask another administrator, or use the console.';
        }

        if (AdminRoster::isLastAdmin($user)) {
            return 'This is the only administrator account left. Finuoso has no public sign-up, so '
                .'suspending it would leave nobody able to invite anyone — make another account an '
                .'administrator first.';
        }

        return null;
    }

    /**
     * Close an account's doors.
     *
     * `$force` is for the console only. Both refusals in blockedBecause() are
     * about an operator locking themselves out of a web page, and neither
     * describes somebody holding a shell on the host — who has already proved
     * more than any session can, and who is the person the last-administrator
     * guard exists to leave a route open *for*.
     *
     * @throws \RuntimeException when the account may not be suspended
     */
    public function suspend(User $user, User $by, bool $force = false): void
    {
        if (! $force && $reason = $this->blockedBecause($user, $by)) {
            throw new \RuntimeException($reason);
        }

        DB::transaction(function () use ($user) {
            // forceFill because suspended_at is not fillable and must not become
            // so — it is an operator's judgement about an account, and nothing
            // arriving in a request should be able to set or clear it.
            $user->forceFill(['suspended_at' => now()])->save();

            $this->revokeSessions($user);
        });

        // Outside the transaction, and a *new* message string. The three strings
        // fail2ban's finuoso-auth jail matches on must not change — a changed one
        // disables that jail silently — so this adds a fourth rather than reusing
        // any of them.
        Log::channel('auth')->warning('Account suspended', [
            'user_id' => $user->id,
            'email' => $user->email,
            'by' => $by->id,
            'forced' => $force,
        ]);
    }

    /**
     * The same act with nobody performing it — the throttle-strike rule
     * (App\Services\ThrottleStrikes) deciding an account is a script.
     *
     * Skips blockedBecause() because both of its refusals are about an operator
     * acting on themselves, and there is no operator here. It refuses an
     * administrator instead, defensively: ThrottleStrikes already only alerts
     * for one, and an automatic lever that could close the operator's own door
     * would turn one noisy browser tab into a lockout.
     *
     * The reason goes to auth.log and not to a column — the suspension
     * migration records why there is no `suspended_reason`, and it holds here:
     * the audit trail already outlives the account and is what fail2ban reads.
     *
     * @throws \RuntimeException for an administrator
     */
    public function suspendAutomatically(User $user, string $reason): void
    {
        if ($user->is_admin) {
            throw new \RuntimeException('Administrators are never suspended automatically.');
        }

        DB::transaction(function () use ($user) {
            $user->forceFill(['suspended_at' => now()])->save();

            $this->revokeSessions($user);
        });

        Log::channel('auth')->warning('Account suspended', [
            'user_id' => $user->id,
            'email' => $user->email,
            'by' => null,
            'automatic' => true,
            'reason' => $reason,
        ]);
    }

    /**
     * Reversible, but not transparent.
     *
     * The column is cleared and nothing else is: the sessions stay gone and the
     * remember token stays cycled, so the user signs in again rather than
     * resuming where they were. Restoring a session that was revoked because the
     * account might be compromised would undo the half of this that mattered.
     */
    public function reinstate(User $user, User $by): void
    {
        $user->forceFill(['suspended_at' => null])->save();

        Log::channel('auth')->warning('Account reinstated', [
            'user_id' => $user->id,
            'email' => $user->email,
            'by' => $by->id,
        ]);
    }

    /**
     * Sign an account out everywhere, without its password.
     *
     * SecuritySettingsController::destroyOtherSessions is the same act done by
     * the account's own owner, and it reaches the remember token through
     * Auth::logoutOtherDevices($password) — which an operator acting on somebody
     * else cannot call. Hence the token is cycled directly here.
     *
     * All three halves are needed and none is redundant. Deleting the session rows
     * ends what is open; cycling the token is what stops a remember-me cookie
     * quietly minting a new one, since that cookie is validated against the
     * column and never against a session row; and an app signed in through the
     * client API holds neither, only a token (ConnectedApps).
     */
    public function revokeSessions(User $user): int
    {
        $count = DB::table('sessions')->where('user_id', $user->id)->delete();

        $user->forceFill(['remember_token' => Str::random(60)])->save();

        app(ConnectedApps::class)->revokeAll($user);

        return $count;
    }
}
