<?php

namespace App\Http\Middleware;

use App\Enums\ClientAudience;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a bearer token whose client was registered for the other door.
 *
 * Runs after `auth:api`, on both groups: `/api/v1` takes `api` and `/mcp`
 * takes `mcp`. A phone's token at `/mcp`, or a self-registered assistant's at
 * `/api/v1`, is answered 401 `invalid_token`, which is what the MCP spec asks
 * for a token not issued for this server. 401 rather than 403 because no
 * scope would fix it: the client needs a token from the right registration.
 * App\Enums\ClientAudience records why the client row is where this lives.
 */
class EnsureTokenAudience
{
    public function handle(Request $request, Closure $next, string $audience): Response
    {
        $clientId = $request->user()?->token()?->oauth_client_id;
        $client = $clientId === null ? null : Passport::client()->newQuery()->find($clientId);

        if ($client === null || $client->getAttribute('audience') !== ClientAudience::from($audience)->value) {
            return response()->json([
                'message' => 'This token was not issued for this service.',
                'code' => 'invalid_token',
            ], 401);
        }

        return $next($request);
    }
}
