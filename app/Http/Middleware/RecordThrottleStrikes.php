<?php

namespace App\Http\Middleware;

use App\Enums\ClientAudience;
use App\Services\ThrottleStrikes;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Hands every 429 a signed-in user draws to the throttle-strike rule.
 *
 * Reads the *response* status rather than catching ThrottleRequestsException,
 * and that is the whole design. A limiter with a `->response()` callback — the
 * retirement simulation's — throws HttpResponseException instead, and the
 * CSV upload ceiling throws from inside a controller; the routing pipeline
 * renders each of those into a response at its own stage, so by the time
 * control returns here every refusal is simply a 429. An exception type-hint
 * would have missed one of them silently.
 *
 * Sits in the web group *before* ThrottleRequests:web so it wraps the backstop
 * and every route-level limiter, and after EnsureNotSuspended so a suspended
 * account is turned away before anything is counted. Guests are ignored: the
 * caddy-abuse and finuoso-auth jails already cover an address with no account.
 */
class RecordThrottleStrikes
{
    public function __construct(private ThrottleStrikes $strikes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS && $user = $request->user()) {
            try {
                // An assistant over MCP is counted against its connection and
                // disconnected, never against its owner (the automated-client
                // policy, ThrottleStrikes::recordAssistant).
                ClientAudience::ofBearer($user) === ClientAudience::Mcp
                    ? $this->strikes->recordAssistant($user, ClientAudience::bearerClientId($user))
                    : $this->strikes->record($user, $request->ip());
            } catch (Throwable $e) {
                // A failure to count must never turn a refusal into a 500.
                Log::error('Could not record a throttle strike', [
                    'user_id' => $user->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $response;
    }
}
