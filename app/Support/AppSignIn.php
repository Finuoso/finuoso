<?php

namespace App\Support;

use App\Enums\ClientAudience;
use Illuminate\Http\Request;

/**
 * The phone app's sign-in, seen from the two ends the app cannot see itself:
 * which registered client is the app (GET /api/v1/server), and whether the
 * login page being drawn was reached from one (the app sign-in rule in
 * docs/api-rules.md).
 */
final class AppSignIn
{
    /**
     * The client id an app should sign in with: `finuoso.api.app_client_id`,
     * while it names a live client registered by the operator. Null otherwise,
     * so a typo or a revoked client reads as "none named" rather than sending
     * a phone to a sign-in that can only fail.
     */
    public static function clientId(): ?string
    {
        $id = config('finuoso.api.app_client_id');

        return is_string($id) && $id !== '' && ClientAudience::ofLiveClient($id) === ClientAudience::Api ? $id : null;
    }

    /**
     * Whether the login page should leave out third-party sign-in: the setting
     * is on, and the page was reached from an app's authorize request. An
     * assistant connecting over MCP is a browser flow like any other and keeps it.
     */
    public static function hidesSocial(Request $request): bool
    {
        if (! config('finuoso.api.enabled') || ! config('finuoso.api.hide_social_sign_in') || ! $request->hasSession()) {
            return false;
        }

        $intended = $request->session()->get('url.intended');
        if (! is_string($intended) || trim((string) parse_url($intended, PHP_URL_PATH), '/') !== 'oauth/authorize') {
            return false;
        }

        parse_str((string) parse_url($intended, PHP_URL_QUERY), $query);
        $client = $query['client_id'] ?? null;

        return is_string($client) && ClientAudience::ofLiveClient($client) === ClientAudience::Api;
    }
}
