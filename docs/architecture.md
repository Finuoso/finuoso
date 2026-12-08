# Architecture

How Finuoso is put together: the stack, the commands, the cross-cutting rules, and an index of
the per-surface rule files. Routes are in `docs/routes.md`, tests in `docs/testing.md`, and the
front-end mechanics in `docs/frontend-rules.md`.

## Project Overview

Finuoso is a personal-finance web app: budget planning, monthly expense tracking, budget reports,
savings goals, a retirement projection calculator, a debt payoff advisor, a life-insurance needs
planner, a health-insurance plan comparison, a giving planner, and a dashboard that summarizes all of it. It is a Laravel application (rewritten in 2026
from a legacy plain-PHP app).

Agreed-but-unbuilt enhancements are tracked in `ROADMAP.md` — check it before proposing new
work in an area it covers.

## Stack

- **Laravel 13** (`^13.8`), PHP `^8.4`, Eloquent, Blade — no SPA framework
- **Bootstrap 5.3 + Alpine.js** (the **CSP build**, `@alpinejs/csp` — see the
  Content-Security-Policy rule in `docs/frontend-rules.md` before writing any `x-` attribute)
  bundled via Vite (`resources/css/app.scss`, `resources/js/app.js`);
  small AJAX endpoints use vanilla `fetch` through the `apiFetch` helper in `resources/js/api.js`
- **SQLite** for local dev and tests (`DB_CONNECTION=sqlite`), MySQL in production and in CI

## Commands

```bash
composer install && npm ci        # install dependencies
npm run build                     # build assets (or npm run dev for HMR)
php artisan migrate --seed        # create schema + the owner user (admin, unusable password)
php artisan db:seed --class=DemoSeeder   # realistic sample data for manual QA
php artisan test --compact        # full unit + feature suite (see Testing: never run it bare)
php artisan serve                 # run at http://localhost:8000
php artisan finuoso:setup-code            # print the first-run /setup address and code while no admin exists
php artisan finuoso:set-password <email>  # set a login password from the console (the dev seed's owner)
php artisan finuoso:invite <email>        # create an invitation and print its accept URL (--send to email it)
php artisan finuoso:mail-test <email>     # send a test email through the configured mailer (sync, not queued)
php artisan finuoso:announce-release      # email this version's changelog notes to every user (--dry-run, --force)
php artisan finuoso:send-digest           # the weekly email digest to users who have gone quiet (FINUOSO_DIGEST_ENABLED, --dry-run)
php artisan finuoso:status                # how the platform is doing (--snapshot records the day, --email mails the digest)
php artisan finuoso:rotate-key            # re-encrypt stored secrets under the current APP_KEY so an old one can retire (--dry-run)
php artisan finuoso:honey-account        # create the decoy user whose sign-in means the users table leaked (prompts for the address)
# Backups are a sidecar, not an artisan command — docker/backup/{backup,restore}.sh, baked into
# the finuoso-backup image. `backup.sh --self-test` runs its pure helpers; see docs/backup-rules.md
# Sign-in + invitation walkthrough: docs/user-accounts.md
# Google sign-in setup (Cloud console) + troubleshooting: docs/google-sign-in.md
php artisan finuoso:bank-connect <email>  # claim a bank sync setup token and link its accounts (BANK_SYNC_ENABLED)
php artisan finuoso:bank-sync             # queue due bank connections (--connection=<id> --now runs one inline)
php artisan finuoso:api-client "<name>" --redirect=<uri>  # register a public OAuth client for the client API (FINUOSO_API_ENABLED)
php artisan finuoso:prune-assistant-clients  # delete self-registered MCP clients holding no connection (scheduled hourly, FINUOSO_MCP_ENABLED)
php artisan finuoso:build-merchant-model <csv>  # dev-only: regenerate the bundled merchant table (committed)
```

### Docker (dev environment)

The host machine may not have a compatible PHP, so local dev runs via Docker Compose instead of a
native PHP install: `docker/php` (php-fpm 8.4 — the locked Symfony packages require PHP ≥ 8.4.1,
which is why `composer.json` declares `^8.4` and CI no longer tests 8.3), `nginx` (serves `public/`,
proxies `.php` to `app`), and
`node` (Vite dev server). First run builds images, installs Composer/npm deps into named volumes
(`vendor`, `node_modules` — kept out of the bind mount so they don't collide with the host's PHP
7.4 vendor state), and creates + migrates `database/database.sqlite` automatically.

The dev stack is **`compose.dev.yaml`** (project `finuoso-dev`), selected by
`COMPOSE_FILE=compose.dev.yaml` in this checkout's `.env` — **that line is load-bearing**:
`compose.yaml` is Compose's default file and it is the *self-hosted* stack, so without it a
bare `docker compose up` here starts published images instead of this checkout. Manual
worktrees mount from `FINUOSO_WORKTREES` in `.env`. On a fresh project the `vendor` and
`node_modules` volumes are created root-owned and the non-root `app`/`node` users cannot install
into them; chown each to 1000:1000 once (`docker run --rm -v finuoso-dev_vendor:/v alpine chown
1000:1000 /v`).

```bash
docker compose up --build          # app on :8000, Vite HMR on :5173
docker compose exec -T app php artisan test --compact 2>&1 | sed -e 's/\x1b\[[0-9;]*m//g'
docker compose exec app php artisan migrate --seed
docker compose exec app composer require <pkg>
docker compose exec node npm install <pkg>   # or run any npm script
```

When browsing from a machine other than the Docker host, set `VITE_HMR_HOST` in `.env` to the
host's LAN IP (e.g. `192.168.1.50`) and recreate the node container (`docker compose up -d node`).
In dev mode every page loads its CSS/JS from the Vite dev server at that host, so if it's left at
the default `localhost`, remote browsers get unstyled, script-free HTML.

### Docker (self-hosted, production / test)

**The install stack is layered**, and the hosted instance is a self-hosted install with layers on
top — so the path every self-hoster runs is the path production runs:

| File | Layer | Holds |
|---|---|---|
| `compose.yaml` | base — what `docker compose up` starts in a fresh clone | published images; `release` (migrate) → `app`, `queue`, `scheduler`, `nginx`; SQLite on the `database` volume (WAL + busy timeout, so three containers can share one file); the nightly `backup` sidecar, which follows `DB_CONNECTION`; optional `caddy` under the `tls` profile (`deploy/caddy/Caddyfile`) |
| `compose.mysql.yaml` | opt-in | `mysql`, and the backup's MySQL half: its server and its `mysql-backups` volume |

Selected with `COMPOSE_FILE` in the environment's `.env`, which `docker/deploy.sh` reads too
(falling back to the legacy single-file `docker-compose.prod.yml` on a host from before the
layered files). The self-hoster's template is `.env.selfhost.example`; `.env.example`
stays the dev/CI template. A deployment layer (extra edge, logging or resource settings) is another `COMPOSE_FILE` entry. Nothing is
built on a deploy host; images come from GHCR and `docker/deploy.sh` pulls and gates on health.

**Read `docs/backup-rules.md` before changing anything under `docker/backup/`.** The domain rule
(each environment needs its own registrable domain, which keeps WebAuthn RP IDs and cookies apart),
`TRUSTED_PROXIES` and the cache-warming split are load-bearing, and each has a failure mode that is
silent.

## Rules by surface

Most of this app's design decisions are recorded as **named rules** — "the credit rule", "the
report-vantage rule" — because each one records a simpler-looking implementation that was tried and
failed. They are grouped by surface so that only what you are working on has to be read. **Read the
relevant file before changing anything it covers**; a rule you have not read is one you are about to
undo.

