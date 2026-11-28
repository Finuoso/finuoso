<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server's gate: `/mcp`, its discovery documents and client
 * registration answer 404 while `finuoso.mcp.enabled` is off — the
 * EnsureApiEnabled shape, first in its group so a caller learns nothing.
 *
 * Separate from the API's gate so a self-hoster can run the phone app without
 * opening the account to an assistant, and the reverse. Passport's own
 * `/oauth` routes are decided at boot instead (AppServiceProvider::register()),
 * and are registered when either gate is on.
 */
class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('finuoso.mcp.enabled'), 404);

        return $next($request);
    }
}
