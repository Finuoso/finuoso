<?php

use App\Http\Controllers\Mcp\ClientRegistrationController;
use App\Http\Controllers\Mcp\OAuthMetadataController;
use App\Http\Middleware\EnsureMcpEnabled;
use App\Mcp\Servers\FinuosoServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * The MCP server (ROADMAP "LLM access"), loaded by laravel/mcp's provider. Every
 * route here 404s while FINUOSO_MCP_ENABLED is off (EnsureMcpEnabled, first in
 * each stack). Passport's /oauth/authorize and /oauth/token, which an assistant
 * signs in through, are Passport's own and are decided at boot instead.
 *
 * Mcp::oauthRoutes() is deliberately not called: it advertises a single `mcp:use`
 * scope (OAuthMetadataController says why that is not enough) and registers the
 * package's registration controller rather than ours, which marks a client's
 * audience (ClientRegistrationController).
 */

Route::middleware(EnsureMcpEnabled::class)->group(function () {
    Route::get('/.well-known/oauth-protected-resource', [OAuthMetadataController::class, 'protectedResource'])
        ->name('mcp.protected-resource');
    Route::get('/.well-known/oauth-protected-resource/mcp', [OAuthMetadataController::class, 'protectedResource'])
        ->name('mcp.protected-resource.mcp');
    Route::get('/.well-known/oauth-authorization-server', [OAuthMetadataController::class, 'authorizationServer'])
        ->name('mcp.authorization-server');

    // Anonymous by nature — an assistant registers before anyone has signed in —
    // so it is throttled per IP and creates nothing but a client row with no
    // secret and no tokens. The consent screen is what stands between a
    // registration and an account.
    Route::post('/oauth/register', ClientRegistrationController::class)
        ->middleware('throttle:mcp-register')
        ->name('mcp.register');
});

Mcp::web('/mcp', FinuosoServer::class)->middleware('mcp')->name('mcp');
