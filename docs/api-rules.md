# Client API rules

How an app other than the browser signs in to Finuoso and what it may ask for once it has — built
2026-10-26 for the mobile app (hosted-only, proprietary, a separate private repo), with the MCP
server ROADMAP plans as the known second client. Two halves: **`/oauth`**, Passport's OAuth 2
server (authorization code + PKCE), and **`/api/v1`**, the endpoints a token reaches. Everything is
off until `FINUOSO_API_ENABLED=true`. Connections are listed and disconnected on Settings →
Security's **Connected apps and devices** card, and an app is registered with
`php artisan finuoso:api-client`.

Code: `routes/api.php`, `app/Http/Controllers/Api/`, `app/Http/Resources/`,
`App\Services\ConnectedApps`, `App\Http\Controllers\Auth\OAuthAuthorizationController`,
`resources/views/auth/oauth-authorize.blade.php`, the `api` block of `config/finuoso.php`, the `api`
middleware group in `bootstrap/app.php`, the `oauth_*` tables, `App\Support\ApiErrorEnvelope`,
`App\Exceptions\CodedHttpException`, `App\Http\Middleware\EnsureSupportedAppVersion`. Tests:
`ApiAuthTest`, `ApiTest`, `ApiGateTest`, `ApiContractTest`, `ConnectedAppsTest`,
`OAuthTokenLimitTest`, `OAuthPurgeTest`. The published
contract — an OpenAPI description and generated example responses — is `docs/api/`. Read this
before changing any of it.

- **Passport, not Sanctum — decided 2026-10-26, with MCP in view.** The phone's sign-in is OAuth's
  authorization-code + PKCE flow whatever it is called: the app opens a page in the system browser
  (ASWebAuthenticationSession, Custom Tabs), the user signs in there, and a one-time code comes
  back to the app to be exchanged with a verifier only it holds. That is RFC 8252's flow for native
  apps, and it is also exactly what an MCP connector from claude.ai and the like needs — plus
  discovery metadata and dynamic client registration, which `laravel/mcp` provides only *through
  Passport* (`Mcp::oauthRoutes()`). The first plan was Sanctum plus a hand-built
  `mobile_auth_codes` handshake. Rejected because MCP would then add Passport beside it — two
  token tables, two consent screens, two revoke paths — or offer only pasted personal tokens,
  which most hosted LLM clients cannot use. Passport also puts the security-sensitive half in an
  audited library (league/oauth2-server) rather than in our own code, and gives the phone
  short-lived access tokens over a rotating refresh token rather than one long-lived secret.
  What it costs: a signing key pair (next rule), four tables with no foreign keys (the revocation
  rule), and routes the package registers itself (the gate rule). **Pinned to `^13.7`**: 13.8 and
  later require phpseclib 4, and `laravel/socialite` still requires ^3.

- **Signing keys.** Passport signs every access token with an RSA private key and checks it with
  the public half. Whoever holds the private key can mint a token for any user with any scope, so
  it is a credential like `APP_KEY`: only in the host's `.env`, one pair per environment, never
  baked into the image, escrowed with the `.env`. Generate a pair anywhere with openssl:

  ```
  openssl genrsa -out oauth-private.key 4096
  openssl rsa -in oauth-private.key -pubout -out oauth-public.key
  awk 'NF {printf "%s\\n", $0}' oauth-private.key   # → PASSPORT_PRIVATE_KEY="…"
  awk 'NF {printf "%s\\n", $0}' oauth-public.key    # → PASSPORT_PUBLIC_KEY="…"
  ```

  then delete the two files. In dev, `php artisan passport:keys` writes them to
  `storage/oauth-*.key` (gitignored) instead. The test suite generates a pair per process
  (`TestCase`). **Rotating the pair ends every connection at once**, by design. Separately,
  Passport encrypts its auth codes and refresh tokens with `APP_KEY` — the *current* key only, never
  `APP_PREVIOUS_KEYS` — so an `APP_KEY` rotation also signs every app out, and `finuoso:rotate-key`
  has nothing to rescue there. Both are recorded in the hosting operator's hardening checklist.