| File | Covers |
|---|---|
| `docs/budget-planner-rules.md` | year navigation, report vantage, Manage Budgets, Budget Remaining, remembered year, category deletion/onboarding, sub-items, the first-run setup, the next-year wizard, the review walk-through |
| `docs/tracking-worksheet-rules.md` | backfill, single-month mode, summary, live totals, credits, ledger→worksheet ghosts, budget variance |
| `docs/csv-import-rules.md` | the shared CSV seams, category resolution, aliases, importer asymmetry |
| `docs/api-rules.md` | the client API (mobile app, later MCP): why Passport, signing keys, the two-part gate, consent on every sign-in, the consent page's form-action, scopes on every route, the api group, the per-token limiter, the three revocation halves, endpoint shape, the review queue, the edge jails |
| `docs/mcp-rules.md` | the MCP server (0.4 spike): laravel/mcp for the transport but not OAuth, the audience rule, narrowed self-registration, loopback redirects, the gate, the mcp group, tools under their scope, shared value objects, guided prompts |
| `docs/bank-sync-rules.md` | 0.3.0 bank sync (SimpleFIN; Teller removed): the provider contract and its conformance tests, per-user vs app credentials, connect flow, reconnect and link, staging, external-id identity, promotion, pending, secrets and SSRF |
| `docs/debt-rules.md` | debt plans and actions, the three tabs, transfer analyzer, budget link, debt–savings contact, payoff strategy, promo charge dates |
| `docs/module-rules.md` | optional tools (0.4.0): the module rule, the two layers (operator offers, user enables), who starts with what, releasing what reads from a tool, adding a module, why the contract is internal |
| `docs/insurance-rules.md` | the three tabs, manage scenarios, insured, active plan, no-coverage baseline |
| `docs/health-insurance-rules.md` | comparisons and the copy, tabs + Settings modal, one price, claim order, embedded OOP, accounts, HSA, tax, worst case, verdict, reality check, the curve drivers, what-if events, the simulation, the outlay and per-person charts |
| `docs/giving-rules.md` | the giving tool: causes vs allocations, the year it reads but never writes, the pool recipe, percent of pool, one engine, over-plan is allowed, the budget write, neutral references, copying a year, archiving |
| `docs/savings-goal-rules.md` | goal status, ongoing vs dated, the progress bar, ordering, derived targets and the cross-feature sources |
| `docs/asset-rules.md` | a home or car beside its loan: its own record the debt points at, the net-worth-only rule, including property as a reader's choice, typed-and-dated values, the close-out sentence |
| `docs/retirement-rules.md` | the affine basis, strategies, milestones and their timeline, the spend estimate, life stage, the retirement axis, shared capacity |
| `docs/guidance-framework.md` | the rule registry, nudges, the snapshot cache, `/guidance`, arrivals (a CTA that opens the fix) |
| `docs/prompt-rules.md` | sign-in prompts (0.4): occasion vs condition, adding one, one per sign-in on the first page, the three answers and why ignoring is not one |
| `docs/enactment-rules.md` | follow-ups: the doctrine and emission test, what emits nothing, frozen sentences, `/follow-ups`, why `done` stays unreachable |
| `docs/explain-rules.md` | "show my math": the narration rule, the three kinds, folding, what gets no link |
| `docs/help-rules.md` | the help corpus and its chapters, the needs-analysis wizard: why help is Markdown and unfiltered, the no-invented-layouts rule, seed-never-invent |
| `docs/wizard-rules.md` | the shared guided-flow engine: derived steps, clamping, Back/Next as one action, the hidden step field, carried state, why backfill is not one |
| `docs/status-reporting.md` | the admin status page and `finuoso:status`: counts-never-rows, stock vs flow, people vs visits, the limit watches, the scheduler |
| `docs/backup-rules.md` | the nightly dump: asymmetric encryption, the offsite copy, the restore drill, the heartbeat seam, the two thresholds |
| **`docs/frontend-rules.md`** | modal forms, scroll lock, note popovers, money cells, frozen columns, sticky headers, grid zoom, ledger columns, stacked tables, dashboard widget fit |

Everything below this line is cross-cutting: it applies wherever you are working.

## Architecture

- **Auth** (Laravel Fortify, headless, custom Bootstrap views in `resources/views/auth/`):
  session login at `/login`, invite-only registration (no public /register) after a **first-run `/setup`** that creates
  the administrator behind a code the `release` container prints (`App\Support\FirstRunSetup`,
  `docs/user-accounts.md`), optional TOTP 2FA
  (`Features::twoFactorAuthentication`, challenge page + settings card), Google sign-in
  (Socialite; identities in `social_identities`, linking rules in
  `App\Http\Controllers\Auth\SocialAuthController`, Cloud-console setup and every
  failure mode in `docs/google-sign-in.md`), and passkeys (laravel/passkeys,
  discoverable credentials). The passkey package **registers its own ceremony routes**
  (`/passkeys/login`, `/user/passkeys`) — there are no app-side ceremony controllers, and
  `config/passkeys.php` is where the wiring lives. Three of its defaults are deliberately
  overridden there and must stay that way: `relying_party_id` from `WEBAUTHN_ID` (never
  derived from `APP_URL` — see the domain rule above), `allowed_origins` from `WEBAUTHN_ORIGINS`,
  and `management_middleware` from `password.confirm` to
  `App\Http\Middleware\RequiresRecentAuthentication`, because a null-password account can
  never confirm a password and would be locked out of the one feature passwordless sign-in
  exists to provide. Removal keeps this app's lockout guard by binding
  `App\Actions\DeletePasskeyWithLockoutGuard` over the package's action, so the single
  DELETE endpoint cannot strip an account's last way in. It is pinned to `^0.2`: the
  package is pre-1.0, so treat a minor bump as breaking.
  **Apps** sign in through the **client API** — Passport's authorization code + PKCE at
  `/oauth`, endpoints at `/api/v1` behind a bearer token and a per-route scope, off until
  `FINUOSO_API_ENABLED` — which reuses every web sign-in path above, since the user signs in
  through the browser. Revoking access is therefore *three* halves, not two (sessions, remember
  token, tokens); read `docs/api-rules.md` before touching any of it.
  `App\Support\CurrentUser` wraps `auth()->user()`; every domain table carries `user_id` and
  models use the `BelongsToUser` trait (`scopeForUser`, auto-fill on create). **`user_id` is
  deliberately absent from every `$fillable`**, so a `Model::create($request->all())` cannot let
  a caller choose whose row it writes; it has exactly two ways to be set — the trait's creating
  hook, or an explicit `forceFill` in a writer that knows the owner is somebody other than
  whoever is signed in (the invite-time `CategorySetInstaller`, `SocialAuthController`,
  `TransferService`, `CsvImportService`, `DebtPlanApplier`, `ImportLayout::remember`,
  `CategoryAlias::remember`). `MassAssignmentTest` pins it over every model, and a *null* owner
  needs no guard because `CurrentUser::id()` throws rather than answering null. All app routes sit
  in one `auth` middleware group in `routes/web.php`. Console commands authenticate via
  `Auth::setUser()`. Feature tests sign in with `$this->signIn()`
  (tests/TestCase.php). Google/passkeys only work from the Docker host via `localhost` until
  mkcert LAN HTTPS lands (see ROADMAP). Auth events are audited to
  `storage/logs/auth.log` (`App\Listeners\LogAuthEvent`). An account's address changes only
  through `App\Services\EmailChanger`, confirmed from the new inbox while signed in, with the old
  address told and its reset tokens deleted (the email-change rule in `docs/user-accounts.md`).
  `email` is not in `User`'s `#[Fillable]`, so the account's creators set it with `forceCreate`,
  and it is stored lowercase whoever writes it.
  New accounts are seeded with
  **nothing** — no categories — so the category-onboarding rule below is the first-run
  experience rather than an edge case. Passwords may be null
  (Google/passkey-only accounts); guards: `Fortify::authenticateUsing` null check, unlink/remove
  lockout guards, `UpdateUserPassword` skips current-password when unset — and
  `bootstrap/app.php` **rebinds the `password.confirm` alias** onto
  `RequiresRecentAuthentication`, because `config/fortify.php` puts that alias on the 2FA
  enrollment routes and a null-password account can never satisfy it. Those endpoints
  therefore answer 403 rather than Laravel's 423, which makes them agree with every other
  surface this guard covers.
