<?php

use App\Http\Middleware\RequiresRecentAuthentication;

return [

    /*
    |--------------------------------------------------------------------------
    | Relying Party ID
    |--------------------------------------------------------------------------
    |
    | The relying party ID represents your application in the WebAuthn protocol.
    | This is typically your domain (e.g., "example.com"). Passkeys are bound
    | to this ID and can only be verified on matching domains.
    |
    | Set EXPLICITLY, never derived from APP_URL as the package default does: a
    | credential is bound to this ID, so moving it makes every registered passkey
    | unusable and forces every user to re-enroll. Pin it to the apex
    | of your domain (example.com) on purpose — an origin may claim any registrable parent, so a
    | future instance at app2.example.com inherits working passkeys. A test environment should use a
    | different registrable domain entirely, so the two can never overlap.
    |
    */

    'relying_party_id' => env('WEBAUTHN_ID') ?: parse_url(config('app.url'), PHP_URL_HOST),

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | The origins permitted to complete WebAuthn ceremonies. Passkeys bound
    | to the relying party ID above will only verify when the browser
    | reports one of these origins. Defaults to your application URL.
    |
    | WEBAUTHN_ORIGINS is a comma-separated list, for when the RP domain differs
    | from APP_URL.
    |
    */

    'allowed_origins' => array_filter(
        explode(',', (string) env('WEBAUTHN_ORIGINS')) ?: []
    ) ?: [config('app.url')],

    /*
    |--------------------------------------------------------------------------
    | User Handle Secret
    |--------------------------------------------------------------------------
    |
    | Secret used to derive a stable WebAuthn user handle from each user model.
    |
    | ALWAYS SET THIS EXPLICITLY in a deployed environment. The handle is an
    | HMAC over the user's table and key with this secret (see
    | PasskeyAuthenticatable::getPasskeyUserHandle), so left at the APP_KEY
    | fallback, rotating APP_KEY silently changes every user handle and breaks
    | every registered passkey. Keeping them independent means an APP_KEY
    | rotation costs sessions and 2FA secrets, not credentials.
    |
    | It is a second unrecoverable secret: escrow it beside APP_KEY (see
    | the hosting operator's runbook), and never share one between environments.
    |
    */

    'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config('app.key')),

    /*
    |--------------------------------------------------------------------------
    | WebAuthn Timeout
    |--------------------------------------------------------------------------
    |
    | The timeout in milliseconds for WebAuthn operations. This determines
    | how long users have to complete passkey registration or verification.
    |
    */

    'timeout' => 60000,

    /*
    |--------------------------------------------------------------------------
    | Authentication Guard
    |--------------------------------------------------------------------------
    |
    | The authentication guard to use when logging in users with passkeys.
    | This should match your application's primary authentication guard.
    |
    */

    'guard' => 'web',

    /*
    |--------------------------------------------------------------------------
    | Passkeys Routes Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify which middleware Passkeys will assign to the routes
    | that it registers with the application. If necessary, you may change
    | these middleware but typically this provided default is preferred.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Passkeys Management Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify the middleware applied to passkey management routes
    | that create or delete passkeys. By default, Laravel's password
    | confirmation middleware is used.
    |
    | The package default of `password.confirm` is NOT usable here: passwords may
    | be null (Google/passkey-only accounts), and such a user could never satisfy
    | it — they could never add a passkey, which is the case the feature exists to
    | serve. RequiresRecentAuthentication asks for the same freshness window
    | without assuming a password exists; a Google or passkey sign-in stamps it
    | too. See App\Support\RecentAuthentication.
    |
    */

    'management_middleware' => [RequiresRecentAuthentication::class],

    /*
    |--------------------------------------------------------------------------
    | Passkeys Throttling
    |--------------------------------------------------------------------------
    |
    | Middleware used to throttle passkey endpoints. Set to null to disable.
    |
    */

    'throttle' => 'throttle:6,1',

    /*
    |--------------------------------------------------------------------------
    | Redirect
    |--------------------------------------------------------------------------
    |
    | The path to redirect to after successful passkey verification.
    |
    */

    'redirect' => '/',

];
