<?php

namespace App\Providers;

use App\Actions\DeletePasskeyWithLockoutGuard;
use App\Bills\BillMatcher;
use App\Contracts\AccountAccess;
use App\Events\EmailChanged;
use App\Events\EmailChangeRequested;
use App\Events\SignedOutElsewhere;
use App\Exceptions\CodedHttpException;
use App\Guidance\GuidanceRegistry;
use App\Help\HelpParser;
use App\Help\HelpRegistry;
use App\Http\Controllers\Auth\OAuthAuthorizationController;
use App\Listeners\AlertOnAuthAnomaly;
use App\Listeners\AlertOnHoneyAccount;
use App\Listeners\CountAuthEvent;
use App\Listeners\LogAuthEvent;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Models\EnactmentItem;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Services\GuidanceEvaluator;
use App\Services\Passport\AccessTokenRepository;
use App\Services\Passport\RefreshTokenRepository;
use App\Services\PromptInbox;
use App\Support\CspAllowances;
use App\Support\CspNonce;
use App\Support\OpenAccess;
use App\Support\PasswordPolicy;
use App\Support\PlanningMenu;
use App\Support\RowQuota;
use Carbon\CarbonInterval;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passport\Bridge\AccessTokenRepository as BridgeAccessTokenRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository as BridgeRefreshTokenRepository;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The account-access seam (docs/access-rules.md). singletonIf, so an
        // operator's package that binds its own answer wins whichever provider
        // registers first; an install with no package gets full access for all.
        $this->app->singletonIf(AccountAccess::class, OpenAccess::class);

        // The package's delete action has no lockout rule, and its controller
        // resolves it from the container — so binding ours is what keeps the
        // single DELETE endpoint from removing an account's last way in.
        $this->app->bind(DeletePasskey::class, DeletePasskeyWithLockoutGuard::class);

        // The client API's gate, half one: with it off, Passport's /oauth routes
        // are never registered. Not a 404 middleware like /api/v1's, because the
        // package's controllers are built *before* any middleware runs, and
        // building them loads the signing key — an install that never asked for
        // the API would 500 on /oauth/token for want of a key it was never told
        // to make. Read here, in register(), because the package registers its
        // routes in boot(). See docs/api-rules.md. The MCP server signs in through
        // the same /oauth, so either switch registers it: a self-hoster may want an
        // assistant without the phone app (EnsureMcpEnabled).
        if (! config('finuoso.api.enabled') && ! config('finuoso.mcp.enabled')) {
            Passport::ignoreRoutes();
        }

        // On by default upstream, and nothing here uses it: it is for a device
        // with no browser (a TV), its table is not migrated, and every grant left
        // on is an endpoint to defend. The authorization-code grant is the only
        // way in; see docs/api-rules.md.
        Passport::$deviceCodeGrantEnabled = false;

        // Consent on every sign-in: the subclass says why. Passport registers its
        // routes by the parent's class name, so binding over it is the only way
        // in — and the parent's StatefulGuard comes from a contextual binding
        // keyed on the parent, which does not reach a subclass by itself.
        $this->app->bind(AuthorizationController::class, OAuthAuthorizationController::class);
        $this->app->when(OAuthAuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard')));

        // A refresh whose answer was lost can be asked for again (the lost-answer
        // rule in docs/api-rules.md). Passport's provider makes both by class name.
        $this->app->bind(BridgeRefreshTokenRepository::class, RefreshTokenRepository::class);
        $this->app->bind(BridgeAccessTokenRepository::class, AccessTokenRepository::class);

        // Scoped, not a singleton: the queue worker is one long process, and a
        // tally carried from one job into the next would be a stale count.
        $this->app->scoped(RowQuota::class);
        // Remembers each owner's bills for one request or job.
        $this->app->scoped(BillMatcher::class);

        // Scoped, not singleton: one nonce for the whole of *this* request, and a
        // fresh one on the next. A nonce reused across requests admits nothing a
        // static allowlist would not, so it is no nonce at all.
        $this->app->scoped(CspNonce::class);
        // Scoped for the same reason: one page's widening must never outlive it.
        $this->app->scoped(CspAllowances::class);

        // A singleton so the per-request memo is actually shared. On the dashboard
        // the banner and the Next Steps widget both ask for the same list on the
        // same page load, and without this they would be handed two instances and
        // every rule would run twice.
        $this->app->singleton(GuidanceEvaluator::class);

        // Singleton so the corpus is parsed once per request rather than once
        // per injection: a page can carry several <x-help-link>s and the index
        // renders every topic. The path is bound here rather than defaulted in
        // the constructor so a test can point the registry at a fixture
        // directory without touching the real corpus.
        $this->app->singleton(
            HelpRegistry::class,
            fn ($app) => new HelpRegistry($app->make(HelpParser::class), resource_path('help')),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // Hand Vite the same nonce the policy header names, so the tags @vite
        // renders carry it too. App\Support\CspNonce explains why the value is
        // owned there rather than read back off Vite.
        Vite::useCspNonce(app(CspNonce::class)->value());

        // Every hand-written <script> in resources/views wears this. It emits the
        // whole attribute rather than the bare value so there is no way to write
        // the quotes wrongly, and no second thing to remember; CspTest fails if a
        // script tag is ever added without it.
        Blade::directive(
            'cspNonce',
            fn () => "<?php echo 'nonce=\"'.app(\App\Support\CspNonce::class)->value().'\"'; ?>"
        );

        // PasswordPolicy::MIN_LENGTH everywhere (the console command, the test
        // runner and every new-password form's hint read the same constant),
        // with a breach check on top. `uncompromised()` calls out to the
        // HaveIBeenPwned range API, so it stays off under the test runner —
        // fixtures like 'password' are exercising unrelated behavior and must
        // not depend on the network or fail a breach check. The forms' hint
        // names the breach check regardless: it is off for tests only.
        Password::defaults(fn () => app()->runningUnitTests()
            ? Password::min(PasswordPolicy::MIN_LENGTH)
            : Password::min(PasswordPolicy::MIN_LENGTH)->uncompromised());

        Gate::define('manage-invitations', fn (User $user) => $user->is_admin);

        // A separate gate over the same is_admin column rather than a reuse of
        // the one above: the name is the documentation, and "manage
        // invitations" does not mean "read how the platform is doing". It also
        // leaves room for the two to diverge without a rename. What it must
        // never become is a key to another user's data — the status page shows
        // aggregates only, which the hosting operator's hardening checklist states as a property of this
        // application rather than as an implementation detail.
        Gate::define('view-system-status', fn (User $user) => $user->is_admin);

        // The third gate over the same column, and the one that *departs* from
        // the property the comment above states. Until this existed, no admin
        // surface read another user's row at all: /settings/status is counts,
        // sums and maxes, and docs/status-reporting.md says so in as many words.
        //
        // An operator lever over an account cannot be built without naming the
        // account, so the departure is real and is bounded rather than denied.
        // App\Support\AdminUserRow is where the bound is written down — identity
        // and account state, and nothing from the 28 domain tables, not even a
        // count of them. AdminSurfaceTest holds it. Read that class before adding
        // a column here.
        Gate::define('manage-users', fn (User $user) => $user->is_admin);

        // The navbar lists the user's accounts, so every authenticated page
        // needs them; a composer keeps that query out of each controller.
        // Account::inMenu() is already empty when the ledger is turned off.
        // openFollowUpsCount rides along here too, for the highlighted
        // Follow-ups nav item — a plain count for display, never read by any
        // calculator, so it doesn't touch the enactment doctrine's "nothing
        // computes from a tick" rule.
        View::composer('partials.nav', function ($view) {
            $user = auth()->check() ? auth()->user() : null;

            $view->with([
                'menuAccounts' => $user ? Account::inMenu()->get() : collect(),
                'openFollowUpsCount' => $user ? EnactmentItem::forUser()->open()->count() : 0,
                // The Financial Planning menu, in this user's order, with the
                // optional tools they have turned on. docs/module-rules.md.
                'planningMenu' => app(PlanningMenu::class)->for($user),
                'offersModules' => app(ModuleRegistry::class)->offered() !== [],
            ]);
        });

        // The guidance banner, gated here rather than inside the component.
        //
        // The gate has to come *before* the evaluator, not after: it is the layout
        // that includes the banner, so every authenticated page would otherwise
        // run all five rules and their queries to decide, nearly always, to render
        // nothing. Asking route-shaped questions first keeps the whole framework
        // off every page but one.
        //
        // That one is the user's chosen landing page (UserSetting::landingRoute(),
        // which already falls back to the dashboard for a stored page they have
        // since turned off) — the page they see on the way in, and the only place
        // guidance can be counted on to be read. The dashboard widget is the other
        // half, for users who go looking.
        //
        // On the dashboard specifically, the Next Steps widget already says the
        // same thing one scroll below when it's on the user's layout, so the
        // banner defers to it there. Off the dashboard, or once a user has
        // removed the widget, the banner is back to being the only surface.
        // The debt advisor's shared header carries debt-balances-stale on every
        // tab, because the banner above only reaches a reader on their landing
        // page and the Overview is where somebody who never looks at the Debts
        // list actually reads a payoff date built on these figures. A composer
        // so the three tabs need no controller change. The offer analyzer draws
        // this header too and opts out with `carryStaleNudge => false`: it is a
        // tool scoped to one offer, not where balances are read, and a cold
        // snapshot evaluates the whole registry, which would land inside the
        // query budget TransferAnalyzerTest pins for its sweep.
        View::composer('debts.partials._header', function ($view) {
            $user = auth()->user();
            $carry = $user !== null && ($view->getData()['carryStaleNudge'] ?? true);

            $view->with('staleNudge', $carry
                ? app(GuidanceEvaluator::class)->carried($user, 'debt-balances-stale')
                : null);
        });

        // The sign-in prompt (docs/prompt-rules.md). Gated by the flag the Login
        // listener sets and *pulled* here, so it is the first full page render
        // after a sign-in that may show one, and no other — a redirect or a JSON
        // answer never renders the layout and so never spends it. Nothing is
        // asked of the registry on any other page load.
        View::composer('components.sign-in-prompt', function ($view) {
            $delivery = null;

            if (PromptInbox::enabled() && auth()->check() && session()->pull(PromptInbox::SESSION_KEY)) {
                $delivery = app(PromptInbox::class)->deliver(auth()->user());
            }

            $view->with([
                'promptKey' => $delivery ? $delivery['prompt']->key() : null,
                'promptMessage' => $delivery['message'] ?? null,
            ]);
        });

        View::composer('components.guidance-banner', function ($view) {
            $user = auth()->user();
            $nudge = null;

            if ($user && request()->routeIs($landingRoute = $user->settings->landingRoute())) {
                $coveredByWidget = $landingRoute === 'dashboard'
                    && DashboardWidget::forUser()->where('type', 'next-steps')->exists();

                if (! $coveredByWidget) {
                    $nudge = app(GuidanceEvaluator::class)->for($user)->first();
                }
            }

            $view->with([
                'nudge' => $nudge,
                // Read off the rule, not the nudge: whether guidance can be waved
                // away is a property of the scenario, and the button's absence has
                // to agree with the 403 GuidanceController answers.
                'dismissible' => $nudge !== null
                    && app(GuidanceRegistry::class)->get($nudge->key)->dismissible(),
                // Also off the rule rather than the nudge, and for the same
                // reason: which feature a scenario is *about* does not change
                // between firings, so it belongs to the rule. Resolved against
                // the registry here so the banner needs no lookup of its own.
                // Never on the dashboard: help belongs to the detail pages a
                // dashboard links to, not to the summary (the Next Steps widget
                // carries none either).
                'helpKey' => $nudge !== null && ! request()->routeIs('dashboard')
                    ? app(GuidanceRegistry::class)->get($nudge->key)->helpKey()
                    : null,
            ]);
        });

        Event::listen([
            Login::class,
            Logout::class,
            Failed::class,
            Lockout::class,
            PasswordReset::class,
            SignedOutElsewhere::class,
            EmailChangeRequested::class,
            EmailChanged::class,
            TwoFactorAuthenticationConfirmed::class,
            TwoFactorAuthenticationDisabled::class,
            TwoFactorAuthenticationFailed::class,
            PasskeyRegistered::class,
            PasskeyDeleted::class,
            AccessTokenCreated::class,
        ], LogAuthEvent::class);

        // Explicit for the same reason, and a separate listener rather than
        // more work inside LogAuthEvent because the two are different jobs: the
        // log is the record — who, from where, kept 90 days, read by fail2ban —
        // and this is the metric, which is a count of nobody. Keeping them
        // apart is what lets auth_event_counts store no identity at all.
        Event::listen([
            Login::class,
            Failed::class,
            Lockout::class,
            PasswordReset::class,
            TwoFactorAuthenticationFailed::class,
            AccessTokenCreated::class,
        ], CountAuthEvent::class);

        // Same explicit wiring, and for the same reason: it type-hints `object` so
        // it can take both events, which discovery cannot infer. LogAuthEvent
        // writes every one of these down; this one decides when a run of them is
        // worth mailing a person about.
        Event::listen([
            Failed::class,
            Lockout::class,
        ], AlertOnAuthAnomaly::class);

        // The honey-account tripwire. Explicit for the same `object` reason, and
        // it carries Login and PasswordResetLinkSent as well, since a touch by any
        // route means the address was read out of the users table.
        Event::listen([
            Failed::class,
            Lockout::class,
            Login::class,
            PasswordResetLinkSent::class,
        ], AlertOnHoneyAccount::class);

        // Neither VerifyDatabaseHealth (DiagnosingHealth) nor AlertOnFailedJob
        // (JobFailed) is registered here: both type-hint their event in handle(),
        // so Laravel's listener discovery already finds them in app/Listeners, and
        // an explicit listen() as well registers them twice. That cost /up a second
        // redundant database connection on every healthcheck, and would have sent
        // two alert emails for one failed job. LogAuthEvent above still needs the
        // explicit wiring: it type-hints `object` and fans ten event classes into
        // one handler, which discovery cannot infer. CountAuthEvent above is the
        // third in that family and is listed here for the same reason — not an
        // oversight, and not a candidate for discovery.

        // Backstop for every web route, layered under the much stricter limits
        // that already guard the endpoints worth brute-forcing (Fortify's 5/min
        // login limiter, throttle:10,1 on the invite group). Keyed by user id
        // when signed in rather than by IP: the autosaving money grids fire one
        // request per debounced cell, and a household behind one NAT address
        // must not share a bucket while typing into them.
        RateLimiter::for('web', fn (Request $request) => Limit::perMinute(300)
            ->by($request->user()?->id ?: $request->ip()));

        // The two pages that are expensive to *draw*: the debt Overview sweeps
        // the whole payment axis on every load (once per plan when
        // debt.axis_plans is on), the retirement Overview composes the affine
        // basis, and the offer analyzer runs the same sweep on a post. One
        // shared limiter rather than three, because the three have the same
        // shape of cost and one number is one paragraph to keep true.
        //
        // A ceiling on a script, not on a reader — nobody loads a page twenty
        // times a minute — which is why it is a per-minute limit and not the
        // cooldown the simulation below gets. A cooldown here would break the
        // back button and break changing a setting and looking again.
        //
        // Deliberately not lowered when debt.axis_plans multiplies the sweep by
        // the plan count: reading a view preference inside a limiter is a
        // database read *before* the throttle, which spends part of what the
        // throttle saves. The real answer for that case is caching the sweep.
        RateLimiter::for('expensive-page', fn (Request $request) => Limit::perMinute(
            (int) config('finuoso.limits.expensive_page_per_minute')
        )->by($request->user()?->id ?: $request->ip()));

        // The Monte Carlo fan: one press is a thousand full-horizon walks. A
        // named limiter rather than RateLimiter::attempt() inside the
        // controller, because this answers a fetch and the framework's own 429
        // carries Retry-After.
        //
        // The response callback is not decoration. resources/js/api.js reads
        // `body.message` off any sub-500 response and retirement-simulation.js
        // prints it under the chart, so this sentence lands verbatim with no
        // front-end change; without it the reader gets "Too Many Requests",
        // which reads as the feature being broken rather than as being busy.
        RateLimiter::for('retirement-simulation', fn (Request $request) => Limit::perMinute(
            (int) config('finuoso.limits.simulation_per_minute')
        )->by($request->user()?->id ?: $request->ip())
            ->response(fn () => response()->json([
                'message' => 'That is as fast as this can be worked out — give it a moment and try again.',
            ], 429)));

        // The navbar's Feedback modal: every post queues a mail through the
        // operator's sending account. Five a minute bounded the rate but not
        // the total — 7,200 a day from one account, a sending quota and a
        // reputation spent by anyone with a sign-up. Twenty a day is more than
        // a person has to say.
        RateLimiter::for('feedback', fn (Request $request) => [
            Limit::perMinute(5)->by('feedback-min:'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(20)->by('feedback-day:'.($request->user()?->id ?: $request->ip())),
        ]);

        // Sync now on the Accounts page: a button whose answer costs a request
        // against the user's own provider quota. ConnectionsPanel::nextSync()
        // spaces successful syncs; this catches the presses it cannot see.
        //
        // One allowance for the page and the phone, but not one answer. An app
        // told 429 sends nothing at all until Retry-After, which here is up to an
        // hour, so the client API refuses the one act instead.
        RateLimiter::for('bank-sync-now', function (Request $request) {
            $limit = Limit::perHour((int) config('finuoso.bank_sync.sync_now_per_hour'))
                ->by($request->user()?->id ?: $request->ip());

            return $request->is('api/*')
                ? $limit->response(fn () => throw new CodedHttpException(422, 'sync_too_soon', 'You have synced several times in the last hour. Try again later.'))
                : $limit;
        });

        // Connect and Reconnect: every attempt is a request this server makes
        // to the provider, good token or not, and the web group's 300 a minute
        // is no bound on that. The paste modal posts as JSON and prints a
        // 4xx message in place; a widget's answer is an ordinary form post, so
        // it is sent back to the page with the same words.
        RateLimiter::for('bank-connect', fn (Request $request) => Limit::perHour(
            (int) config('finuoso.bank_sync.connect_per_hour')
        )->by($request->user()?->id ?: $request->ip())
            ->response(function (Request $request) {
                $message = 'Too many connection attempts. Wait a while before trying again.';

                return $request->expectsJson()
                    ? response()->json(['message' => $message], 429)
                    : redirect()->route('accounts.index')->withErrors(['bank' => $message]);
            }));

        // The health simulation: the same kind of button with the same
        // budget, kept under its own name so pressing one never spends the
        // other's minute. Its answer is cached per comparison, so a repeat
        // press is free; the limit is for a caller that is not repeating.
        RateLimiter::for('health-simulation', fn (Request $request) => Limit::perMinute(
            (int) config('finuoso.limits.simulation_per_minute')
        )->by($request->user()?->id ?: $request->ip())
            ->response(fn () => response()->json([
                'message' => 'That is as fast as this can be worked out — give it a moment and try again.',
            ], 429)));

        // The client API's backstop, keyed by the **access token** rather than
        // the user: a phone and a later MCP connection on the same account are
        // separate callers, and an agent retrying in a loop must spend its own
        // allowance, not the phone's. Any request reaching it has passed
        // auth:api, so a token is always there; the IP is the type's fallback.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(
            (int) config('finuoso.api.requests_per_minute')
        )->by('token:'.($request->user()?->token()?->oauth_access_token_id ?: $request->ip())));

        // MCP's dynamic client registration is anonymous — an assistant
        // registers before anyone signs in — so it is the one OAuth write keyed
        // by IP, and nothing else in the request is the caller's to vouch for.
        // A hosted assistant registers server-side for every one of its users
        // from its vendor's few shared addresses, so this is sized for that,
        // not for a script: what bounds a script is the ceiling on unclaimed
        // clients (ClientRegistrationController) and the hourly prune.
        RateLimiter::for('mcp-register', fn (Request $request) => Limit::perHour(
            (int) config('finuoso.mcp.registrations_per_hour')
        )->by($request->ip()));

        // `/oauth/token`: every sign-in's code exchange and every hourly refresh,
        // with nobody signed in. Passport gives the route the bare `throttle`,
        // 60 a minute per address, which adds up every user behind one address —
        // a hosted assistant's shared egress, a carrier's CGNAT — so one runaway
        // connection refused all its neighbours and an edge jail counting 429s
        // could then ban the address. Guessing is not what this guards: a code
        // is PKCE-bound and both it and a refresh token are long and random.
        // It bounds cost (a signature and database writes per request) and
        // keeps one caller's loop its own.
        //
        // Keyed by client *and* address, not client alone: a self-registered
        // assistant is its own client per connection, but the phone app is one
        // client for every phone, and keyed by client alone one phone in a
        // loop would refuse every phone on the instance. The address backstop
        // is for a flood that varies the client_id it sends. client_id is in
        // the body for a public client; the Basic user is the confidential
        // spelling, accepted so the key never depends on which a client uses.
        // Anything but a string (`client_id[]=…`) keys as no client, which only
        // the address backstop then limits; casting an array would throw.
        RateLimiter::for('oauth-token', fn (Request $request) => [
            Limit::perMinute((int) config('finuoso.api.token_requests_per_minute'))
                ->by('client:'.(is_string($id = $request->input('client_id')) ? $id : (string) $request->getUser()).'|'.$request->ip()),
            Limit::perMinute((int) config('finuoso.api.token_requests_per_ip_per_minute'))
                ->by('ip:'.$request->ip()),
        ]);
        $this->throttlePassportTokenRoute();

        // Point an MCP client's 401 at this app's own protected-resource
        // document, not laravel/mcp's, which would advertise only its `mcp:use`
        // scope (App\Http\Controllers\Mcp\OAuthMetadataController says why).
        AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(
            fn () => url('/.well-known/oauth-protected-resource/mcp')
        );

        $this->configurePassport();
    }

    /**
     * Swap the bare `throttle` Passport puts on `/oauth/token` for the
     * `oauth-token` limiter above (its comment says why).
     *
     * Passport has no hook for one route's middleware — `passport.middleware`
     * is added to the whole group — and the global alias must not be rebound.
     * `withoutMiddleware('throttle')` looks like the answer and is not: the
     * router excludes by class, so it would strip the named throttle added
     * beside it and leave the route with none. So the action's middleware is
     * replaced outright. Passport registers its routes in its own boot(), and
     * package providers boot before this one, so the route exists here; it is
     * absent when both doors are off (ignoreRoutes) and when the routes are
     * cached — and the cache, built after boot, already holds the swap.
     * OAuthTokenLimitTest pins the route's middleware, so a Passport upgrade
     * that renames it fails there rather than falling back to the bare limit.
     */
    private function throttlePassportTokenRoute(): void
    {
        $route = Route::getRoutes()->getByName('passport.token');

        $route?->setAction(['middleware' => ['throttle:oauth-token']] + $route->getAction());
    }

    /**
     * Passport's settings that are not routes (register() has those). Scopes and
     * lifetimes come from config/finuoso.php's `api` block; docs/api-rules.md
     * has the reasoning for each.
     */
    private function configurePassport(): void
    {
        Passport::tokensCan(config('finuoso.api.scopes'));
        Passport::tokensExpireIn(CarbonInterval::minutes((int) config('finuoso.api.access_token_minutes')));
        Passport::refreshTokensExpireIn(CarbonInterval::days((int) config('finuoso.api.refresh_token_days')));

        // The consent screen widens its own form-action to the client's
        // registered redirects, or the Allow button's redirect back to the app
        // would be blocked by the browser without a word (CspAllowances::
        // allowFormRedirects says why). Only this page, only those URIs.
        Passport::authorizationView(function (array $parameters) {
            app(CspAllowances::class)->allowFormRedirects($parameters['client']->redirect_uris);

            return response()->view('auth.oauth-authorize', $parameters);
        });
    }
}
