<?php

use App\Http\Middleware\EnsureAccountAccess;
use App\Http\Middleware\EnsureAccountsEnabled;
use App\Http\Middleware\EnsureApiEnabled;
use App\Http\Middleware\EnsureMcpEnabled;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\EnsureSupportedAppVersion;
use App\Http\Middleware\EnsureTokenAudience;
use App\Http\Middleware\RecordThrottleStrikes;
use App\Http\Middleware\RedirectAsJson;
use App\Http\Middleware\RequiresRecentAuthentication;
use App\Http\Middleware\SecurityHeaders;
use App\Listeners\AlertOnError;
use App\Support\ApiErrorEnvelope;
use App\Support\ProxyTrust;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Http\Middleware\CheckToken;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);

        // Global backstop against a scripted flood of ordinary pages, which the
        // per-endpoint limiters do not cover. The 'web' limiter is defined in
        // AppServiceProvider, where its key (user id, falling back to IP) is
        // explained. Appended to the group rather than globally so it never sits
        // in front of /up, which the nginx healthcheck and deploy gate poll.
        // Before the throttle, so a suspended account is turned away rather than
        // spending an allowance. On the web group rather than the auth group
        // because that group is not the whole authenticated surface — the
        // passkey ceremony and Fortify's own routes sit outside it, and the
        // passkey path has no other coverage at all. The class docblock has the
        // full reasoning; do not move this without reading it.
        $middleware->web(append: [EnsureNotSuspended::class]);

        // The read-only rule (docs/access-rules.md): right after suspension, and
        // on the web group for the same reason, so Fortify's and the passkey
        // routes are covered. A read never asks; only a write from an account
        // AccountAccess holds to read-only is refused.
        $middleware->web(append: [EnsureAccountAccess::class]);

        // The throttle-strike rule: wraps the backstop below and every
        // route-level limiter, so each 429 a signed-in user draws is counted
        // against the account. See the class.
        //
        // Its place in this list is not enough on its own, and that is the trap:
        // ThrottleRequests is on the framework's middleware *priority* list,
        // which sorts it after `auth` — past anything that is not also on the
        // list. Appended here alone, this ran before the throttle had answered
        // and never saw a single 429. Registering it immediately ahead of
        // ThrottleRequests in the priority list is what keeps it wrapped around
        // every limiter, wherever sorting moves them.
        $middleware->web(append: [RecordThrottleStrikes::class]);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: RecordThrottleStrikes::class);

        $middleware->web(append: [ThrottleRequests::class.':web']);

        // Turns a redirect into {redirect: url} for a modal form's fetch (see the
        // modal form rule). Appended, so it is the innermost wrapper and rewrites
        // the response inside StartSession, leaving the flashed status intact for
        // the navigation the browser then makes.
        $middleware->web(append: [RedirectAsJson::class]);

        // The client API (docs/api-rules.md). The same protections the web
        // group carries, re-stated rather than inherited, because a new route
        // group gets none of them for free: the gate, then a bearer token, then
        // suspension *after* authentication (unlike the web group, nothing here
        // resolves a user lazily, so before auth:api it would always see a
        // guest), then the strike recorder wrapped round the per-token limiter
        // — the priority list already keeps those two in that order — and
        // bindings last, so a route-model lookup is scoped to a user who is
        // known and not suspended.
        // The app-version gate sits between the switch and the token, so an
        // outdated build is told to update rather than to sign in again.
        $middleware->group('api', [
            EnsureApiEnabled::class,
            EnsureSupportedAppVersion::class,
            'auth:api',
            EnsureTokenAudience::class.':api',
            EnsureNotSuspended::class,
            EnsureAccountAccess::class,
            RecordThrottleStrikes::class,
            ThrottleRequests::class.':api',
            SubstituteBindings::class,
        ]);

        // The MCP server (routes/ai.php), the `api` group's protections restated
        // for the same reason, behind its own switch. The audience check refuses
        // a token minted for the other door (App\Enums\ClientAudience). The
        // limiter is the API's, keyed by access token, so an assistant retrying
        // in a loop spends its own allowance rather than the phone's. No
        // bindings: tools take arguments, not route parameters.
        $middleware->group('mcp', [
            EnsureMcpEnabled::class,
            'auth:api',
            EnsureTokenAudience::class.':mcp',
            EnsureNotSuspended::class,
            RecordThrottleStrikes::class,
            ThrottleRequests::class.':api',
        ]);

        // The browser posts CSP violation reports with no CSRF token — it has
        // none to send — so behind the web group's forgery check every report
        // drew a 419, which the page-expired handler below turned into a 302,
        // and not one violation ever reached the log. Tests never saw it: the
        // check stands down under runningUnitTests(). The route is an
        // unauthenticated, throttled write that stores nothing it is handed
        // (see CspReportController), so a forged report costs a log line.
        // An email's unsubscribe POST is the same kind of caller: a mail client's
        // one-click button (RFC 8058) has no session to carry a token from, and
        // the link's signature is the proof (EmailUnsubscribeController).
        $middleware->preventRequestForgery(except: ['csp-report', 'email/unsubscribe/*']);

        $middleware->alias([
            'accounts-enabled' => EnsureAccountsEnabled::class,

            // `module:life-insurance` on an optional tool's route group: 404
            // unless the instance offers it and this user has turned it on.
            // docs/module-rules.md.
            'module' => EnsureModuleEnabled::class,

            // `scope:read:ledger` on an /api/v1 route: the token must carry every
            // scope named (403 otherwise). docs/api-rules.md.
            'scope' => CheckToken::class,

            // Fortify puts `password.confirm` on its two-factor routes whenever
            // the feature's confirmPassword option is set (config/fortify.php),
            // and the option is all-or-nothing — there is no per-route hook. A
            // Google- or passkey-only account has a null password and can never
            // satisfy that form, so enforcing admin 2FA on top of stock Fortify
            // would lock such an account out of the admin surface permanently:
            // sent to enroll, at a card whose buttons it cannot use.
            //
            // Fortify guards adding and removing a passkey with the same alias,
            // and the same account would be locked out there too. The class tells
            // the two apart by route. It is safe to rebind globally: nothing else
            // in this app uses `password.confirm`, and Fortify's own
            // /user/confirm-password route carries `auth` only.
            'password.confirm' => RequiresRecentAuthentication::class.':two-factor',
        ]);

        // Behind a reverse proxy, trust its forwarding headers: "*" for this
        // stack's own nginx, which has already decided the client address, or
        // a comma list of proxies it cannot vouch for. Which headers each means
        // is App\Support\ProxyTrust's, including why X-Forwarded-For is not one
        // of them under "*". Left unset in local dev: nothing to trust.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: ProxyTrust::at($proxies), headers: ProxyTrust::headers($proxies));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The app's AJAX endpoints live on web routes, so honor the Accept
        // header rather than only an api/* path prefix. /mcp is the other door
        // with no pages behind it: a client that sent `Accept: */*` was
        // redirected to /login, where the MCP spec wants a 401 whose
        // WWW-Authenticate header says where to sign in (docs/mcp-rules.md).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->expectsJson() || $request->is('api/*', 'mcp'),
        );

        // A form's CSRF token is a snapshot of the session that rendered it, and
        // that session expires on its own idle timeout (SESSION_LIFETIME). A login
        // page left open past it therefore posts a token nothing matches, and the
        // stock 419 page is a dead end: no link back, and everything typed is gone.
        // Turn it into a redirect that says what happened and keeps the input.
        //
        // Idle timeout is only the commonest cause. A back-navigation out of the
        // bfcache, a second tab that signed in and regenerated the session, cleared
        // cookies and a restored browser session all arrive here the same way,
        // which is why this sits on the exception rather than on the login route.
        //
        // Worth knowing how rarely it fires in production: Laravel 13's
        // PreventRequestForgery clears a request on `Sec-Fetch-Site: same-origin`
        // *before* it compares tokens, and browsers send that header for every
        // potentially-trustworthy origin. Over HTTPS a stale token is therefore
        // never even consulted. What reaches here is plain-http dev by hostname
        // (no Fetch Metadata headers at all — which is where this was found),
        // anything genuinely cross-origin, and non-browser clients.
        //
        // Type-hinted on the *HttpException*, not on TokenMismatchException, which
        // is the trap here: Handler::render() calls prepareException() before it
        // consults any render callback, and that match arm has already rewritten
        // a token mismatch into `new HttpException(419, ...)`. A callback hinted
        // on the original class is never reached, and silently — the stock 419
        // page still renders, exactly as if nothing had been registered.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }

            // The AJAX callers want the status, not a redirect: apiFetch already
            // reads a 419 as "this page is stale, go sign in" (resources/js/api.js).
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            // A *signed-in* user reaching here still has a session — their token
            // went stale rather than their session dying — so the page they posted
            // from is still theirs to go back to. A guest has nothing to go back
            // to: the session holding that form's token is the one that expired,
            // and it took `url.intended` with it.
            //
            // `url()->previous()` falls back to the *Referer header* when the
            // session holds no previous URL, and this handler's own traffic is
            // exactly the cross-origin posts where that header is attacker-chosen
            // — so taking it unchecked turns an expired page into an open
            // redirect. Host-check it and fall back to the app's own landing page.
            $back = url()->previous();
            $host = parse_url($back, PHP_URL_HOST);

            if ($host !== null && $host !== $request->getHost()) {
                $back = route('home');
            }

            return $request->user()
                ? redirect()->to($back)
                    ->withInput($request->except(['password', 'password_confirmation', '_token']))
                    ->with('page_expired', 'This page had been open too long, so nothing was saved. Please try again.')
                : redirect()->route('login')
                    ->withInput($request->except(['password', 'password_confirmation', '_token']))
                    ->with('page_expired', 'This page had been open too long and expired before you submitted it. Please sign in again.');
        });

        // A 405 never happens in normal use — every form the app draws names a
        // route that takes its method — so one is a bug in a page (a form that
        // lost its spoofed _method) or a hand-built request. Unlike the 419 it
        // is not turned into a redirect, which would hide exactly that; the
        // reader gets errors/4xx.blade.php, and the log gets a line, since
        // HttpExceptions are never reported and it would otherwise leave no
        // trace at all. Returning null lets the normal rendering carry on.
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            Log::warning('Method not allowed', [
                'method' => $request->method(),
                'path' => '/'.ltrim($request->path(), '/'),
                'user_id' => $request->user()?->id,
                'referer_path' => parse_url((string) $request->headers->get('referer'), PHP_URL_PATH),
            ]);

            return null;
        });

        // Mail the operator when a page breaks (ALERT_EMAIL). A report callback,
        // so it sees only what the handler reports, and returns nothing, so the
        // handler still logs it. App\Listeners\AlertOnError says why it never throws.
        $exceptions->report(function (Throwable $e): void {
            app(AlertOnError::class)->report($e);
        });

        // The client API's error envelope: every /api/v1 error carries a stable
        // `code` beside the framework's own `message` (and `errors` on a 422).
        // On the finished response, so the framework still decides the status
        // and headers. See App\Support\ApiErrorEnvelope and docs/api-rules.md.
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => ApiErrorEnvelope::applies($request, $response)
            ? ApiErrorEnvelope::label($response, $e)
            : $response);
    })->create();
