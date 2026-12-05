<?php

namespace App\Http\Controllers\Mcp;

use App\Enums\ClientAudience;
use App\Services\ConnectedApps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * `POST /oauth/register` — dynamic client registration (RFC 7591) for an
 * assistant connecting to `/mcp`, laravel/mcp's controller with two changes:
 * every client it creates is marked `audience = mcp`, so its tokens open
 * `/mcp` and never `/api/v1` (App\Enums\ClientAudience), and none is created
 * while too many already hold no connection.
 *
 * The parent's validation is kept whole — redirect URIs against
 * config/mcp.php's list, no credentials in a URI, a public client with no
 * secret — and so is its response. The hook is grantMcpScope(), which the
 * parent calls on the freshly created client and which otherwise does
 * nothing here: it writes to an `oauth_clients.scopes` column this schema
 * does not have. The scopes an assistant may ask for are offered by the
 * discovery documents instead (OAuthMetadataController).
 */
class ClientRegistrationController extends OAuthRegisterController
{
    /**
     * The ceiling on unclaimed clients, ahead of everything the parent does.
     * The per-IP limiter cannot be what bounds the table: a hosted assistant
     * registers for every one of its users from a few shared addresses, so a
     * limit tight enough to stop a script refuses that vendor's users instead.
     * So the stock is bounded where the harm is, and a sign-in that finishes
     * frees its place by holding a token.
     *
     * 503 rather than 429: the refusal is not about this caller's rate, and an
     * edge jail counting 429s per address would otherwise collect them against
     * a vendor's shared address. Logged at most once an hour, and with no
     * address, for the automated-client policy's reason (docs/mcp-rules.md).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $ceiling = (int) config('finuoso.mcp.unclaimed_clients');

        if ($ceiling > 0 && app(ConnectedApps::class)->unclaimedAssistantCount() >= $ceiling) {
            if (Cache::add('mcp-register-ceiling-logged', true, now()->addHour())) {
                Log::channel('auth')->warning('Assistant registration refused: unclaimed client ceiling reached', [
                    'ceiling' => $ceiling,
                ]);
            }

            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'Too many assistant sign-ins are waiting to be finished. Try again later.',
            ], 503, ['Retry-After' => '3600']);
        }

        return parent::__invoke($request);
    }

    protected function grantMcpScope(mixed $client): void
    {
        if ($client instanceof Model) {
            $client->forceFill(['audience' => ClientAudience::Mcp->value])->save();
        }
    }
}