- **Suspension rule**: `users.suspended_at` is the operator's lever over an account
  (`/settings/users`, `App\Services\UserSuspender`). Enforcement is in **three** places and
  the split is deliberate. `App\Http\Middleware\EnsureNotSuspended` is appended to the
  **`web` group** in `bootstrap/app.php` — *not* the `auth` route group, which is not the
  whole authenticated surface: the passkey ceremony runs on `['web']` with no `auth`,
  Fortify's own routes are outside it, and `/auth/{provider}/callback` writes for a
  signed-in user from outside every group. **The passkey path has no other coverage at
  all**, since the package owns the ceremony and `PasskeyVerified` fires after the fact
  where a listener cannot compose a response; moving this to the `auth` group would break
  that silently. Not global either, or `/up` gains a user lookup per healthcheck poll. The
  password and Google paths check for themselves on top, so the reader is told the truth
  rather than signed in and then thrown out — and the password check runs **after**
  `Hash::check` succeeds, or `/login` becomes an oracle for which addresses are suspended.
  Revoking is always three halves: the `sessions` rows, `remember_token` (a remember-me
  cookie is validated against the column and never against a session row) and the client
  API's tokens, written only by `App\Services\SessionRevoker` — which a password change, a
  password reset and the owner's *Sign out everywhere else* call too. Each of those, and the
  operator's own *sign out everywhere*, writes one INFO `Signed out elsewhere` line to `auth.log`
  (`reason` owner, password_change, password_reset or operator, with the sessions and apps
  counts), through `App\Events\SignedOutElsewhere` and `LogAuthEvent`. A suspension writes none,
  since `Account suspended` already records the act. The line replaced the framework's
  `OtherDeviceLogout`, which only `logoutOtherDevices()` fires. It is never worded like the three
  WARNING messages the ban jails match, because its address is usually the owner's own
  (`RevocationLogTest`).
  There is one writer that is not the operator — `suspendAutomatically()`, called by the
  throttle-strike rule below — and it refuses administrators outright; its reason goes to
  `auth.log`, not a column, for the reason the suspension migration records.
- **Admin 2FA rule**: an `is_admin` account must have *confirmed* TOTP before the three
  `can:`-gated groups open (`App\Http\Middleware\RequiresTwoFactorForAdmins`, gated by
  `finuoso.admin.require_two_factor`, default **on**). It **redirects to the enrollment
  card, never 403s** — a 403 on the admin pages of an app whose only administrator has not
  enrolled is a self-inflicted lockout. Order matters: `can:` runs first, so a non-admin
  gets the ordinary 403 rather than being told to enroll for a page they could never reach.
  Deliberately not folded into the gates, which can only answer true/false and would also
  make the `@can` navbar entries vanish. A passkey does not substitute; see
  `docs/user-accounts.md`.
- **Throttle rule**: there are two kinds of expensive and they take different instruments.
  A **button** whose answer is costly gets a tight per-user budget
  (`retirement-simulation`, 6/min); a **page** that is costly to draw gets a ceiling loose
  enough to be invisible to a reader and tight enough to stop a loop (`expensive-page`,
  20/min, on both Overviews and the offer analyzer). A cooldown on a page load is the
  mistake to avoid — it breaks the back button and breaks "change a setting and look
  again". Both live in `config/finuoso.php`'s `limits` block and layer *under* the 300/min
  `web` backstop rather than replacing it. `resources/views/errors/429.blade.php` is what
  a reader who trips one actually sees. Above both sits the **throttle-strike rule**: a
  limiter answers a burst, and none of them notices an account refused *minute after
  minute* — while `caddy-abuse` bans by IP, so a script rotating one session across proxy
  addresses slipped between the two. `RecordThrottleStrikes` hands every 429 a signed-in
  user draws to `App\Services\ThrottleStrikes`, and 10 struck minutes of 15
  (`finuoso.limits.abuse`) suspends the account, mails the operator and logs each address
  for the `finuoso-abuse` jail; administrators are alerted, never suspended. An assistant
  connected over MCP is the exception: its refusals are counted against the *connection*, which
  a trip disconnects, with no address logged and no owner suspended (the automated-client
  policy in `docs/mcp-rules.md`). It reads the
  response **status**, not the exception (the simulation limiter throws
  `HttpResponseException`), and it sits on the middleware **priority list** ahead of
  `ThrottleRequests` — appended to the web group alone, the framework sorted the throttle
  after `auth` and past it, and it never saw a 429. Rates bound nothing over a day, so
  growth has its own ceiling: the **row-quota rule** (`App\Support\RowQuota`,
  `finuoso.limits.rows`), asked from `BelongsToUser`'s creating hook and refused as a
  `ValidationException`, and a 10/min, 20-file ceiling on parked CSV uploads counted
  inside `StagesCsvUploads` because the preview routes are also re-posted without a file.
  The **login limiter** (`FortifyServiceProvider`) returns three limits: email+address and
  address per minute, both already visible as 429s at any edge, and
  `finuoso.limits.login_per_account_per_hour` (default 30), the only defence against one account
  guessed from many addresses. That third limit is also the only one that **tells anyone**, since
  `AlertOnAuthAnomaly` counts per address and cannot see that attack. Its `->response()` callback
  defers `AlertOnAuthAnomaly::accountCapReached()` and then throws the same
  `ThrottleRequestsException`, with the same headers, that `ThrottleRequests` builds when a limit
  has no callback. So the reader, the 429 page's *Try again in*, `RecordThrottleStrikes` and the
  JSON path all see the ordinary 429 (`LoginCapAlertTest` compares them byte for byte). Returning
  a response instead would have lost the exception, and with it the page's wait. The alert runs
  after the response is sent (`defer(..., always: true)`; deferred work skips a 4xx without
  `always`). It writes at most once per account per hour (`Cache::add` on a hash of the
  normalized address), and only when the address belongs to a user, so neither the existence
  lookup nor the work reaches the answer or its timing. An unknown address writes nothing, or a
  spray of invented ones becomes a log flood. It writes a WARNING `Account login cap reached`
  (email scrubbed, the ip that crossed the cap, the limit). That message is deliberately unlike
  the three the ban jails match, because the address may be the owner's. The mail goes through
  the path every anomaly mail takes, so it shares `AUTH_ALERT_MAX_PER_HOUR`. It skips the
  per-address cooldown, which is keyed on the wrong thing. It is **not** `Lockout`: that event
  belongs to every limit, so reviving it would alert on every throttled request.
