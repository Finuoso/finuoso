<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sign an account out everywhere — or everywhere but here.
 *
 * The one writer of all three halves of revocation, and all three are needed:
 * deleting the session rows ends what is open; cycling the remember token is
 * what stops a remember-me cookie quietly minting a new session, since that
 * cookie is validated against the column and never against a session row; and
 * an app signed in through the client API holds neither, only a token
 * (ConnectedApps). Before this class only the operator's suspension did all
 * three. The owner's own "Sign out other sessions" deleted rows alone, a
 * password reset only cycled the token, and a password change did nothing —
 * so whoever had stolen a session kept it through every recovery the owner
 * could make.
 *
 * Callers: UserSuspender (the operator, keeps nothing), ResetUserPassword (a
 * guest proving the mailbox, keeps nothing), UpdateUserPassword and
 * SecuritySettingsController::destroyOtherSessions (the owner, keeps the
 * session they are using).
 */
class SessionRevoker
{
    public function __construct(private readonly ConnectedApps $connectedApps) {}

    /**
     * @param  string|null  $keepSessionId  the session the owner is using, left open
     * @return array{sessions: int, apps: int}
     */
    public function revoke(User $user, ?string $keepSessionId = null): array
    {
        $sessions = DB::table('sessions')
            ->where('user_id', $user->id)
            ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();

        $user->forceFill(['remember_token' => Str::random(60)])->save();

        $apps = $this->connectedApps->revokeAll($user);

        if ($keepSessionId !== null) {
            $this->keepThisDeviceRemembered($user);
        }

        return ['sessions' => $sessions, 'apps' => $apps];
    }

    /**
     * Cycling the token voids every remember-me cookie, this browser's too. If
     * this browser carried one, issue it again under the new token — exactly
     * what the framework's own logoutOtherDevices() does for the device that
     * asked, and through the guard's own method so the cookie's format stays
     * the framework's business.
     */
    private function keepThisDeviceRemembered(User $user): void
    {
        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard || $guard->id() !== $user->id) {
            return;
        }

        (function () use ($user): void {
            if ($this->recaller() !== null || $this->getCookieJar()->hasQueued($this->getRecallerName())) {
                $this->user()->setRememberToken($user->getRememberToken());
                $this->queueRecallerCookie($this->user());
            }
        })->call($guard);
    }
}