- **Gate rule.** `finuoso.api.enabled` is two mechanisms, deliberately. **`/oauth` is never
  registered** while it is off (`Passport::ignoreRoutes()` in `AppServiceProvider::register()`),
  because Passport's controllers are constructed before any middleware runs and constructing them
  loads the signing key — a 404 middleware would leave an install that never asked for the API
  answering 500 on `/oauth/token` for want of a key it was never told to make. **`/api/v1` is
  registered and 404s** through `EnsureApiEnabled`, first in its group, so the switch can be read
  at request time and a caller learns nothing, not even that a bearer token would be read.
  Production warms the route cache at container start, after `config:cache`, so the env var
  decides both. `ApiGateTest` rebuilds the application with it off; it must put
  `Passport::$registersRoutes` back, or every later test runs without `/oauth`. The device-code
  grant is switched off in the same place (`Passport::$deviceCodeGrantEnabled = false`) — on by
  default upstream, unused here, its table not migrated — and the password and implicit grants are
  off by Passport's own default. An MCP server will take a gate of its own (`mcp.enabled`), so a
  self-hoster can turn on the phone app without opening the account to an LLM.

- **Consent rule.** The authorize screen is shown on **every** sign-in. Upstream skips it when the
  user already holds a live token for the same client and scopes, which is safe for a web client
  whose https redirect only it can receive and a hole for ours: the app comes back through a
  custom scheme (`finuoso://`) that any app on the phone may register. A look-alike app can start
  the flow under our client id with its own PKCE pair — PKCE cannot help, the look-alike made the
  challenge — and with the screen skipped it would leave with a token unseen.
  `OAuthAuthorizationController` overrides `hasGrantedScopes()` to say no, and is bound over the
  parent because Passport registers its routes by the parent's class name; the parent's
  `StatefulGuard` comes from a contextual binding keyed on the parent, so the subclass needs its
  own. The screen names the client and lists every scope in `config/finuoso.php`'s words — that list
  is the whole of what the user is agreeing to. What remains is a look-alike the user *approves*;
  a claimed https redirect (universal links / app links, `.well-known` files on the hosted
  instance's private overlay) closes that and is the planned move once the app ships. Consent runs
  on the `web` group behind `auth`, so every sign-in path — password, TOTP, passkeys, Google — and
  every web protection (suspension, throttles, `auth.log`) applies unchanged, which is the point of
  signing in through the browser rather than natively.

- **The consent page's `form-action`.** The Allow button posts to `/oauth/authorize` and the answer
  is a redirect to `finuoso://auth?code=…`. Browsers enforce CSP `form-action` on the redirect
  that answers a form post as well as on the post, so under the app-wide `form-action 'self'` the
  button posts, gets its redirect and goes nowhere — silently.
  `CspAllowances::allowFormRedirects()` admits the client's **registered** redirect URIs for that
  one response: an https origin, or a private-use scheme as `scheme:`, refusing anything that can
  load, run or embed content (`javascript:`, `data:`, `http:`, …). It is the only page that widens
  `form-action`. `finuoso:api-client` applies the same check when a client is registered, so a bad
  URI is refused when it is typed rather than on the first sign-in.

- **Scope rule.** `config('finuoso.api.scopes')` is the whole vocabulary — id ⇒ what the consent
  screen says it permits — and **every `/api/v1` route but `/me` names the scope it needs**
  (`scope:read:ledger`, the alias for Passport's `CheckToken`; a token lacking it gets a 403).
  `ApiTest` walks the registered routes and fails on one that names none, because a route without a
  scope is a route every token reaches. Scopes are narrow on purpose even though the mobile app
  asks for all of them: an MCP connection will start read-only, and a read scope is only worth
  something if no write hides behind it. `/me` names none because a client that cannot ask whose
  account it is holding cannot show anything at all. Six of the read scopes (`read:budget`,
  `read:goals`, `read:debts`, `read:retirement`, `read:insurance`, `read:giving`) are named by no
  `/api/v1` route yet: they are the planning areas an MCP connection is offered, one per area so
  a user can share the budget and withhold the debts, and they live here because the consent
  screen and Passport read one vocabulary (`docs/mcp-rules.md`, the tools rule).

- **The `api` group restates the web group's protections**, because a new group inherits none of
  them: `EnsureApiEnabled`, `auth:api`, `EnsureTokenAudience:api`, `EnsureNotSuspended`,
  `RecordThrottleStrikes`, `throttle:api`, `SubstituteBindings`. The audience check refuses a
  token whose client registered itself for the MCP server (the audience rule in
  `docs/mcp-rules.md`). Order matters in two places. Suspension comes **after**
  authentication — in the web group the session guard resolves a user lazily, here nothing does,
  so before `auth:api` it would always see a guest — and its session-less branch revokes **every**
  token of the account and answers 401. Bindings come last, so a route-model lookup
  (`BelongsToUser::resolveRouteBinding`) is scoped to a user who is known and not suspended. The
  ledger routes add `accounts-enabled` exactly as the web ledger does.

- **Per-token limiter.** `throttle:api` (`finuoso.api.requests_per_minute`, 120) is keyed by the
  **access token**, not the user: a phone and a later MCP connection on one account are separate
  callers, and an agent retrying in a loop must spend its own allowance rather than the phone's.
  Each refresh issues a new access token and so a fresh bucket; a refresh is itself a request to
  `/oauth/token`, which is limited too (next rule), so that buys a caller nothing. The strike recorder wraps it — the
  priority list already keeps the two in order — so a 429 here counts toward the throttle-strike
  rule like any other. An MCP connection's 429s do **not**: they go to the automated-client policy
  (`docs/mcp-rules.md`), which counts them against the connection and disconnects it instead of
  suspending its owner. Nothing changes for the phone, whose 429s are a person's.

- **The token endpoint is limited per client per address** (2026-12-05). `POST /oauth/token` is
  where every sign-in's code is exchanged and every hourly refresh is made, with nobody signed in.
  Passport registers it with the bare `throttle`, which here is the framework's 60 a minute keyed
  by address, and one address can carry many callers: a hosted assistant's whole user base from
  its vendor's shared egress (`docs/mcp-rules.md`), a carrier's phones behind one CGNAT address.
  Sixty a minute is thousands of hourly refreshes, so the cap itself was far off; the failure was
  the shared bucket, where one connection in a loop refused every neighbour, and then the edge
  jails, which count a 429 on `/oauth/` per address, could ban the address for all of them.
  The `oauth-token` limiter (`AppServiceProvider`) replaces it with two limits:
  - **per client per address**, `client_id|ip`, `FINUOSO_API_TOKEN_LIMIT` (60 a minute, the old
    figure on a narrower key). `client_id` is in the body for a public client; the Basic user is
    read too, and anything but a string keys as no client rather than throwing. **Not client
    alone**: a self-registered assistant is its own client per connection, but the phone app is
    one client for every phone, so keyed by client alone one phone in a loop would refuse every
    phone on the instance.
  - **per address**, `FINUOSO_API_TOKEN_IP_LIMIT` (600 a minute), a backstop for a flood that
    varies the `client_id` it sends.
  What it guards is **cost and isolation, not guessing**: a code is PKCE-bound and single-use,
  and both it and a refresh token are long, random and encrypted, so no rate is what keeps them
  safe. A request costs a decryption, database writes and a signature, and a loop should spend
  only its own allowance. The strike recorder does not wrap this route (there is no user to
  strike) and that is unchanged.

  **How the route is changed.** Passport has no hook for one route's middleware
  (`passport.middleware` is added to its whole group), and the global `throttle` alias is not
  ours to rebind. `withoutMiddleware('throttle')` looks right and is not: the router excludes by
  class, so it also strips the named throttle added beside it and leaves the route with no limit.
  So `AppServiceProvider::throttlePassportTokenRoute()` replaces the `passport.token` route's
  action middleware outright, in `boot()` — Passport registers its routes in its own `boot()`,
  and package providers boot first. The route is absent when both doors are off and when routes
  are cached, and the cache, built after boot, already holds the swap. `OAuthTokenLimitTest`
  pins the route's middleware, so a Passport upgrade that renames the route fails there rather
  than falling back to the bare limit, and drives one address serving seventy clients, one client
  hammering, the same client at two addresses and the backstop.

- **Revocation rule.** Passport's tables hang off nothing: no `user_id` has a foreign key, and a
  refresh token reaches its access token by a bare id. So nothing cascades from `users`, and
  `ConnectedApps` is the one place a user's oauth rows are revoked or deleted. Signing an account
  out everywhere is **three** halves — the session rows, `remember_token`, and every token — and
  `App\Services\SessionRevoker` is their one writer, so no caller can do two of the three.
  `UserAccountDeleter` purges the rows outright. Its callers are the operator's suspension, a
  password reset, a password change and the owner's **Sign out everywhere else** (the last two
  keep the session making the request, and re-issue that browser's remember-me cookie). That
  button was browsers-only until 2026-12, on the reasoning that it would otherwise sign the phone
  out every time a browser session was cleared; the 0.3.x security review reversed it, because
  every one of these is the move an owner makes after a compromise, and a stolen token survived
  all of them. Its confirm names each app it will disconnect, and the per-app Disconnect on the
  card above is still how one phone is signed out alone. Every revocation but a suspension is
  logged as `Signed out elsewhere` with its reason (the suspension rule in `docs/architecture.md`).
  Tokens are
  credentials, not records, so they are absent from `UserDataManifest` for the reason `sessions`
  is.

- **A connection is a live access-token row**, not a client: refreshing replaces the row (the old
  one is revoked), so a phone in daily use is one row that keeps being reissued, and two phones are
  two rows of one client. A row whose access token has expired still counts while its refresh token
  lives — that is a phone left in a drawer for an afternoon, and it must stay on the list it can be
  disconnected from. "Last checked in" is the row's issue time, near enough to last use without a
  write per request. `passport:purge` runs daily (scheduler, while the API or the MCP server is
  on) to drop revoked and long-expired rows, which otherwise grow by one per phone per hour. Its
  grace is the refresh lifetime plus a week, not Passport's one-week default: the row *is* the
  connection, so at the default an app left alone for eight days dropped off the card while its
  refresh token still worked, and could no longer be disconnected — nor reached by signing out
  everywhere, since `ConnectedApps` finds a refresh token through its access token's row. The
  `2026_12_06_000001` migration revoked the refresh tokens that default had already orphaned.

- **Logged and counted once per connection.** Passport fires `AccessTokenCreated` for a refresh as
  well as for a sign-in. `ConnectedApps::isNewConnection()` reads the grant type, and only an
  `authorization_code` exchange writes `App connected` to `auth.log` and counts
  `AuthEventKind::AppConnected` — otherwise the log gains a line per phone per hour and the status
  page counts hours.

- **Endpoints are shaped for the phone alone.** The MCP server will call services and explainers
  in-process (ROADMAP: tools wrap engines first, with only a capped transaction lookup over
  `LedgerFilter`), so nothing here is designed for it.
  Three rules hold the shape:
  - **Every field is listed by name** in `app/Http/Resources/` or the controller — never
    `parent::toArray()`, never a model passed through — so a column added next year cannot reach a
    phone by default. Money is `Money::plain()` strings, the app's plain JSON form; enums are
    snake-case names, not their integer backing values.
  - **Reuse the arithmetic, restate the contract.** `/glance` asks the net-worth and
    budget-tracking widgets for their figures and restates every one: a widget's `data()` is
    shaped for its Blade partial, and the savings-goals widget hands its partial whole models.
  - **One implementation per act.** Where the web app already answers JSON for the same write —
    a row's category, memo, cleared status; a nudge's dismiss/snooze — the API route points at
    that controller method, which authorizes through `CurrentUser` and so works under either
    guard. Plain-transaction validation is `App\Support\PlainTransactionInput`, shared by the
    ledger form and `POST /api/v1/accounts/{account}/transactions`. Splits and transfers stay web
    only. What the shared method *answers* is the one thing that differs by caller: on `api/*` it
    is the whole row as a `TransactionResource` (a nudge answer, wrapped in `data`), on the web
    the fragment the page repaints — `TransactionController::answer()` is the seam. A phone that
    gets the whole row back never has to merge a partial into its cache.

- **The review queue** (`GET /api/v1/accounts/{a}/transactions?review=1`) is bank-synced rows nobody
  has categorized — `Transaction::scopeNeedsCategory()`: source `sync`, no category, no splits,
  not a transfer leg. Synced rows arrive **cleared**, so "uncleared" would select none of them.
  It is `LedgerFilter`'s sixth field, `review`, since 2026-11-14: it was a parameter of this
  listing alone while the ledger page had no control for it (every field there must be drawn on
  both of the page's filter forms, which `LedgerTest` holds), and the page draws one now, so the
  phone's queue and the page's are one query. The spelling did not change. Listings are cursor-paginated, since a ledger grows at the top
  while it is being read.

- **The edge.** Both deployed environments answer the API's ordinary 401s (an expired access token,
  hourly) and 403s (a missing scope) through Caddy, whose `caddy-abuse` and `caddy-probe` jails
  count those statuses — `caddy-probe` bans for a day on three 403s, and on a carrier's CGNAT that
  is every phone behind the address. Both filters carry an `ignoreregex` for `/api/v1/` and
  `/oauth/` (a 429 there is still counted). Since the token-endpoint rule above, a 429 on
  `/oauth/token` is one client's rather than the address's, so a jail counting it per address
  bans the neighbours of the one caller the app already refused. The app itself must never retry a 401: refresh once,
  then send the user to sign in.

- **One envelope.** Every successful `/api/v1` body is `{data: …}` — a resource collection, a
  single row and a hand-built object (`/me`, `/glance`, `/guidance`) alike. They were mixed until
  2026-11-19, which cost nothing to change because no client had shipped; after one has, it would
  have been a v2. A listing adds Laravel's cursor `links` and `meta` beside `data`.

- **The error envelope.** Every `/api/v1` error is `{message, code, errors?}`
  (`App\Support\ApiErrorEnvelope`, applied in `bootstrap/app.php` with `$exceptions->respond()`).
  `code` is what a client branches on; `message` is English prose and outside the contract, and a
  404's is always the plain status text, since a missing binding otherwise names an internal model
  class. Labelled on the **finished response** rather than by rendering exceptions again, so the
  framework keeps deciding status and headers (`Retry-After` and `X-RateLimit-*` on a 429). The
  exception reaching that callback is the *prepared* one — an AuthorizationException, Passport's
  `MissingScopeException` included, has become an HttpException with the original as its previous
  — which is why `missing_scope` is found down the chain. Where one endpoint has two refusals with
  one status, throw `App\Exceptions\CodedHttpException` instead of `abort()`: it renders exactly
  like the abort it replaces on the web, and only `/api/v1` carries the code. The web app's own
  JSON callers never see the envelope — `apiFetch` reads today's shapes, and the label is scoped to
  `api/*`. Codes in use: `unauthenticated`, `missing_scope`, `forbidden`, `not_found`,
  `method_not_allowed`, `validation_failed`, `unprocessable`, `rate_limited`, `upgrade_required`,
  `server_error`, and the specific `category_not_editable`, `not_dismissible`,
  `idempotency_mismatch`, `invalid_idempotency_key`, `request_in_progress`.

- **Idempotent capture.** `POST /api/v1/accounts/{a}/transactions` takes an optional
  `Idempotency-Key`. A phone cannot tell a lost request from a lost answer, and a manual row is
  never deduplicated (its fingerprint only matters to an import), so without one a retry was a
  second transaction. The first answer is remembered in the **cache**, not a table, for
  `finuoso.api.idempotency_minutes` (a day), keyed by user and a hash of the key: the same key and
  body answer 200 with `Idempotent-Replayed: true` and the row already made; the same key with
  another body is 422 `idempotency_mismatch`, a client bug rather than a retry. A cache flush only
  degrades to the behaviour without the header, which is why a table would be paying for nothing.
  A `Cache::lock` makes two copies arriving together one write. Writes beyond this one are
  `PUT`s of a whole field and already idempotent; a new non-idempotent write takes the same header.

- **The compatibility rule.** An app build stays installed for months after the next one ships, so
  `/api/v1` changes are **additive only**: a new field, a new enum value, a new endpoint or a new
  error code may land in v1; removing, renaming or retyping any of them may not, and nor may a
  change of meaning under the same name. A change that cannot be additive is `/api/v2`, registered
  beside v1 rather than replacing it. The client's half — ignore unknown fields, map an unknown
  enum value to a fallback, branch on `code` and never on `message`, treat ids as opaque — is
  stated in `docs/api/README.md`, and is what makes the server's half enough. Three things hold it:
  - **`ApiContractTest`** calls every endpoint and every error a client branches on against one
    fixed household and compares each body's *shape* (keys and value types, recursively) with
    `docs/api/fixtures/`. Adding a field fails it too, on purpose: regenerate with
    `UPDATE_API_FIXTURES=1` and the fixture diff is the review of the change. It also pins every
    enum's wire values, several of which are derived from PHP case **names**
    (`Str::snake($status->name)`) — renaming a case would otherwise rename a value every installed
    build switches on.
  - **`tests/js/api-contract.test.js`** (vitest, Ajv's 2020-12 mode — OpenAPI 3.1's dialect)
    validates every fixture against `docs/api/openapi.yaml`, with each object schema *closed* for
    the check, so a field the server sends but the spec does not describe fails. With
    `ApiContractTest` holding the server to the fixtures, the server, the fixtures and the spec
    cannot drift apart without one suite failing — and a regenerated fixture is the prompt to
    update the spec in the same commit.
  - **The fixtures are real output**, never typed by hand: an app is built against them without
    access to this repository, and hand-written samples drifted from the code within a day.
  - **`426 upgrade_required`** is the lever for the break that could not be avoided:
    `FINUOSO_API_MIN_APP_VERSION` refuses builds that send an older `X-Finuoso-App-Version`
    (`EnsureSupportedAppVersion`, ahead of `auth:api` so an outdated build is told to update rather
    than to sign in). Opt-in on both sides — unset serves everything, and a request with no version
    header is not an app build — and `/me` reports the minimum so an app can warn before it bites.
    Money stays a two-decimal signed string out and a positive amount plus `direction` in: the
    asymmetry is deliberate (it is the web form's shape, and `PlainTransactionInput` is shared), and
    `/me.currency` says what every figure is in.
