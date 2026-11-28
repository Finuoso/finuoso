<?php

namespace App\Http\Controllers\Mcp;

use App\Enums\ClientAudience;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * `POST /oauth/register` — dynamic client registration (RFC 7591) for an
 * assistant connecting to `/mcp`, laravel/mcp's controller with one change:
 * every client it creates is marked `audience = mcp`, so its tokens open
 * `/mcp` and never `/api/v1` (App\Enums\ClientAudience).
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
    protected function grantMcpScope(mixed $client): void
    {
        if ($client instanceof Model) {
            $client->forceFill(['audience' => ClientAudience::Mcp->value])->save();
        }
    }
}
