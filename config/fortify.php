<?php

use Laravel\Fortify\Features;

return [

    /*
    |--------------------------------------------------------------------------
    | Fortify Guard
    |--------------------------------------------------------------------------
    |
    | Here you may specify which authentication guard Fortify will use while
    | authenticating users. This value should correspond with one of your
    | guards that is already present in your "auth" configuration file.
    |
    */

    'guard' => 'web',

    /*
    |--------------------------------------------------------------------------
    | Fortify Password Broker
    |--------------------------------------------------------------------------
    |
    | Here you may specify which password broker Fortify can use when a user
    | is resetting their password. This configured value should match one
    | of your password brokers setup in your "auth" configuration file.
    |
    */

    'passwords' => 'users',

    /*
    |--------------------------------------------------------------------------
    | Username / Email
    |--------------------------------------------------------------------------
    |
    | This value defines which model attribute should be considered as your
    | application's "username" field. Typically, this might be the email
    | address of the users but you are free to change this value here.
    |
    | Out of the box, Fortify expects forgot password and reset password
    | requests to have a field named 'email'. If the application uses
    | another name for the field you may define it below as needed.
    |
    */

    'username' => 'email',

    'email' => 'email',

    /*
    |--------------------------------------------------------------------------
    | Lowercase Usernames
    |--------------------------------------------------------------------------
    |
    | This value defines whether usernames should be lowercased before saving
    | them in the database, as some database system string fields are case
    | sensitive. You may disable this for your application if necessary.
    |
    */

    'lowercase_usernames' => true,

    /*
    |--------------------------------------------------------------------------
    | Home Path
    |--------------------------------------------------------------------------
    |
    | Here you may configure the path where users will get redirected during
    | authentication or password reset when the operations are successful
    | and the user is authenticated. You are free to change this value.
    |
    */

    // `/` rather than a fixed page: it resolves the user's landing-page preference
    // (SettingsController::home), so login, the 2FA challenge, password reset, and
    // RedirectIfAuthenticated all honour it.
    'home' => '/',

    /*
    |--------------------------------------------------------------------------
    | Fortify Routes Prefix / Subdomain
    |--------------------------------------------------------------------------
    |
    | Here you may specify which prefix Fortify will assign to all the routes
    | that it registers with the application. If necessary, you may change
    | subdomain under which all of the Fortify routes will be available.
    |
    */

    'prefix' => '',

    'domain' => null,

    /*
    |--------------------------------------------------------------------------
    | Fortify Routes Middleware
    |--------------------------------------------------------------------------
    |
    | Here you may specify which middleware Fortify will assign to the routes
    | that it registers with the application. If necessary, you may change
    | these middleware but typically this provided default is preferred.
    |
    */

    // 'throttle:fortify' is added here rather than per route because this key is
    // the middleware for Fortify's entire route group, and the package's routes
    // file is the only other place those routes are declared — publishing it to
    // throttle two endpoints would mean owning a copy of it forever. The limiter
    // (AppServiceProvider's sibling, FortifyServiceProvider) is route-aware, so it
    // can still hold /forgot-password and /reset-password to a much tighter budget
    // than the rest. Login ends up covered by both this and 'throttle:login';
    // that is harmless, and the stricter of the two is the one that bites.
    'middleware' => ['web', 'throttle:fortify'],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | By default, Fortify will throttle logins to five requests per minute for
    | every email and IP address combination. However, if you would like to
    | specify a custom rate limiter to call then you may specify it here.
    |
    */

    'limiters' => [
        'login' => 'login',
        'two-factor' => 'two-factor',
        'passkeys' => '6,1',
    ],

    /*
    |--------------------------------------------------------------------------
    | Passkeys
    |--------------------------------------------------------------------------
    |
    | Since 1.37 Fortify owns the ceremony routes and writes every `passkeys.*`
    | value itself while it registers, from this block, so a config/passkeys.php
    | would be overwritten without a word. There is none. Leaving a key out here
    | is no safer: Fortify's own defaults derive the first two from APP_URL.
    |
    */

    'passkeys' => [
        // The domain every passkey is bound to. Set EXPLICITLY, never derived
        // from APP_URL: moving it makes every registered passkey unusable and
        // forces every user to re-enroll. Pin it to the apex of your domain
        // (example.com) on purpose — an origin may claim any registrable parent,
        // so a future instance at app2.example.com inherits working passkeys. A
        // test environment should use a different registrable domain entirely, so
        // the two can never overlap.
        'relying_party_id' => env('WEBAUTHN_ID') ?: parse_url(config('app.url'), PHP_URL_HOST),

        // The origins a ceremony may come from, comma-separated in
        // WEBAUTHN_ORIGINS for when the domain above differs from APP_URL.
        'allowed_origins' => array_filter(
            explode(',', (string) env('WEBAUTHN_ORIGINS')) ?: []
        ) ?: [config('app.url')],

        // ALWAYS SET THIS EXPLICITLY in a deployed environment. The user handle
        // is an HMAC over the user's table and key with this secret, so left at
        // the APP_KEY fallback, rotating APP_KEY silently changes every handle
        // and breaks every registered passkey. Keeping them independent means an
        // APP_KEY rotation costs sessions and 2FA secrets, not credentials.
        //
        // It is a second unrecoverable secret: escrow it beside APP_KEY (see the
        // hosting operator's runbook), and never share one between environments.
        'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', config('app.key')),

        'timeout' => 60000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Register View Routes
    |--------------------------------------------------------------------------
    |
    | Here you may specify if the routes returning views should be disabled as
    | you may not need them when building your own application. This may be
    | especially true if you're writing a custom single-page application.
    |
    */

    'views' => true,

    /*
    |--------------------------------------------------------------------------
    | Features
    |--------------------------------------------------------------------------
    |
    | Some of the Fortify features are optional. You may disable the features
    | by removing them from this array. You're free to only remove some of
    | these features or you can even remove all of these if you need to.
    |
    */

    'features' => [
        // Registration stays off: accounts are created through invitations only.
        // Email verification stays off: invite links and Google sign-in both
        // prove inbox control, and email_verified_at is set at account creation.
        Features::resetPasswords(),
        Features::updatePasswords(),
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
        // confirmPassword is what guards adding and removing a passkey. It puts
        // `password.confirm` on those routes, which bootstrap/app.php rebinds to
        // RequiresRecentAuthentication: a Google- or passkey-only account has no
        // password to confirm, and would otherwise never add one.
        Features::passkeys([
            'confirmPassword' => true,
        ]),
    ],

];