- **Page-expired rule**: a form's CSRF token is a snapshot of the session that rendered it, so a
  page left open past `SESSION_LIFETIME` (120m) posts a token nothing matches. The stock 419 page
  is a dead end — no link back, everything typed gone — so `bootstrap/app.php` turns it into a
  redirect carrying a `page_expired` flash and the old input: guests to `/login`, signed-in users
  back where they posted from. JSON callers still get the 419, which `apiFetch` already handles by
  bouncing to `/login`. Two traps, each of which fails *silently*. `Handler::render()` runs
  `prepareException()` **before** any render callback, and that has already rewritten
  `TokenMismatchException` into `HttpException(419)` — a callback type-hinted on the original class
  is never reached and the stock page still renders, exactly as if nothing were registered; hint the
  `HttpException` and gate on the status. And Laravel 13's `PreventRequestForgery` clears a request
  on `Sec-Fetch-Site: same-origin` **before** it compares tokens, so over HTTPS (and on localhost)
  a stale token is never consulted at all and the sign-in simply works. What actually reaches the
  handler is plain-http-by-hostname dev, genuinely cross-origin posts, and non-browser clients.
  That asymmetry is why `resources/js/session-expiry.js` — the warning raised *before* a password is
  spent on a dead form — arms itself only where `isSecureContext` is false: warning on HTTPS would
  talk the reader out of a form that was going to work. It follows that the warning disarms itself
  the day LAN HTTPS lands. `partials/page-expired.blade.php` is carried by **both** layouts (the
  footer's reasoning — the redirect can land anywhere); `PageExpiredTest` and
  `resources/js/session-expiry.test.js` pin the two halves.
- **Invitations**: `invitations` table stores sha256 of the token; plaintext only in the emailed
  URL (`/invite/{token}`). Admin UI at `/settings/invitations` gated by `manage-invitations`
  (`users.is_admin`). Accepting creates a verified user in a transaction and signs them in.
- **Settings**: one preference row per user (`user_settings`, `user_id` unique — the
  `debt_plan_settings` shape), reached through `User::settings()`, a `hasOne()->withDefault()`, so a
  user who has never opened Settings needs no row and reads `UserSetting::$attributes`. Keep those
  defaults in step with the migration's column defaults. Every tab is its own route rendering
  through `<x-settings-layout>` (`resources/views/components/settings-layout.blade.php`), which is
  the only place the tab list is declared; routed rather than client-side tabs because Security's
  Fortify forms all POST → redirect → back. A save must call
  `$request->user()->setRelation('settings', …)` — the saved model is a different instance from the
  one the relation already resolved, and the layout reads the preference later in the same request.
- **Life insurance** — the tabs, manage-scenarios, insured, active-plan and no-coverage-baseline
  rules live in `docs/insurance-rules.md`. **Read it before changing any `/life-insurance` screen**
  or `InsuranceNeedsProjector`; it records why several obvious simplifications are wrong.
- **Debt advisor** — the plans, tabs, transfer-analyzer, budget-link and debt–savings-contact rules
  live in `docs/debt-rules.md`. **Read it before changing any `/debt-advisor` screen**, `app/DebtPlanning/`, `DebtPayoffCalculator` or `DebtPlanProjector`.
- **Health insurance** — comparisons, the one-price and claim-order rules, the accounts and tax
  arithmetic, the worst case and the reality check live in `docs/health-insurance-rules.md`. **Read
  it before changing any `/health-insurance` screen** or `HealthPlanCostCalculator`; each rule
  records what the spreadsheet it replaced got wrong.
- **Cash-flow wording rule**: `user_settings.cash_flow_terms` (`App\Enums\CashFlowTerms`) picks
  between "Cash In / Cash Out" (default) and "Income / Expense". `CashFlow::sectionHeading()`,
  `totalLabel()` and `label()` resolve it through `CurrentUser::cashFlowTerms()` rather than taking
  it as an argument — the wording has to agree across every page, and threading a preference
  through Blade components, the CSV services and the grouping closure in `<x-category-options>`
  would guarantee a miss. `CurrentUser::cashFlowTerms()` is the one method there that tolerates no
  user (console commands, guest error pages) and answers with the default. Three forms per
  vocabulary because the same section reads differently in each slot — `heading()` over a list
  ("Expenses"), `noun()` in a picker ("Expense"), `total()` on a totals row ("Total Expenses").
  Never hardcode any of the six words in a view; the tracking CSV export writes headings through
  the enum too, which is safe because import skips all-blank rows by blankness, not by name.
- **Category-sort rule**: `user_settings.category_sort` (`App\Enums\CategorySort`, Settings →
  Appearance) picks between the planner's grouped order (default) and alphabetical for **every**
  category picker, resolved inside `<x-category-options>` through `CurrentUser::categorySort()`
  rather than passed by its nine callers — the cash-flow wording rule's reasoning, since pickers
  that disagree about order across pages are worse than either order. A column rather than a
  `ViewPreference` key for the same reason: it is not how one page draws itself. It reaches
  pickers only; the planner, worksheet and reports keep their grouped rows, which are their
  structure rather than a choice in a list. It exists mostly for the browser's own type-ahead,
  which jumps to the first option starting with the letters typed *in document order* — the
  cheap half of "the list is hard to pick from", tried before any searchable-select library
  (Tom Select was sized and deferred; see the category-pickers rule in
  `docs/frontend-rules.md` for the markup).
- **View-preference rule**: how *one page* draws itself lives in `user_settings.view_preferences`,
  a single JSON column behind `App\Support\ViewPreference`. Deliberately the mirror image of the
  remembered-year rule: the year is **shared** across the planner, worksheet and report because
  those are three views of one year, while these are **scoped to one view** and never propagate —
  a user may reasonably want group headings on the planner and off the worksheet. They still live
  on the user rather than in `localStorage`, so they follow between browsers (the color-mode
  rule). Two things stay out, and both fail the same test — they are not *how a page draws
  itself*: `<x-grid-zoom>`'s level, because a zoom level measures the screen in front of you, and
  the budget report's section `<select>` and its Category by Year cards (`finuoso-report-section`,
  `finuoso-report-category-cards`, in `resources/js/budget-report.js`), because those record
  *where you were reading*, which the year selector's full page reload would otherwise discard on
  every year move. The category cards could not live here anyway: the registry is typed by its
  default, and a category id is an arbitrary integer whose valid set is per user and changes as
  categories come and go, so there is no default that declares its type. Both restore through a
  validate-before-trusting read (`grid-zoom.js`'s `storedLevel()`, `budget-report.js`'s
  `rememberSelect()` and `restoreCards()`), so a stored value
  that no longer names a real option falls back to the server's choice rather than selecting
  nothing. Adding a toggle is **one line in `ViewPreference::KEYS`** — no migration, no model
  change, no endpoint, since `PUT /settings/view-preference` and `resources/js/view-prefs.js`
  serve every key. The registry is **typed, not boolean-only**: a key's default *is* its type, so a
  `bool` declares a toggle and an enum case declares a choice whose class is the whitelist
  (`rule()` derives the validation from it). `budget.amount_display` is why — it had its own
  column for a day, and folding it in is what stops one view toggle answering to a different
  mechanism than the rest. Reads tolerate having no user (console commands, guest error pages) and
  an unrecognized stored value reads as the default rather than throwing. Values are
  **server-rendered onto the page** — a class on `#categoryTable`, a selected `<option>` — so
  there is no before-paint script and no flash, and `view-prefs.js` only carries a *change* back.
  A class is present exactly when its value is **true**, which is why CSS reads
  `#categoryTable:not(.show-groups)` rather than carrying a second inverted name.
  `debt.axis_plans` is the one key that gates **work** rather than styling — each plan series on
  the Overview's payment axis is a full sweep of whole-portfolio simulations, so the controller
  reads the preference to decide what to *compute*, not what to show. Its control therefore
  carries `data-view-pref-reload`, the attribute `view-prefs.js` already provides for exactly this
  ("a toggle the server renders rather than one CSS can express"): there is no class to flip
  because the data is simply absent when it is off. `retirement.show_band` used to sit beside it as
  the mirror image — shading that shipped with every series either way, so one CSS rule hid it and
  its control needed no reload — and its **removal** is now the sharper lesson. The retirement
  chart's best/worst-case band became a Monte Carlo fan, which is neither kind: not free to compute,
  and not composable in the browser, so it is not a preference at all but a button whose answer
  clears when an input moves. Before adding a key here, check the thing is actually one of the two
  kinds this registry serves. See the Monte Carlo rule in `docs/retirement-rules.md`.
- **Color mode rule**: the preference (`system`/`light`/`dark`) lives on the user, not in
  `localStorage`, so it follows them between browsers. `partials/theme-boot.blade.php` (included by
  both layouts) renders it onto `<html data-theme-pref>` and resolves `data-bs-theme` before first
  paint; `resources/js/theme.js` reads that attribute and must keep the same resolution order — the
  boot script cannot import it, which is the whole reason the logic is duplicated. `localStorage` is
  now only a mirror, for guests and cached pages. The navbar toggle is two-state (it saves via
  `apiFetch` to `settings.appearance.update`); `system` is reachable only from the Appearance tab.
  Density is a plain server-rendered `<body data-density>` with one SCSS block — no JS.
