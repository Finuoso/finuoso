<?php

namespace App\Http\Middleware;

use App\Contracts\AccountAccess;
use App\Exceptions\CodedHttpException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a write from an account that AccountAccess holds to read-only.
 *
 * On the web group and the api group, the same two places as EnsureNotSuspended
 * and for the same reason: the auth route group is not the whole signed-in
 * surface (Fortify's routes and the passkey ceremony sit outside it), and the
 * api group reads its bearer token only once auth:api has run, so it goes after
 * that. Not on the mcp group: every MCP tool is read-only already
 * (docs/mcp-rules.md), and its JSON-RPC posts are reads.
 *
 * A read never asks. GET, HEAD and OPTIONS pass before anything else, so
 * pages, reports and the data export stay open, and an install running the
 * default OpenAccess pays one call per write. A write from a read-only account
 * passes only on a route named in finuoso.access.always_open: the exits that
 * docs/access-rules.md keeps in core so that no package can put leaving, or
 * securing, an account behind anything it adds. A package adds its own routes there.
 *
 * Refused, a request that wants JSON (apiFetch, a modal form, the client API)
 * gets a 403 with the package's sentence and the code read_only; a plain form
 * post goes back where it came from with that sentence as the toast.
 */
class EnsureAccountAccess
{
    public function __construct(private readonly AccountAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $level = $this->access->levelFor($user);

        if (! $level->isReadOnly() || $request->routeIs(...config('finuoso.access.always_open', []))) {
            return $next($request);
        }

        if ($request->expectsJson() || ! $request->hasSession()) {
            throw new CodedHttpException(403, 'read_only', $level->message);
        }

        return back()->with('status', $level->message);
    }
}
