<?php

namespace App\Services;

use App\Events\AccountClosing;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\User;
use App\Support\AdminRoster;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Closing an account, for real: every row goes, and nothing is left holding a
 * dangling reference to a person who asked to be forgotten.
 *
 * Most of it is the database's own doing — all 28 domain tables and `passkeys`
 * declare `foreignId('user_id')->constrained()->cascadeOnDelete()`, and
 * `budget_items` and `transaction_splits` cascade from their own parents — so
 * `$user->delete()` clears the great majority. What that leaves is the short
 * list this class exists for, and each entry is something a cascade structurally
 * cannot reach:
 *
 * - **`sessions.user_id` is a bare indexed column with no foreign key**, so the
 *   rows survive the delete. They carry an IP and a user agent, which is exactly
 *   the kind of record the request was about, and a stale row would also keep a
 *   signed-in browser alive against an account that no longer exists.
 * - **`password_reset_tokens` is keyed by email**, not by id, so an outstanding
 *   reset link would still resolve after the account was gone.
 * - **Passport's `oauth_*` tables carry no foreign key either** (the oauth
 *   migration says why), so an app's tokens would outlive the account; and a
 *   live refresh token against a deleted id is a door into whoever gets that id
 *   next on a database that reuses them. ConnectedApps::purge().
 * - **Parked CSV uploads are files**, under `imports/{id}`. A bank export is the
 *   rawest financial data the app ever holds and no database delete touches it.
 * - **`invitations.invited_by` is `nullOnDelete`**, which is already right and is
 *   left alone: an invitation this user sent belongs to the person who accepted
 *   it, and nulling the sender is the whole point of that constraint.
 *
 * Two things are deliberately *kept*, and the privacy page says so rather than
 * this class deciding quietly. `storage/logs/auth.log` keeps its entries: it is
 * the security audit trail, fail2ban reads it, and rewriting a tamper-evident log
 * on request would defeat what it is for. `auth_event_counts` and
 * `status_snapshots` are pure aggregates that carry no identity at all — there is
 * nothing in them to delete.
 */
class UserAccountDeleter
{
    /**
     * Why this account may not be closed, or null if it may be.
     *
     * The last admin is the one refusal. `is_admin` gates `manage-invitations`,
     * and this app has no public registration — so an admin-less deployment
     * cannot create another account by any route short of the console, which is
     * a locked door rather than an inconvenience. Deliberately phrased as a
     * *reason* rather than a boolean, because the screen has to say it.
     */
    public function blockedBecause(User $user): ?string
    {
        // The fact lives in AdminRoster because UserSuspender asks it too, and
        // two copies of a predicate this consequential can drift apart with the
        // drift only showing up as a deployment nobody can administer. The
        // sentence stays here: "closing it" and "suspending it" read differently
        // to whoever is being refused.
        if (! AdminRoster::isLastAdmin($user)) {
            return null;
        }

        return 'This is the only administrator account. Finuoso has no public sign-up, so closing it '
            .'would leave nobody able to invite anyone — make another account an administrator first.';
    }

    /**
     * @throws \RuntimeException when the account may not be closed
     */
    public function delete(User $user): void
    {
        if ($reason = $this->blockedBecause($user)) {
            throw new \RuntimeException($reason);
        }

        $id = $user->id;
        $email = $user->email;
        $connections = BankConnection::query()->where('user_id', $id)->get();

        // For an operator's package with something to undo outside the database
        // (docs/access-rules.md). Before the transaction, while the row exists.
        // A listener's failure is reported, never allowed to stop the delete:
        // the owner asked to leave, and the exit rule says nothing added may
        // stand in the way.
        try {
            event(new AccountClosing($user));
        } catch (Throwable $e) {
            report($e);
        }

        DB::transaction(function () use ($user, $id, $email) {
            DB::table('sessions')->where('user_id', $id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            app(ConnectedApps::class)->purge($user);
            // Closing the account withdraws every agreement, which outlives it
            // with its owner nulled and its address and browser erased (the
            // consent rule in docs/bank-sync-rules.md). Before the delete, which
            // is what nulls the owner and with it the way to find the rows.
            BankConsent::anonymizeFor($id);

            $user->delete();
        });

        // Outside the transaction on purpose: a filesystem delete cannot be
        // rolled back, so doing it inside would risk destroying the uploads of
        // an account the database then kept.
        Storage::deleteDirectory('imports/'.$id);

        // The cascade removed the rows; the credentials still work at the
        // provider until told otherwise. Queued after the commit, and retried.
        $connections->each->removeAtProvider();

        // The audit trail outlives the account, which is the point of it.
        Log::channel('auth')->info('Account closed', ['user_id' => $id, 'email' => $email]);
    }
}
