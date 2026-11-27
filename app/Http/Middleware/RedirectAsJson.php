<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands a redirect back to a modal form (resources/js/modal-form.js) as data
 * instead of as a redirect, so the browser performs the navigation itself.
 *
 * The form posts with fetch, which cannot usefully deal with the 302 these
 * controllers answer with: following it spends the flashed status message on a
 * page nobody sees, and `redirect: 'manual'` yields an opaque response whose
 * Location cannot be read — no good for the forms that redirect somewhere other
 * than back (a new scenario goes to its own URL, a line item to #needs). So the
 * target is returned as JSON and the client navigates. Controllers keep one
 * shape, and the flash — already in the session bag by the time
 * redirect()->with() returns — survives for the navigation that follows.
 *
 * Appended to the web group, so it is the innermost wrapper and converts the
 * response *inside* StartSession: the session is still saved normally.
 *
 * Gated on the header rather than expectsJson(), because every existing
 * apiFetch caller sends Accept: application/json too and none of them expects a
 * redirect to arrive as a payload.
 */
class RedirectAsJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        return $response instanceof RedirectResponse && $request->hasHeader('X-Modal-Form')
            ? response()->json(['redirect' => $response->getTargetUrl()])
            : $response;
    }
}
