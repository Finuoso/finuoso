<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An administrator must have TOTP enrolled before the admin pages open.
 *
 * Applied to the three `can:`-gated groups in routes/web.php and to nothing
 * else: an admin without TOTP keeps using their own account exactly as before,
 * because the requirement is about the surface that can invite strangers onto
 * the platform, not about the person.
 *
 * **Order is load-bearing** — `can:` runs first, so a non-admin gets the
 * ordinary 403 rather than being told to go and enroll 2FA for a page they
 * could never reach either way.
 *
 * Deliberately not folded into the gates themselves. A gate can only answer
 * true or false, and `false` is a 403 dead end — the exact failure this is
 * written to avoid, on an app whose only administrator may not have enrolled
 * yet. It would also silently remove the `@can` navbar entries the moment it
 * landed, turning a lockout into a disappearance with nothing anywhere saying
 * why. The entries stay, and clicking one is what explains the policy.
 *
 * A passkey does **not** substitute, and the reason is specific to this app:
 * /passkeys/login is a *complete* sign-in, so "has a passkey" means the account
 * has an additional single-factor door — the opposite of what this buys. A
 * passkey is also bound to a device the operator may not be holding, while TOTP
 * is recoverable from the codes Fortify already issues. The honest counterpoint,
 * recorded so it does not have to be rediscovered: a passkey is phishing-
 * resistant and TOTP is not, so the stronger eventual policy is "admins must
 * have TOTP and may additionally have a passkey", with the end state being no
 * password path for admins at all. That is the direction, not this change.
 *
 * The safety net that makes enforcement safe at all is that both admin jobs
 * already have console equivalents — `finuoso:invite` and `finuoso:status` —
 * so an administrator who somehow ends up outside both pages can still do both
 * from `docker compose exec app`.
 */
class RequiresTwoFactorForAdmins
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('finuoso.admin.require_two_factor')) {
            return $next($request);
        }

        $user = $request->user();

        // Fortify's own definition, never a raw two_factor_secret read:
        // config/fortify.php sets 'confirm' => true, so this method already
        // means "confirmed", not "started". A half-finished enrollment is
        // exactly the state a raw column check would wave through.
        if ($user === null || $user->hasEnabledTwoFactorAuthentication()) {
            return $next($request);
        }

        $message = __('Administrator pages require two-factor authentication. Set it up below and you will be returned to where you were going.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        // Only for GET. `url.intended` is always replayed as a GET, so
        // remembering a POST here would 405 the reader after they had done
        // everything asked of them — the same reason RequiresRecentAuthentication
        // scopes its own intended-URL write.
        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        // A redirect to the place this can be fixed, never a 403. The anchor is
        // why the 2FA card carries an id: landing at the top of a settings page
        // and having to find the right card is most of the way to a dead end.
        //
        // Its own flash key rather than `status`, because that one renders as a
        // success alert and this is not one.
        return redirect()
            ->to(route('settings.security').'#two-factor')
            ->with('admin_2fa_required', $message);
    }
}
