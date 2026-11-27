<?php

namespace App\Http\Middleware;

use App\Services\ConnectedApps;
use App\Support\AccountSuspension;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a suspended account away, wherever it got in.
 *
 * Registered on the **web group** in bootstrap/app.php, and both halves of that
 * are load-bearing.
 *
 * Not the `auth` route group, which is not the whole authenticated surface:
 * config/passkeys.php puts the ceremony routes on `['web']` with no `auth` at
 * all, Fortify's own routes (/user/two-factor-*, /user/confirm-password) are
 * not in it either, and /auth/{provider}/callback writes a social identity for
 * a signed-in user from outside every group. One append to `web` covers all of
 * them, and covers whatever group is added next year.
 *
 * The passkey path in particular is covered *only* from here. The package owns
 * that ceremony and there is no pre-authentication hook — PasskeyVerified fires
 * after the fact, where a listener cannot compose a response. /passkeys/login
 * redirects to `/`, which is a web route, and this refuses the very next
 * request. A future simplification to "just put it in the auth group" would
 * break that silently, which is why it is written down here rather than only in
 * the plan that produced it.
 *
 * Not global either. That would put a user lookup in front of /up, which the
 * nginx healthcheck and docker/deploy.sh's gate poll every fifteen seconds —
 * the same reasoning bootstrap/app.php already records for the web throttle.
 *
 * It is on the `api` group as well, which is the one group it does *not* cover
 * by being on `web` — and there it must come after auth:api, since a bearer
 * token is only read when that runs. docs/api-rules.md.
 */
class EnsureNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isSuspended()) {
            return $next($request);
        }

        $message = AccountSuspension::message();

        // The client API: a bearer token, and no session to end. Its tokens are
        // what this request came in on, so they are what gets revoked — every
        // one, not just this one, for the reason the sessions are below. 401 for
        // the same reason too: to an app, it reads as "signed out".
        if (! $request->hasSession()) {
            app(ConnectedApps::class)->revokeAll($user);

            return response()->json(['message' => $message], 401);
        }

        // Every session row, not just this one: a suspended user with three
        // browsers open loses all three at the first request from any of them,
        // and it is one indexed delete on a request already being refused.
        DB::table('sessions')->where('user_id', $user->id)->delete();

        // This is what cycles users.remember_token (SessionGuard::logout calls
        // cycleRememberToken) and clears the cookie on this browser. Deleting
        // the session rows alone does not: a remember-me cookie is validated
        // against the column, never against a session row, so without this the
        // next request silently re-authenticates and the suspension is a
        // suggestion.
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // 401 rather than 403, because resources/js/api.js already treats 401 as
        // "session gone, go to /login" and navigates — which is exactly what has
        // just happened. A 403 would be surfaced as an error message on a page
        // whose state is already dead.
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 401);
        }

        // Deliberately no log line. A blocked browser can retry in a loop, and
        // this file is read by AlertOnAuthAnomaly and by fail2ban's
        // finuoso-auth jail — flooding it would bury the attacks it exists to
        // notice. The suspension *event* is logged once, by UserSuspender.
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