- **Page header rule**: every page opens with `<x-page-header title lead>`
  (`resources/views/components/page-header.blade.php`); `.page-header` in `app.scss` owns both gaps
  — `margin-top: 1rem` above the title and `h1 { margin-bottom: 0.25rem }` between title and lead.
  Never hand-write `<div class="text-center mt-5">` again: that markup was copy-pasted into a dozen
  views and the spacing had drifted three ways (`mt-5`, `mt-4`, nothing at all), which is why the
  settings shell used to start flush against the navbar. `body`'s `padding-top: 4.5rem` already
  clears the fixed navbar; `.page-header`'s margin is air on top of that. Pass a lead containing
  markup through the **slot** instead of the prop, which is escaped. The three headers that are not
  this component — the ledger's account switcher, the settings shell, `<x-year-nav>` — hard-code the
  same `1rem` so every page opens at the same height. Only the dashboard's `<h1>` ever carried the
  product name; it does not now.
- **Footer rule**: both layouts close with `partials/footer.blade.php` — one muted centered line,
  `© <year> Finuoso Labs, LLC. Free software under the GNU AGPL.`, over the configured `about.links`.
  That line names the *software's* copyright holder, the same on every install; who runs *this*
  instance is `about.operator_name` (`FINUOSO_OPERATOR_NAME`), which the legal pages name instead. It exists as
  *spacing*: every page used to end flush against the bottom of the viewport, which reads as a page
  cut off rather than a page finished, and `.app-footer`'s `padding: 3rem 0 1.5rem` is that missing
  air spent on something that also says something. Deliberately **not** a margin on `<main>` — the
  wide-grid rule keeps page width in one place and page spacing belongs there with it, and a bottom
  margin inside a `container-fluid` grid page is invisible anyway. Links are `array_filter`ed on a
  non-empty URL exactly as the About page does it, so an unconfigured privacy policy renders as
  nothing rather than as a dead link, and the whole row disappears with them. `body` is a flex
  column with `body > main` growing — **in `app.scss`, not as utility classes on the layouts**,
  since `<main>`'s class attribute is where page *width* is decided and the surfaces' page tests
  read it literally — so a page too short to scroll still puts the footer at the foot of the viewport. The
  guest layout's centering gave up its `min-vh-100` row to that column, the row having owned the
  whole viewport and so pushed the footer a footer's height below the fold; it centers on `h-100`
  now. Short landscape halves the padding, the one orientation where the screen is the scarce
  thing. `FooterTest` pins that both layouts carry it.
- **Budget planner & the year model** — year navigation, the report vantage point, Manage Budgets,
  Budget Remaining, the remembered year, and category deletion/onboarding/sub-items live in
  `docs/budget-planner-rules.md`. **Read it before touching `/budget`, `<x-year-nav>` or the report.**
- **Tracking worksheet** — backfill, single-month mode, the summary, live totals, credits, the
  ledger→worksheet ghost rule and budget variance live in `docs/tracking-worksheet-rules.md`.
  **Read it before touching `/tracking`, `/backfill` or `tracking-totals.js`.**
- **CSV import/export** — the shared seams, category resolution, import aliases and the deliberate
  asymmetry between the two importers live in `docs/csv-import-rules.md`. **Read it before changing
  either importer**; unifying them has been considered and rejected.
- **Landing page rule**: `/` (`SettingsController::home`) is the single post-authentication
  destination — `config('fortify.home')`, the Socialite callback, invite acceptance, the passkey
  login script, and `RedirectIfAuthenticated::redirectUsing()` in `FortifyServiceProvider` all point
  at it rather than a fixed page, and it resolves the user's choice from
  `config('finuoso.landing_pages')`. A stored key that no longer exists, or one whose page the user
  has turned off, falls back to the dashboard (`UserSetting::landingRoute()`).
- **Help** — the third thing that speaks to a reader, beside explain and guidance, and the line
  between them is the design: an explainer narrates *this user's* computed figure, a nudge says
  what to do next, and a help topic says **what a thing is and why** and reads no user data at
  all. That is why the corpus is Markdown (`resources/help/*.md`, frontmatter, the filename is
  the key) rather than classes — `app/Help/` is only the registry, parser and value object, and
  adding a topic is *one file*, no registry line. `GET /help/{key}` serves a page and, to
  `<x-help-link>`'s modal, JSON. Unlike `ExplainRegistry` and `GuidanceRegistry` it has **no
  `available()`** and filters nothing: prose about an optional feature is what somebody reads
  while deciding whether to turn it on, and an inline Markdown link cannot be filtered anyway.
  `GuidanceRule::helpKey()` is how a nudge reaches one. Read `docs/help-rules.md` before adding
  a topic, before writing anything about a third-party export format, or before adding a second
  guided flow.
- **Guidance** — the registry/rule/nudge model, the snapshot cache (including the `CACHE_VERSION`
  bump obligation), the `/guidance` page and the arrival rule (a CTA that opens that record's
  modal and says afterwards whether it worked) live in `docs/guidance-framework.md`. **Read it
  before adding a rule or touching `GuidanceEvaluator`**; the catalog of candidate rules is
  `docs/guidance-catalog.md`.
- **Sign-in prompts** — `app/Prompts/`, the fourth thing that speaks to a reader, and the
  line against guidance is the design: a guidance rule is a *condition* re-read from the data,
  a prompt is an *occasion* (a new account, a season, a release) said once per occurrence, so its
  delivery row in `user_prompts` is its whole state. One per sign-in, on the first page only, off
  until `FINUOSO_PROMPTS_ENABLED`. **Read `docs/prompt-rules.md` before adding one**, and use its
  test to decide which of the two a new scenario is.
- **Module rule**: life insurance, health insurance and giving are **optional tools** (`App\Modules`,
  Settings → Tools): offered by the operator (`FINUOSO_MODULES`), turned on per user
  (`user_modules`), and off for a new account. It is the accounts-off rule below made
  general: visibility only, `module:<key>` route groups that 404, and `module()` on widgets,
  rules and explainers, which each registry's `available()` filters on. Nothing in the core
  may *need* a module. Read `docs/module-rules.md` before adding one.
