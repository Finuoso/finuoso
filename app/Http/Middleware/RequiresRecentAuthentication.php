<?php

namespace App\Http\Middleware;

use App\Support\RecentAuthentication;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards passkey registration and removal (through the `password.confirm`
 * alias, bootstrap/app.php) and the social-account link/unlink endpoints in
 * place of Laravel's `password.confirm`, which a passwordless account can
 * never satisfy — see App\Support\RecentAuthentication.
 *
 * Each of these grants or revokes a permanent way into the account, so a
 * long-idle stolen session must not be able to change one silently; signing
 * in again with whatever method the account already has refreshes the
 * window. It also guards Settings → Your data, where the two actions are not
 * credential changes but are the two largest things a stolen session could do
 * with one: download the whole financial history, or destroy it.
 *
 * It also guards the operator's lever over somebody else's account
 * (/settings/users): suspending an account is at least as consequential as
 * unlinking your own Google identity, which was already guarded, and it is the
 * one action here whose subject is not the person taking it.
 *
 * `$context` picks the error field, the copy and the page to send a browser
 * back to — 'passkey' (default), 'social', 'data' or 'admin' — so each surface's
 * own `@error` block catches it and nobody is bounced to a tab they were not on.
 */
class RequiresRecentAuthentication
{
    public function handle(Request $request, Closure $next, string $context = 'passkey'): Response
    {
        if (RecentAuthentication::isRecent()) {
            return $next($request);
        }

        // Fortify guards its passkey and its two-factor routes with the one
        // `password.confirm` alias, which bootstrap/app.php binds to the
        // 'two-factor' context, so the route says which of the two this is.
        if ($context === 'two-factor' && $request->routeIs('passkey.*')) {
            $context = 'passkey';
        }

        [$message, $back] = match ($context) {
            'social' => [__('Please sign in again before changing your linked sign-in accounts.'), 'settings.security'],
            'data' => [__('Please sign in again before exporting or deleting your data.'), 'settings.data'],
            'admin' => [__('Please sign in again before changing another account.'), 'settings.users'],
            'two-factor' => [__('Please sign in again before changing two-factor authentication.'), 'settings.security'],
            'email' => [__('Please sign in again before changing your email address.'), 'settings.security'],
            default => [__('Please sign in again before changing your passkeys.'), 'settings.security'],
        };

        // The passkey and social endpoints are XHR-only (the ceremony is driven
        // from JS), so a redirect to a confirmation form would be swallowed. 403
        // with a reason is what the caller can actually surface.
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        // A browser navigation *can* be sent somewhere to fix this, and Fortify
        // already serves the form: confirming there stamps the same mark this
        // reads and returns the reader to where they were going. Scoped to the
        // 'data' and 'two-factor' contexts, whose whole surface is browser
        // navigation — the passkey and social endpoints take the JSON branch
        // above and their pages already carry a confirmation dialog of their own.
        //
        // 'admin' is here for the plainest reason of the three: /settings/users
        // is entirely browser navigation, and without this branch its refusal is
        // a dead end — the page says "please sign in again" and offers no way to
        // do it, which a browser pass caught immediately. The cost is the same
        // one the 'data' note describes: the POST is not resumed, so the reader
        // lands back on the page and presses the button again. One extra click
        // per confirmation window, against a control that otherwise cannot be
        // used at all.
        //
        // 'two-factor' is here because this class *replaces* Laravel's
        // `password.confirm` on Fortify's 2FA routes (aliased in
        // bootstrap/app.php). Fortify wires that alias on whenever the feature's
        // `confirmPassword` option is set, and it is — which would lock a
        // Google- or passkey-only account out of enrolling TOTP for good, since
        // it has no password to confirm. That is the same lockout this class was
        // written for on the passkey routes, arriving by a second road.
        //
        // 'email' is the Email address card's plain form post, browser
        // navigation like the rest, and the same one-extra-click trade.
        //
        // Only where there is a password to confirm, though. A Google- or
        // passkey-only account has a null one and would meet a form it can never
        // satisfy — the exact lockout this class exists to avoid — so it is told
        // the truth instead: sign in again, which stamps the mark too.
        if (in_array($context, ['data', 'two-factor', 'admin', 'email'], true) && $request->user()?->password !== null) {
            // Back to the page that offered the action, never to the action
            // itself, and both of the reasons are things that only show up when
            // you drive it. Resuming a DELETE would re-issue it as a GET and
            // 405 — `url.intended` is always replayed as a GET. And resuming an
            // *export* works, but a file download does not navigate: the archive
            // lands in the downloads folder while the reader is still looking at
            // "Confirm your password", which reads as nothing having happened.
            // One more click is the cheaper confusion, and it is one click per
            // confirmation window rather than per export.
            $request->session()->put('url.intended', route($back));

            return redirect()->route('password.confirm');
        }

        return redirect()->route($back)->withErrors([$context => $message]);
    }
}
