<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;

/**
 * Passport's authorize screen, except that consent is asked for every time.
 *
 * Upstream skips the screen when the user already holds a live token for the
 * same client and scopes. That is a convenience for a web client whose redirect
 * is an https URL only it can receive, and a hole for ours: the mobile app
 * returns through a custom scheme (`finuoso://`), which any app on the phone may
 * register. A look-alike app can start the flow under our client id with its
 * own PKCE pair, and with the screen skipped it would leave with a token while
 * the user saw nothing. PKCE cannot help there, because the look-alike made the
 * challenge itself — the screen naming the client and its scopes is the one
 * thing standing between it and the account.
 *
 * Bound over the parent in AppServiceProvider, because Passport registers its
 * own routes by the parent's class name. See docs/api-rules.md.
 */
class OAuthAuthorizationController extends AuthorizationController
{
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
