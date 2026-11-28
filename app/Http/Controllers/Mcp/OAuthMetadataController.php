<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The two discovery documents an MCP client reads before it signs in:
 * protected-resource metadata (RFC 9728, "who issues tokens for /mcp, and
 * which scopes") and authorization-server metadata (RFC 8414, "where the
 * authorize, token and registration endpoints are").
 *
 * Served here rather than by laravel/mcp's Mcp::oauthRoutes(), which
 * advertises its own single `mcp:use` scope and nothing else. That would make
 * every assistant's token one undivided grant, where the scope rule
 * (docs/api-rules.md) needs each tool to name a read scope the user saw on
 * the consent screen. So the scopes offered are `finuoso.mcp.scopes`, in the
 * `api.scopes` vocabulary, and the package is used for the transport alone.
 */
class OAuthMetadataController extends Controller
{
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => config('finuoso.mcp.scopes'),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => route('mcp.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => config('finuoso.mcp.scopes'),
        ]);
    }
}