- **Accounts-off rule**: the ledger is optional, and the toggle is *visibility only* — no account
  or transaction row is ever touched, so re-enabling restores everything. Enforcement:
  `EnsureAccountsEnabled` (404, not 403) on the account/ledger/transaction/import route group, an
  `@if` on the navbar entry, and `Account::visible()` — `forUser()` that matches nothing when the
  feature is off — at every site that merely *reads* balances (savings-goal links, the insurance
  projector's link pool, the net-worth widget). Those all already handled a user with zero accounts,
  which is what makes this cheap. Two things not to undo: **never remove keys from
  `WidgetRegistry::TYPES`** (`get()` does an unguarded lookup, so a saved `account-spotlight` row
  would fatal) — filter through `WidgetRegistry::available()` instead, which is what hides
  `requiresAccounts()` widgets from the dashboard and the add-modal while their rows survive; and
  validation must *refuse* posted account links, not just hide the pickers. **Deleting** is a
  separate, explicit step: once the switch is off and an account still exists, the General tab
  offers *Delete stored data* behind a confirm modal (`App\Services\LedgerDataPurger`, refused
  server-side while Accounts is on) — accounts and their cascades, payee rules, account-only
  widget rows and parked ledger uploads, but not category aliases or the tracking importer's
  `imports/{id}/tracking/`.
- **Account link release**: turning Accounts off is blocked while a savings goal or insurance line
  item still draws its value from a ledger account — otherwise a visible number keeps computing
  from a ledger the user cannot see. `App\Services\AccountLinkReleaser` freezes each at what it
  reads today and detaches it (goals clamp at 0, the same rule as the `Account::deleting` hook;
  insurance items take the projector's owed figure into `base_amount`). The General tab renders the
  affected rows into a confirm modal up front, so the flow costs no round trip.
- **Savings goals** — the three-state status enum, ongoing vs dated goals, the fill-and-split
  progress bar, the ordering trap and the **derived-target rule** live in
  `docs/savings-goal-rules.md`. **Read it before touching goal status, progress, or
  `target_amount`**; `isOnTrack()` was removed deliberately, not overlooked, and a derived target
  is a recipe stored beside the figure rather than a resolver in front of it — the opposite call
  from `retirement_plans.target_amount`, for reasons the rule states.
- **Outbound mail**: `log` in dev, Resend in production (`MAIL_MAILER=resend`). Every user-facing
  send is queued so no request blocks on the provider — invitations via `App\Mail\InvitationMail`
  (`ShouldQueue`), password resets via `App\Notifications\ResetPasswordNotification` (the
  framework's `ResetPassword` is not queued, hence the subclass wired through
  `User::sendPasswordResetNotification`). Templates are markdown mailables in
  `resources/views/emails/`. `finuoso:mail-test` sends `App\Mail\TestMail` synchronously — the one
  deliberate exception, so operators see transport errors in the console, not in `failed_jobs`.
  A stopped bank feed mails its owner once per run of trouble (`App\BankSync\AttentionNotifier`,
  opt-out `user_settings.bank_emails` — the attention-mail rule in `docs/bank-sync-rules.md`).
  The **weekly digest** (`finuoso:send-digest`, off until `FINUOSO_DIGEST_ENABLED`) mails a user who
  has not signed in for 22 days what guidance and the sign-in prompts would have said, opt-out
  `user_settings.digest_emails`. See the digest section of `docs/prompt-rules.md`.
  **Release notes** are the one broadcast: `docker/deploy.sh` runs `finuoso:announce-release` after
  the health gate, mailing `App\Mail\ReleaseNotesMail` with *this version's* `about.changelog` notes
  only. `release_announcements.version` is unique, which is what makes a redeploy and a rollback
  inert; `ANNOUNCE_RELEASES` (prod only) gates it, and the gate being off must never write that row
  or turning it on later would send nothing. The opt-out is `user_settings.release_emails`, a column
  rather than a `ViewPreference` key — that registry is for how a page draws itself, and ROADMAP
  wants an email opt-out kept separate from `guidance.enabled`. Recipients are selected with
  `whereDoesntHave`, since most users have no settings row at all and the default is opt-in.
- **Money** is `DECIMAL(12,2)` with `decimal:2` casts; aggregate in SQL (`SUM`), format with the
  `<x-money>` Blade component (`Number::currency`) — in whole dollars on the dashboard, see the
  widget fit rule in `docs/frontend-rules.md`. Its *plain* form — data attributes, CSV cells, JSON
  payloads, never anything a page prints — goes through `App\Support\Money::plain()`, which
  rounds before formatting and adds `0.0` so `-0.0` folds. That matters because the worksheet
  compares two producers' figures **as strings** (see the ledger → worksheet rule); it is the PHP
  mirror of `round2()`'s `|| 0` in `tracking-totals.js`.
- **Years** are plain small integers clamped by `App\Support\YearParam` (1900 … current+2).
- **Services** (`app/Services/`) hold the domain logic and are unit-tested:
  - `YearNavigationService` — budget year discovery, copy-year (including items), blank-year
  - `BudgetSummaryService` — grouped budget totals; YTD budget-vs-actual with month proration
  - `RetirementProjector` — FV compounding per account, plus the decumulation half: `simulate()`
    walks a balance month by month through retirement and out the other side, `basis()` walks the
    same trajectory as the affine coefficient series the two sliders compose (a month-by-month walk
    since milestones landed, not a closed form), and `lifeStage()` derives where the user stands.
    `outlook()` is the **one place** the app asks whether the money lasts — the health score, the
    required pot, the required contribution and the sustainable spend all come from it, and the
    target amount is derived rather than typed. See the required-pot and derived-target rules in
    `docs/retirement-rules.md`. Both take an optional `MilestoneTimeline` and
    share every handler through `ProjectionState`; they stay independent walks so
    `RetirementDrawdownTest`'s oracle property still means something. `monthsToRetirement()`,
    `valueAt()` and `retirementYear()` are the primitives `InsuranceNeedsProjector` reaches through
    and must not change; it never calls `project()`, which is what left that method free to be
    rebased on the drawdown
  - `RetirementAxis` — "what would contributing $C and spending $W buy?", the `PaymentAxis`
    counterpart. Factors its answer rather than sampling it, which is what makes *two* live sliders
    affordable. `courses()` is the one definition of what a course *is* — assumptions, its own
    timeline, its σ — and is shared with the simulation endpoint. Builds a milestone timeline **per
    series**, since a strategy that moves the retirement age moves a retirement-anchored milestone
    with it. See the affine-basis, retirement-axis and timeline rules in `docs/retirement-rules.md`
  - `RetirementMonteCarlo` — the sampled counterpart, and the one thing on the Overview that
    round-trips: one course run through a thousand `simulate()` walks with a drawn `ReturnSequence`,
    reduced to a 10–90 percentile fan, a median and a success rate. It replaced the best/worst-case
    band, which was two fixed-rate paths at expected ± spread — a rate held three points below
    expectation for forty years, and no claim about probability at all. A percentile is not affine
    in either slider, so unlike everything else here it cannot be composed in the browser: hence a
    **button** whose fan clears when an input moves, rather than a view preference of either kind.
    Its σ comes from the course's stated **mix** wherever there is one — accumulation and drawdown
    alike — and falls back to `RiskProfile::volatilityForReturn()` only for a course that has not
    said how it invests, which is a closed-form solve for the mix earning that rate rather than the
    interpolated curve it was until 2026-08. A **preset** course reads its mix off `Glidepath` at
    the user's own distance from retiring, so the same preset is a different portfolio at thirty and
    at sixty-four. The strategy `return_spread_pct` column that used to feed it (via a ×3.3
    constant, on Custom strategies only) is gone; one risk vocabulary, and it is the mix.
    **Read the Monte Carlo rule in `docs/retirement-rules.md` before touching it**, in particular
    the note that `simulate()` must stay independently readable or `RetirementDrawdownTest`'s oracle
    stops proving anything, and the known limitation that σ is fixed per phase and so does **not**
    follow a `ReturnChange` milestone
  - `app/Retirement/` — the milestone registry: `Milestone` (the contract), `MilestoneRegistry`,
    `MilestoneContext`, `MilestoneTimeline`, and `ProjectionState`, the mutable trajectory both
    engine walks drive. A handler is written once and obeyed by `simulate()` *and* `basis()`
    because every operation it performs is affine; that constraint is the rule, not a convention.
    See the milestone rule in `docs/retirement-rules.md`
  - `RetirementStrategyApplier` — `preview()` (pure, rendered into the confirm modal) and `apply()`
    (one transaction) for a retirement strategy, the `DebtPlanApplier` shape. Its
    `spreadContribution()` is also the one writer the Overview's model commit uses
  - `App\Support\MarketAssumptions` + `App\Enums\AssetClass` — what a stocks/bonds/cash mix is
    expected to earn and how much it bounces. **Bundled, dated and cited rather than fetched**;
    **bundled, dated and blended, never fetched**. `App\Support\Glidepath` is the third of these:
    how a mix should move as retirement nears, with a preset stating only how far off that path it
    sits. `RiskProfile`'s four rate tables were deleted in 2026-08 once it emerged they had never
    been sourced and that the three "risk levels" were three points on one glide path — read
    "The presets were never three risk levels" in the allocation rule before changing a number,
    restoring a table or proposing a data feed
  - `RetirementSpendEstimator` — what retirement will cost, seeded from tracked spend, then the
    budget, then the user's bare category groups. See the spend rule in `docs/retirement-rules.md`
  - `RetirementBudgetReconciler` — what the budget says about the contributions, against what the
    accounts actually take. The twin of `DebtBudgetReconciler` (distinct categories, an input to a
    derived figure and never an override) with one difference in kind: an **unlinked** account is
    left out of every figure, because a pre-tax payroll deduction never touches the income a budget
    can see. See the shared-capacity rule in `docs/retirement-rules.md`
  - `CloseoutService` — the conclusion neither a savings goal nor a debt had: a goal that has
    served its purpose is **finished** and a paid-off debt is **closed out**, most often in one act
    because the goal's money is what cleared the debt. `preview()` is pure and feeds the modal's
    fetched confirm; `apply()` is one transaction that freezes and detaches a linked goal
    (`AccountLinkReleaser::releaseGoal()`, shared rather than repeated), records what was spent and
    what was left over, zeroes the debt keeping `closed_balance`, and writes a follow-up **only**
    where a payment is still to come. Nothing is deleted and `closed_at` takes the record out of
    every live query. It is the **fifth** debt–savings contact and the first that writes both sides
    — allowed because it is a *moment, not a link*: neither record recomputes from the other
    afterwards, so it owes `AccountLinkReleaser` nothing. `App\Support\CloseoutPartners` is the one
    place either feature learns about the other. See the close-out rules in
    `docs/savings-goal-rules.md` and `docs/debt-rules.md`
  - `StaleFigureReview` — which stored figures have gone quiet, and what the app can honestly offer
    instead. Asked by both `/balances` and `debt-balances-stale`, so the page and its nudge can never
    disagree about which records are in question. Reads debts and savings goals but relates neither:
    the constraint that keeps it a co-location rather than a sixth debt–savings contact is in
    `docs/debt-rules.md`. See the balance freshness rule there before adding a column to it
  - `DebtPlanApplier` — makes a plan real: the projector's own month-0 walk written onto the
    stored debts (cleared debts frozen at their target, derived cards created) plus the plan's
    payment settings transplanted onto `debt_plan_settings`. `preview()` is pure and is what the
    confirm modal renders. See the debt plans rule in `docs/debt-rules.md`
  - `CardChargeObserver` — what a linked credit card is *still* taking on each month, read from its
    ledger over the last N complete months. The only thing that reads transactions for a debt;
    `DebtPayoffCalculator` stays query-free on a stored `monthly_charge` column. Returns
    `App\Support\ChargeObservation` (both a net figure for the forecast and a gross one for the
    is-this-being-paid-down test, which are not interchangeable). See the charge forecast rule in
    `docs/debt-rules.md`, including why a percentage is stored with the figure it was taken of
  - `DebtPayoffCalculator` — month-by-month avalanche/snowball simulation; handles promo APRs
    (rate steps up when the promo ends; avalanche re-ranks monthly), balance targets (the debt's
    plan endpoint — its payment stays reserved unless the target is $0), and pay-by dates
    (computes the required payment and commits `max(minimum, required)`). Options: `$rollover`
    (default on — freed payments cascade in strategy order; off = they leave the plan) and
    `$minCascadeApr` (extra + freed payments skip debts whose current promo-aware rate is below
    it). Results include a per-month `schedule` of payments per debt; `promoPayByRelief()`
    reports how much an active promo lowers a pay-by payment (that drop shrinks the pool, which
    is why adding a promo can *raise* plan-wide interest); `yearStartBalances()` (standalone
    single-debt Jan-1 amortization series) feeds linked insurance rows
  - `InsuranceNeedsProjector` — life-insurance needs analysis where every horizon year is a
    candidate death year: `needed[y] = max(0, costsAtDeath[y] + liabilities[y] +
    Σ ongoing[y..end] − assets[y] − Σ altIncome[y..end])`, plus per-year policy coverage and
    gap. Line-item values resolve override > series > base×growth > **year window**, where the
    series is a link (debt payoff schedule / ledger-account balance, carried flat / retirement
    total / retirement drawdown) or, for a standalone liability with `apr_pct`/`monthly_payment`
    terms, the item's own amortization schedule. Growth compounds from the previous *resolved*
    value, so an override re-bases later years. **Which links a kind may use is a matrix**
    (`InsuranceLineItemLink::kinds()`) resting on one rule — a *balance* can never feed a
    cumulative kind, since those are suffix-summed — and an out-of-matrix pairing reads as a
    broken link. `start_year`/`end_year` confine a row to a range of years and are applied last,
    beating even an override. See `docs/insurance-rules.md`; the pairing and the window each
    record arithmetic that was wrong on screen. **Growing and accumulating are independent**, and every
    kind except a liability carries a growth rate: `isCumulative()` decides whether a kind is
    suffix-summed from the death year, `growth_pct` decides how its per-year value moves, and a
    cost at death is the case that needs both answers — charged once in whichever year the death
    falls, and still more expensive in 2045 than in 2026. The needs modal hid the growth field
    for that kind for a while, which made the second half unreachable from the UI while the
    projector had always honoured it
  - `HealthPlanCostCalculator` — what each plan in a health comparison costs over a plan year at
    low/medium/high care and in the worst case: claims adjudicated in calendar order through each
    plan's benefits table (embedded vs aggregate deductible, per-person and family maximums), then
    HRA, FSA and HSA, then the tax saved. Query-free; returns `HealthComparisonResult` of
    `HealthPlanEstimate`s whose `net()` is the sum of their receipt. IRS figures come from
    `App\Support\Data\IrsHealthLimits`, bundled and cited. `HealthComparisonCopier` starts next
    year's comparison from this one; `HealthTrackedSpendReader` is the care tab's reality check.
    `estimate()` is `prepare()` (read the plan and needs once, into `HealthPreparedYear`) then
    `run()` (the arithmetic, reading only counts), so a caller that only moves counts prepares
    once and runs many times. Everything on the Overview runs on it: `HealthCostCurveSampler`
    walks the break-even curve for a `HealthCurveQuery` (your care, an extra bill, one need),
    `HealthScenarioRunner` puts each what-if on top of each level, `HealthYearSimulator` draws a
    thousand per-person years (seeded and cached from the comparison's fingerprint), and
    `HealthOutlay` projects the result over the years with the HSA invested. See
    `docs/health-insurance-rules.md`
  - `TransferService` — account-to-account transfers as two cross-linked transactions
    (self-FK `transfer_id`); derived payees; optional category on the outflow leg only
  - `TransactionSummaryService` — ledger rollup to the worksheet grain (per category+month,
    signed amounts mapped to the worksheet's direction by the category's `cash_flow`, **unclamped**;
    only an exact-zero net is omitted — see the ledger → worksheet rule)
  - `CsvImportService` — bank CSV parse/mapping/preview/commit with fingerprint dedupe; its
    source-agnostic half (category tiers, both dedupe tiers, the owner-stamped insert) is
    `app/Import/`, shared with bank sync's `App\BankSync\BankSyncer` — see `docs/bank-sync-rules.md`
  - `TrackingCsvService` — tracking-worksheet CSV export/preview/commit (see `docs/csv-import-rules.md` below)
  - `CategoryMatcher` (`app/Support/`) — resolves a foreign category name onto one of the user's,
    backed by the `category_aliases` table; used by both CSV importers. Its guessing half also
    matches by **meaning** (`App\Support\Data\CategorySynonyms`), which is the only tier that can
    reach `Restaurants` → `Dining Out`; see the concept rule in `docs/csv-import-rules.md` before
    adding a synonym, in particular why an ambiguous word is left out and why a tie falls through
  - `CategoryRuleMatcher` (`app/Support/`) — the user's own payee rules (`category_rules`): "if the
    payee or memo contains X, it's Y", literal case-insensitive containment, first match in
    `sort_order` wins. Authored from Settings → Import Memory **and** from a per-row button on the
    ledger import preview; see the category rule tier and authoring-from-the-preview rules in
    `docs/csv-import-rules.md`
  - `TransactionClassifier` (`app/Support/`) — the tier below that one and below the user's own
    payee rules: guesses a category from the **payee** for a file with no category column, which is
    most bank exports. Two sources — the user's own past decisions on that merchant, then a bundled
    merchant table (`App\Support\Data\MerchantLexicon`, generated, MIT-attributed, synthetic) read
    through `MerchantNormalizer`. Its answers are **always suggestions**, resolved onto the user's
    categories through the same alias tier every other foreign name uses. Its seventeen labels
    (`App\Enums\MerchantLabel`) are **one synthetic dataset's vocabulary, not a published
    standard** — which is why the budget-side pool is anchored to COICOP 2018 instead and named
    independently, and why the only thing binding the two is a coverage test rather than agreement.
    See the merchant-category and bundled-merchant-data rules in `docs/csv-import-rules.md`
  - `BudgetVarianceService` — per-cell tracking-vs-budget deviation (see the budget-variance rule in `docs/tracking-worksheet-rules.md` below)
  - `PaymentCapacityService` — *how much could this person pay each month*, as five tiers on
    `App\Support\PaymentCapacity`: `committed` (a floor), `debtBudget`, `unallocated`, then the
    savings stock in two — what is past every goal's target, and what a goal is still counting on.
    The first three are flows and the last is one **stock** split at the target line, which is why
    the tier test takes a month count and why the split is drawn per goal on `SavingsGoal`.
    A **budget-layer** service consumed by the debt advisor rather than owned by it,
    and a missing tier is null-with-a-reason, never zero. Two consumers, two floors:
    `forContributions()` reads `committed` as **zero** (contributing nothing is always available),
    so its lowest band is the whole of what the linked budget line carries rather than headroom
    above a minimum. See the payment-capacity rule in `docs/debt-rules.md` and the shared-capacity
    rule in `docs/retirement-rules.md`
  - `PaymentAxis` — "what would paying $X/mo buy?", sampled as a real projection at every point:
    the grid, one series per course, the funding bands, the markers. Runs transient plans through
    `DebtPlanProjector`, and its floor is the calculator's own committed figure rather than the
    `minimum_payment` column. Serves **both** the offer analyzer (the ticked balances, two courses,
    an offer) and the Overview's "What would paying more buy me?" card (every debt, one course, no offer),
    whose top is set by what the reader could plausibly pay rather than by what the debts could
    absorb — the reach is not the cap. That two-surface split is what makes
    "one engine" structural rather than a convention. See the payment-axis rule in
    `docs/debt-rules.md`
  - `OfferAnalyzer` — the offer half on top of it: the 2×2, the fee and payment arithmetic, the
    best affordable move, the verdict, and the same offer against each debt you did *not* tick. One
    offer may move **several** balances — `sources`, `BalanceTransfer`'s own list spelling — with one
    fee charged on the aggregate onto one new card, and a lump sum apportioned across them in the
    plan's own payment order. See the transfer-analyzer and payment-axis rules in
    `docs/debt-rules.md`, in particular why "scoped to one debt" was the wrong statement of a rule
    that still holds
- **Front-end mechanics** live in `docs/frontend-rules.md` — read it before changing anything under
  `resources/`: the modal-form contract and scroll lock, note popovers, the
  account-number hint, autosaving money cells, confirm handoff, category pickers, frozen columns,
  sticky headers, grid zoom and the ledger's responsive column ladder. Every one of them records a
  simpler implementation that was tried and failed — read the paragraph before simplifying.
- **Wide-grid rule**: `<main>` in `layouts/app.blade.php` is still the one place page width is
  decided, and `@yield('main-class', 'container')` is how a page opts out rather than a second place
  that caps. Three ceilings, all composed on `container-fluid` so the gutters stay Bootstrap's:
  `.container-grid` (1800px) for a page that is a grid and little else — worksheet and import
  preview; `.container-cards` (1400px) for a surface where the grid shares its width with cards
  that do not want it (the insurance tabs, and the budget report since its rework into charts plus
  a per-year table); and `.container-columns` for a table whose constraint is
  column *count* — full viewport below `lg`, then `.container`'s own stock 960/1140/1320 above,
  because past that a wider box only stretches the auto-sized text columns (the ledger). None is
  fully fluid: past ~1800px the worksheet's nineteen columns stop being a table. Below 1400px the first
  two tiers are identical (both are the viewport), which is where the reclaimed space actually
  matters — a tablet in landscape was getting a 720px container out of 1133px.
  The phone rules are **two** blocks and the seam is load-bearing: `down(md)` caps the pinned column
  and takes the worksheet input to its 72px floor, because 576–767px is every phone in *landscape*
  and used to take the un-capped desktop treatment inside a 540px container; `down(sm)` holds
  everything that comes off the *type*, because iOS Safari page-zooms the document when a focused
  field renders under 16px and never zooms back out, and landscape is where the worksheet is edited.
  A short-landscape block (`orientation: landscape` + `max-height: 500px`) unpins the navbar rather
  than shrinking it — its height, the logo box, `body`'s padding-top and `.scroll-anchor` are four
  constants tuned against each other, and static reclaims all 72px instead of 22.
- **Transactions** store signed amounts (inflow +, outflow −) and a sha256 `fingerprint`
  (`date|amount|normalized payee`, maintained on save for manual rows, **frozen at import** for
  imported ones) used for import dedupe, beside a same-amount/nearby-date near-match tier; see the
  dedupe rule in `docs/csv-import-rules.md`. `status`/`source`/
  `external_id`/`imported_at` exist now so a future bank-sync platform needs no schema change.
- **Bulk-edit rule**: `POST /accounts/{account}/transactions/bulk`
  (`TransactionBulkController` → `App\Enums\BulkAction` → `App\Services\TransactionBulkEditor`,
  answering with `App\Support\BulkEditResult`) applies **one** action to a selection — set
  category, rename payee, mark cleared, delete. Three things it records. **The selection is
  resolved to a plain id list before anything else happens**, because there are two modes and
  only one may exist downstream: a ticked list, or `all` plus the page's own filter re-run
  through `LedgerFilter` — the *same seed* `LedgerController::index()` and
  `LedgerExportService` use, which is what makes "the rows written" and "the rows the page
  showed" one sentence rather than two that can drift. That mode cannot widen anything: every
  `LedgerFilter` clause is a `where`, so a hand-built filter naming another user's category
  matches nothing rather than reaching across, and an id from another user or another account
  simply fails to match instead of 404-ing. **Three of the four actions are a single query and
  the fourth must not be**, and the inconsistency *is* the rule: the fingerprint's inputs are
  exactly `date`, `amount` and `payee`, so a query-builder `update()` of `category_id` or
  `status` skips a `saving()` hook that had nothing to recompute — while a rename must reach
  that hook, which rehashes a manual row against its new payee and leaves an imported row frozen
  on the bank's (the dedupe rule); a bare UPDATE gets the manual half wrong with no symptom until
  the next import. Rename is therefore the one `lazyById()` loop.
  Delete partitions instead: transfer legs one at a time through `TransferService` (which
  removes the peer, in whatever account it lives), everything else in one statement — safe
  because `Transaction` registers no `deleting` hook and `transaction_splits` cascades in the
  database. Its `$seen` map is what makes "select everything and delete it" safe on a ledger
  holding an internal transfer, since `transfer_id` is `nullOnDelete` and both legs may be in
  the same selection. And **partial application is the normal case and is always named**: a
  transfer's inflow leg carries no category and a split row's own `category_id` has stopped
  being the operative fact — both already 422 one row at a time — so a batch reports
  "Categorized 47 · skipped 3 (2 transfers, 1 split)" rather than refusing fifty rows over
  three, or applying forty-seven while claiming fifty. Eligibility is expressed as **query
  scopes, not per-row checks**: `isSplit()` is `splits()->exists()`, so asking row by row is
  one query per row. Front-end half is the ledger bulk-edit rule in `docs/frontend-rules.md`.
