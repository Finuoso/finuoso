<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client API's gate, half two: /api/v1 answers 404 while
 * `finuoso.api.enabled` is off — not 403, the accounts-off shape, since to an
 * install that never turned it on there is simply no such thing.
 *
 * First in the `api` group, ahead of auth:api, so a caller learns nothing —
 * not even that a bearer token would be read. Half one is in
 * AppServiceProvider::register(), and is a different mechanism for a reason
 * written there.
 */
class EnsureApiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('finuoso.api.enabled'), 404);

        return $next($request);
    }
}
