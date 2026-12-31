# Architecture

How Finuoso is put together: the stack, the commands, the cross-cutting rules, and an index of
the per-surface rule files. Routes are in `docs/routes.md`, tests in `docs/testing.md`, and the
front-end mechanics in `docs/frontend-rules.md`.

## Project Overview

Finuoso is a personal-finance web app: budget planning, monthly expense tracking, budget reports,
bills and subscriptions, savings goals, a retirement projection calculator, a debt payoff advisor, a
life-insurance needs planner, a health-insurance plan comparison, a giving planner, and a dashboard
that summarizes all of it. It is a Laravel application (rewritten in 2026 from a legacy plain-PHP app).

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
php artisan finuoso:restore-user <email> <file>  # restore an empty account from its JSON export, past the page's 10 MB (--dry-run)
# Backups are a sidecar, not an artisan command — docker/backup/{backup,restore}.sh, baked into
# the finuoso-backup image. `backup.sh --self-test` runs its pure helpers; see docs/backup-rules.md
# Sign-in + invitation walkthrough: docs/user-accounts.md
# Google sign-in setup (Cloud console) + troubleshooting: docs/google-sign-in.md
php artisan finuoso:bank-connect <email>  # claim a bank sync setup token and link its accounts (BANK_SYNC_ENABLED)
php artisan finuoso:bank-sync             # queue due bank connections (--connection=<id> --now runs one inline)
php artisan finuoso:bank-provider <key> <email>  # put one user on a bank sync provider ("default" returns them); --keep-live keeps a retiring provider's users (--dry-run)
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
| `compose.yaml` | base — what `docker compose up` starts in a fresh clone | published images; `release` (migrate) → `app`, `queue`, `scheduler`, `nginx`; SQLite on the `database` volume (WAL + busy timeout, and transactions that take the write lock as they open, so three containers can share one file); the nightly `backup` sidecar, which follows `DB_CONNECTION`; optional `caddy` under the `tls` profile (`deploy/caddy/Caddyfile`) |
| `compose.mysql.yaml` | opt-in | `mysql`, and the backup's MySQL half: its server and its `mysql-backups` volume |

Selected with `COMPOSE_FILE` in the environment's `.env`, which `docker/deploy.sh` reads too
(falling back to the legacy single-file `docker-compose.prod.yml` on a host from before the
layered files). The self-hoster's template is `.env.selfhost.example`; `.env.example`
stays the dev/CI template. A deployment layer (extra edge, logging or resource settings) is another `COMPOSE_FILE` entry. Nothing is
built on a deploy host; images come from GHCR and `docker/deploy.sh` pulls and gates on health.

**Read `docs/backup-rules.md` before changing anything under `docker/backup/`.** Three deployment
facts are load-bearing, and each fails silently: the **domain rule** (each environment needs its own
registrable domain, which keeps WebAuthn RP IDs and cookies apart); `TRUSTED_PROXIES`, which must
name the proxy in front of the app (`.env.selfhost.example`, and the upgrade notes on `*`); and the
**cache-warming split**, where caches are warmed per container in `docker/php/entrypoint.sh`, never
in the one-shot `release` service or the image (the comment there says why).

## Rules by surface

Most of this app's design decisions are recorded as **named rules** — "the credit rule", "the
report-vantage rule" — because each one records a simpler-looking implementation that was tried and
failed. They are grouped by surface so that only what you are working on has to be read. **Read the
relevant file before changing anything it covers**; a rule you have not read is one you are about to
undo.

| File | Covers |
|---|---|
| `docs/budget-planner-rules.md` | year navigation, report vantage, remembered year, Manage Budgets, Budget Remaining, category deletion/onboarding, sub-items (auto-rollup), the budget report and each of its pages, the year-end projection, recurring charges, report export, the first-run setup, the review walk-through, the next-year wizard |
| `docs/bills-rules.md` | Bills & Subscriptions (0.6): a bill is an expectation and never a transaction, due dates worked out from an anchor, the one past date that asks for an answer, pausing and ending, paychecks saved from a deposit |
| `docs/tracking-worksheet-rules.md` | backfill, the tracking rule (and the planner's blank-amount rule), credits, budget variance, summary, live totals, Avg/mo, the tracking start, single-month mode, month actions, ledger→worksheet ghosts, the provisional-figure rule |
| `docs/csv-import-rules.md` | the shared CSV seams, the tracking importer (sign convention, summed, kept and vacated cells), category resolution (rules, concepts, the merchant tier, aliases), remembered layouts, dedupe, importer asymmetry, the ledger export (CSV and QIF) |
| `docs/api-rules.md` | the client API (the mobile app, and the OAuth server MCP shares): why Passport, signing keys, the two-part gate, consent on every sign-in, the consent page's form-action, scopes on every route, the api group, the per-token limiter, the token-endpoint rule, revocation, connections, endpoint shape, the server lookup, Google on an app's sign-in, the review queue, bank review and syncing, budget lines, the edge jails, both envelopes, idempotent capture, the compatibility rule |
| `docs/mcp-rules.md` | the MCP server (0.4): laravel/mcp for the transport but not OAuth, the audience rule, narrowed and bounded self-registration, loopback redirects, the gate, the mcp group, the automated-client policy, the tools rule and each tool's bounds, the prompts rule |
| `docs/transfer-rules.md` | transfers: what the two sides share and what is each side's own, bank records, unlinking, the category side rule, offering to link a card payment recorded in both accounts |
| `docs/bank-sync-rules.md` | bank sync (SimpleFIN and Plaid): the provider contract and its conformance tests, offered vs served, per-user vs app credentials, connect flow and widgets, the Plaid adapter, reconnect and link, secrets and SSRF, linking a feed (first link, handover, import-from, opening balance, feed change), staging and promotion, held review, the uncategorized queue and suggestion review, failures, warnings and the attention mail |
| `docs/debt-rules.md` | the payoff engine, debt plans and actions, plan-payment inheritance, the three tabs, strategy, promo charge dates, the offer analyzer, payoff constraints, the payment axis, the budget and account links, balance freshness, progress, the charge forecast, payment capacity, close-out, debt–savings contact |
| `docs/module-rules.md` | optional tools (0.4.0): the module rule, the two-layer rule (operator offers, user enables), who starts with what, releasing what reads from a tool, adding a module, why the contract is internal |
| `docs/insurance-rules.md` | the three tabs, manage scenarios, insured, active plan, policies, no-coverage baseline, the coverage cliff, the needs formula, the link matrix, retirement as asset or income, year windows, row order, the projected-year rule |
| `docs/health-insurance-rules.md` | comparisons and the copy, tabs + Settings modal, one price, claim order, embedded OOP, accounts, HSA, tax, worst case, verdict, reality check, the curve drivers, what-if events, the simulation, the outlay and per-person charts |
| `docs/giving-rules.md` | the giving tool: causes vs allocations, the year it reads but never writes, the pool recipe, percent of pool, one engine, over-plan is allowed, the budget write, neutral references, copying a year, archiving |
| `docs/savings-goal-rules.md` | goal status, ongoing vs dated, the progress bar, ordering, the pace rule, the balance review, the past-target line, derived targets, the cross-feature sources, close-out, the emergency-fund ladder |
| `docs/asset-rules.md` | a home or car beside its loan: the asset rule (its own record the debt points at), the net-worth-only rule, including property as a reader's choice, typed-and-dated values, the close-out sentence |
| `docs/retirement-rules.md` | the affine basis, strategies, milestones and their timeline, the spend estimate, life stage, the retirement axis, shared capacity |
| `docs/situation-rules.md` | the facts about the person that several tools share: one place, asking for a fact where it is used, *Don't ask*, never said vs no, the birth-date rule |
| `docs/guidance-framework.md` | the rule registry, dormancy, the surfaces, deficit classes, the volume rule, the snapshot cache (bump `CACHE_VERSION` when its shape changes), re-arming, `/guidance`, arrivals (a CTA that opens the fix), the Next Steps carousel |
| `docs/prompt-rules.md` | sign-in prompts (0.4): occasion vs condition, adding one, one per sign-in on the first page, the three answers and why ignoring is not one, the weekly email digest |
| `docs/enactment-rules.md` | follow-ups: the doctrine and emission test, actions not diff rows, what emits nothing, the voice rules, frozen sentences, `/follow-ups`, why `done` stays unreachable, print and Markdown export |
| `docs/explain-rules.md` | "show my math": the narration rule (figures, prose and seams), the three kinds, readable formulas, folding, freshness, what gets no link, the disclosure note |
| `docs/help-rules.md` | the help corpus and its chapters, the needs-analysis wizard: why help is Markdown and unfiltered, the no-invented-layouts rule, seed-never-invent |
| `docs/wizard-rules.md` | the shared guided-flow engine: derived steps, clamping, Back/Next as one action, the hidden step field, carried state, why backfill is not one |
| `docs/status-reporting.md` | the admin status page and `finuoso:status`: counts-never-rows, stock vs flow, people vs visits, the limit watches, the scheduler, the error-alert rule |
| `docs/backup-rules.md` | the nightly dump: SQLite mode, asymmetric encryption, the offsite copy and what its key cannot stop, the restore drill, the empty-dump check, the heartbeat file, blank as the off switch, the two thresholds, rollback |
| **`docs/frontend-rules.md`** | page width, page header and footer, category pickers and category search, narrow-width wrapping (button labels, `.section-head`), chart marker labels, modal forms, scroll lock, note popovers, money cells, frozen columns, sticky headers, grid zoom, ledger columns, list order (dragging) and column sorting, stacked tables, dashboard widget fit |
| `docs/tool-ownership.md` | which files each tool owns, what it reads of the others, the shared files where two branches meet, the platform no tool owns, which pairs of tools can be worked on at once, and each tool's test filter |
| `docs/access-rules.md` | the account-access seam for an operator's package: full or read-only and nothing else, where it is enforced, the exit rule (`finuoso.access.always_open`), `AccountClosing`, the two view slots, why it is not the module contract |
| `docs/user-accounts.md` | sign-in, first-run setup, invitations, the email-change rule, admin 2FA, suspension (by hand and automatic) and the People page, export, restore (the restore rule) and delete, sign-in limits |
| `docs/google-sign-in.md` | Google sign-in: what it needs first, the Cloud console setup, checking it works, and every failure mode |
| `docs/routes.md` | every page and endpoint, with its controller |
| `docs/testing.md` | why the tests need the dev stack, running the PHP and JavaScript suites, MySQL in CI and locally, the Blade lint |
| `docs/fees-examples.md` | sample wording for an operator's own `fees.md`, the Fees section of the terms |
| `docs/upgrade-notes.md` | how a self-hoster upgrades and rolls back, keeping their own compose changes, and what each release needs from them |

Everything below this line is cross-cutting: it applies wherever you are working.

## Architecture

- **Auth** (Laravel Fortify, headless, custom Bootstrap views in `resources/views/auth/`): session
  login at `/login`, invite-only registration (no public /register) after a **first-run `/setup`**
  that creates the administrator behind a code the `release` container prints
  (`App\Support\FirstRunSetup`), optional TOTP 2FA (`Features::twoFactorAuthentication`), Google
  sign-in (Socialite; identities in `social_identities`, linking rules in
  `App\Http\Controllers\Auth\SocialAuthController`) and passkeys (laravel/passkeys, discoverable
  credentials). `docs/user-accounts.md` and `docs/google-sign-in.md` cover setup and every failure
  mode.
  - **Passkeys**: Fortify registers the ceremony routes (`/passkeys/login`, `/user/passkeys`) over
    laravel/passkeys' controllers; there are no app-side ones, and `config/fortify.php` is the
    wiring. **Not:** a `config/passkeys.php`, which Fortify overwrites as it registers. Three
    choices must stay as they are: `relying_party_id` from `WEBAUTHN_ID` (never derived from
    `APP_URL`; see the domain rule above), `allowed_origins` from `WEBAUTHN_ORIGINS`, and the
    feature's `confirmPassword`, whose `password.confirm` is rebound to
    `App\Http\Middleware\RequiresRecentAuthentication`, because a null-password account can never
    confirm a password. `App\Actions\DeletePasskeyWithLockoutGuard` is bound over the package's
    delete action, so the one DELETE endpoint cannot strip an account's last way in. Pinned to
    `^0.3`: the package is pre-1.0, so treat a minor bump as breaking.
  - **Null passwords** (Google- or passkey-only accounts) are guarded at
    `Fortify::authenticateUsing`, at the unlink and remove lockout guards, and in
    `UpdateUserPassword`, which skips the current password when none is set. `bootstrap/app.php`
    rebinds the `password.confirm` alias onto `RequiresRecentAuthentication` for the same reason, so
    the 2FA enrollment routes answer 403 rather than 423, like every other surface it covers.
  - **Apps** sign in through the **client API**: Passport's authorization code + PKCE at `/oauth`,
    endpoints at `/api/v1` behind a bearer token and a per-route scope, off until
    `FINUOSO_API_ENABLED`. The user signs in through the browser, so every path above applies. Read
    `docs/api-rules.md` before touching it.
  - `App\Support\CurrentUser` wraps `auth()->user()`. All app routes sit in one `auth` middleware
    group in `routes/web.php`; console commands authenticate via `Auth::setUser()`; feature tests
    sign in with `$this->signIn()` (tests/TestCase.php). Google and passkeys work only from the
    Docker host via `localhost` until LAN HTTPS lands (see ROADMAP). Auth events are audited to
    `storage/logs/auth.log` (`App\Listeners\LogAuthEvent`).
  - An address changes only through `App\Services\EmailChanger` (the email-change rule in
    `docs/user-accounts.md`). `email` is not in `User`'s `#[Fillable]`, so the account's creators
    set it with `forceCreate`, and it is stored lowercase whoever writes it.
  - New accounts are seeded with **nothing**, no categories, so category onboarding is the
    first-run experience rather than an edge case.
- **Ownership rule**: every domain table carries `user_id`, and models use the `BelongsToUser`
  trait (`scopeForUser`, auto-fill on create). `user_id` is in no `$fillable`, so a
  `Model::create($request->all())` cannot let a caller choose whose row it writes. It is set only by
  the trait's creating hook, or by an explicit `forceFill` in a writer that knows the owner is not
  whoever is signed in (the invite-time `CategorySetInstaller`, `SocialAuthController`,
  `EmailUnsubscribeController`, `TransferService`, `CsvImportService`, `DebtPlanApplier`,
  `ImportLayout::remember`, `CategoryAlias::remember`, `UserDataRestorer`). `MassAssignmentTest` pins it over every model. A null owner needs no
  guard, because `CurrentUser::id()` throws rather than answering null.
- **Suspension rule**: `users.suspended_at` is the operator's lever over an account
  (`/settings/users`, `App\Services\UserSuspender`). `App\Http\Middleware\EnsureNotSuspended` is
  appended to the **`web` group** in `bootstrap/app.php`. **Why:** the `auth` route group is not the
  whole authenticated surface. The passkey ceremony runs on `['web']` with no `auth`, Fortify's own
  routes are outside it, and `/auth/{provider}/callback` writes for a signed-in user from outside
  every group. The passkey path has no other coverage, since the package owns the ceremony and
  `PasskeyVerified` fires too late for a listener to compose a response. **Not:** the `auth` group,
  which breaks the passkey path silently, or global middleware, which adds a user lookup to every
  `/up` poll. The password and Google paths also check for themselves, so the reader is told rather
  than signed in and thrown out, and the password check runs **after** `Hash::check` succeeds, or
  `/login` becomes an oracle for which addresses are suspended. Revoking is always three halves: the
  `sessions` rows, `remember_token` (a remember-me cookie is checked against the column, never a
  session row) and the client API's tokens, all written only by `App\Services\SessionRevoker`. A
  password change, a password reset and *Sign out everywhere else* call it too; the audit line each
  writes is in `docs/user-accounts.md`. The one writer that is not the operator,
  `suspendAutomatically()` (the throttle-strike rule below), refuses administrators outright and
  logs its reason to `auth.log` rather than a column.
- **Admin 2FA rule**: an `is_admin` account must have *confirmed* TOTP before the three
  `can:`-gated groups open (`App\Http\Middleware\RequiresTwoFactorForAdmins`, gated by
  `finuoso.admin.require_two_factor`, default **on**). It **redirects to the enrollment
  card, never 403s** — a 403 on the admin pages of an app whose only administrator has not
  enrolled is a self-inflicted lockout. Order matters: `can:` runs first, so a non-admin
  gets the ordinary 403 rather than being told to enroll for a page they could never reach.
  Deliberately not folded into the gates, which can only answer true/false and would also
  make the `@can` navbar entries vanish. A passkey does not substitute; see
  `docs/user-accounts.md`.
- **Throttle rule**: two kinds of expensive take two instruments. A **button** whose answer is
  costly gets a tight per-user budget (`retirement-simulation`, 6/min). A **page** that is costly to
  draw gets a ceiling loose enough to be invisible to a reader and tight enough to stop a loop
  (`expensive-page`, 20/min, on both Overviews and the offer analyzer). **Not:** a cooldown on a
  page load, which breaks the back button and "change a setting and look again". Both live in
  `config/finuoso.php`'s `limits` block and layer under the 300/min `web` backstop.
  `resources/views/errors/429.blade.php` is what a reader who trips one sees.
- **Throttle-strike rule**: a limiter answers a burst, but none notices an account refused minute
  after minute, and `caddy-abuse` bans by IP, so a script rotating one session across proxy
  addresses slipped between the two. `RecordThrottleStrikes` hands every 429 a signed-in user draws
  to `App\Services\ThrottleStrikes`, and 10 struck minutes of 15 (`finuoso.limits.abuse`) suspends
  the account, mails the operator and logs each address for the `finuoso-abuse` jail.
  Administrators are alerted, never suspended. An assistant connected over MCP is counted per
  *connection*, which a trip disconnects, with no address logged and no owner suspended (the
  automated-client policy in `docs/mcp-rules.md`). It reads the response **status**, not the
  exception, because the simulation limiter throws `HttpResponseException`. It sits on the
  middleware **priority list** ahead of `ThrottleRequests`. **Not:** appending it to the web group,
  where the framework sorted the throttle after `auth` and past it, so it never saw a 429.
- **Row-quota rule**: rates bound nothing over a day, so growth has its own ceiling
  (`App\Support\RowQuota`, `finuoso.limits.rows`), asked from `BelongsToUser`'s creating hook and
  refused as a `ValidationException`. Parked CSV uploads have a 10/min, 20-file ceiling counted
  inside `StagesCsvUploads`, because the preview routes are also re-posted without a file.
- **Login limiter** (`FortifyServiceProvider`): three limits, per email + address, per address, and
  `finuoso.limits.login_per_account_per_hour` (default 30). The last is the only defence against
  one account guessed from many addresses and the only one that alerts anyone. Read "Sign-in
  limits" in `docs/user-accounts.md` before touching its response callback.
- **Page-expired rule**: a form's CSRF token is a snapshot of the session that rendered it, so a
  page left open past `SESSION_LIFETIME` (120m) posts a token nothing matches. The stock 419 page is
  a dead end, so `bootstrap/app.php` turns it into a redirect carrying a `page_expired` flash and the
  old input: guests to `/login`, signed-in users back where they posted from. JSON callers still get
  the 419, which `apiFetch` handles by bouncing to `/login`. Two traps, both silent.
  `Handler::render()` runs `prepareException()` **before** any render callback, and that has already
  turned `TokenMismatchException` into `HttpException(419)`: hint the `HttpException` and gate on the
  status, because a callback hinted on the original class is never reached. And Laravel 13's
  `PreventRequestForgery` clears a request on `Sec-Fetch-Site: same-origin` **before** it compares
  tokens, so over HTTPS (and on localhost) a stale token is never consulted and the sign-in simply
  works. What reaches the handler is plain-http-by-hostname dev, cross-origin posts and non-browser
  clients. That is why `resources/js/session-expiry.js`, the warning raised before a password is
  spent on a dead form, arms itself only where `isSecureContext` is false; warning on HTTPS would
  talk the reader out of a form that was going to work, and the warning disarms itself the day LAN
  HTTPS lands. `partials/page-expired.blade.php` is carried by **both** layouts, since the redirect
  can land anywhere. `PageExpiredTest` and `resources/js/session-expiry.test.js` pin the two halves.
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
  Appearance) picks the planner's grouped order (default) or alphabetical for **every** category
  picker, resolved inside `<x-category-options>` through `CurrentUser::categorySort()` rather than
  passed by its nine callers, for the cash-flow wording rule's reason. It is a column rather than a
  `ViewPreference` key because it is not how one page draws itself, and it reaches pickers only;
  the planner, worksheet and reports keep their grouped rows. It exists mostly for the browser's
  type-ahead, which jumps to the first option starting with the letters typed, in document order.
  Pickers now also filter as you type (the category search rule in `docs/frontend-rules.md`,
  switched off by `FINUOSO_CATEGORY_SEARCH=false`). The order still matters there, since a filter
  keeps it, and wherever the panel stands down.
- **View-preference rule**: how *one page* draws itself lives in `user_settings.view_preferences`,
  a single JSON column behind `App\Support\ViewPreference`. It is the mirror of the remembered-year
  rule: the year is **shared** across the planner, worksheet and report, while these are **scoped to
  one view** and never propagate. They live on the user rather than in `localStorage`, so they
  follow between browsers (the color-mode rule). Adding a toggle is **one line in
  `ViewPreference::KEYS`**, since `PUT /settings/view-preference` and `resources/js/view-prefs.js`
  serve every key. The registry is **typed**: a key's default is its type, so a `bool` declares a
  toggle and an enum case declares a choice whose class is the whitelist (`rule()` derives the
  validation). Reads tolerate having no user, and an unrecognized stored value reads as the default.
  Values are **server-rendered** (a class on `#categoryTable`, a selected `<option>`), so there is
  no before-paint script and no flash, and `view-prefs.js` only carries a change back. A class is
  present exactly when its value is true, which is why CSS reads `#categoryTable:not(.show-groups)`.
  The one server-side writer is `ViewPreference::put()`, typed by the same registry (an enum key takes
  its own enum's case, a toggle a bool); the first-run setup uses it to open the planner per month.
  `debt.axis_plans` is the one key that gates **work**: the controller reads it to decide what to
  compute, so its control carries `data-view-pref-reload`. **Not here:** `<x-grid-zoom>`'s level,
  which measures the screen in front of you, and the budget report's section `<select>` and
  Category by Year cards (`finuoso-report-section`, `finuoso-report-category-cards` in
  `resources/js/budget-report.js`), which record where you were reading; a category id also has no
  default to type it by. Both restore through a validate-before-trusting read, so a stale value
  falls back to the server's choice. **Not:** a figure that is costly to compute and cannot be
  composed in the browser, such as the retirement Monte Carlo fan, which is a button whose answer
  clears when an input moves (the Monte Carlo rule in `docs/retirement-rules.md`).
- **Color mode rule**: the preference (`system`/`light`/`dark`) lives on the user, not in
  `localStorage`, so it follows them between browsers. `partials/theme-boot.blade.php` (included by
  both layouts) renders it onto `<html data-theme-pref>` and resolves `data-bs-theme` before first
  paint; `resources/js/theme.js` reads that attribute and must keep the same resolution order — the
  boot script cannot import it, which is the whole reason the logic is duplicated. `localStorage` is
  now only a mirror, for guests and cached pages. The navbar toggle is two-state (it saves via
  `apiFetch` to `settings.appearance.update`); `system` is reachable only from the Appearance tab.
  Density is a plain server-rendered `<body data-density>` with one SCSS block — no JS.
- **Reader's-day rule**: "today" on any page is the reader's, asked of `App\Support\UserClock`, never of
  `today()` or `now()->year`. `app.timezone` is UTC and stays UTC, since every stored timestamp is read
  in it, so the server's day turns over in the late afternoon or evening for a reader in the Americas and
  took their month and year with it. `user_settings.timezone` holds the zone: the browser reports it once
  while the column is null (`resources/js/timezone.js`, `PUT /settings/timezone`, which only fills a blank
  so a trip abroad moves nobody's month end), Settings → General changes it, and null reads as UTC.
  - **`today()` is the reader's calendar day as an *app-zone* midnight.** `date` columns cast to an
    app-zone midnight, so it compares with them directly. **Not:** `Carbon::today($zone)`, whose New York
    midnight is 05:00 UTC, which makes a promo ending today read as already over.
  - **An instant stays an instant.** Expiries, cool-downs and "untouched for four months" keep `now()`.
    To print one use `UserClock::local()`; for the day it fell on, `UserClock::day()`. Never either on a
    `date` column, which has no time to convert and would move back a day.
  - **Never write a localized Carbon to a column**: Eloquent stores its wall-clock digits as if they
    were UTC. `GuidanceEvaluator` hands the cadence the reader's clock and its rows the app's for this
    reason, and `DebtPlanApplier` takes `applied_at` before it takes the reader's day.
  - **Left on the server's clock on purpose**: the status page, backups, alerts and other operator
    surfaces (they print "UTC"), and bank sync's windows and posted dates (ROADMAP says why).
  - `ReaderTimezoneTest` fails on any new server-day read in `app/` or `resources/views/`.
- **Landing page rule**: `/` (`SettingsController::home`) is the single post-authentication
  destination — `config('fortify.home')`, the Socialite callback, the passkey login script, and
  `RedirectIfAuthenticated::redirectUsing()` in `FortifyServiceProvider` all point at it rather than
  a fixed page, and it resolves the user's choice from `config('finuoso.landing_pages')`. A stored
  key that no longer exists, or one whose page the user has turned off, falls back to the dashboard
  (`UserSetting::landingRoute()`). **The one exception is an account's very first page**: accepting
  an invitation (by password or Google) and claiming `/setup` go straight to the first-run setup,
  since the account was created a moment ago and has no categories. Only that once; every later
  sign-in lands here, so someone who wants to look around first is never pulled back. **Not:**
  sending an empty account to the setup on every sign-in, and **not** leaving it to the Next Steps
  card, which was one card among four on a dashboard the invitation email had promised a guided
  setup instead of.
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
- **Outbound mail**: `log` in dev, Resend in production (`MAIL_MAILER=resend`). Every user-facing
  send is queued so no request blocks on the provider: `App\Mail\InvitationMail` (`ShouldQueue`),
  and `App\Notifications\ResetPasswordNotification`, a subclass because the framework's
  `ResetPassword` is not queued, wired through `User::sendPasswordResetNotification`. Templates are
  markdown mailables in `resources/views/emails/`. The one deliberate exception is
  `finuoso:mail-test`, which sends `App\Mail\TestMail` synchronously so operators see transport
  errors in the console, not in `failed_jobs`. The other senders are the bank attention mail (the
  attention-mail rule in `docs/bank-sync-rules.md`) and the weekly digest (`docs/prompt-rules.md`).
  **Release notes** are the one broadcast: `docker/deploy.sh` runs `finuoso:announce-release` after
  the health gate, mailing `App\Mail\ReleaseNotesMail` with this version's `about.changelog` notes.
  That config entry holds the latest release only. The history is `CHANGELOG.md`, which About links
  and does not print, and `ChangelogTest` keeps the two in step.
  `release_announcements.version` is unique, which makes a redeploy or a rollback inert.
  `ANNOUNCE_RELEASES` gates it, and the gate being off must never write that row, or turning it on
  later would send nothing. The opt-out is `user_settings.release_emails`, a column rather than a
  `ViewPreference` key, and kept apart from `guidance.enabled`. Recipients are selected with
  `whereDoesntHave`, since most users have no settings row and the default is opt-in. A honey
  account (`ALERT_HONEY_EMAILS`) is left out by address, never opted out by a settings row: nobody
  can sign in as it, and its address must appear in no mail. The weekly digest does the same.
- **Unsubscribe rule**: every email a user can stop (`App\Enums\EmailList`: release notes, the
  digest, the bank attention mail) ends with a one-click link that turns off **that email's**
  column and nothing else, and Settings → General beneath it in smaller type as the place to turn
  it back on (the `<x-mail::opt-out>` component, `resources/views/vendor/mail/{html,text}/`). The
  link is a signed URL that never expires, signed **relative** to the site and made absolute after,
  so a proxy reaching the app as plain http cannot fail a link signed as https; `APP_PREVIOUS_KEYS`
  keeps links alive across a key rotation. The mailable takes the finished link as a string, not
  the user, for the digest's reason, and sends RFC 8058's `List-Unsubscribe` and
  `List-Unsubscribe-Post` so the reader's mail client offers its own button.
  `EmailUnsubscribeController` needs no sign-in and checks the signature itself, so a bad link
  gets a page pointing at Settings rather than a 403. **Opening the link writes nothing.** The GET
  draws a page with one button, and the POST is the write, with Resubscribe beside it for a
  mistaken click. **Why:** Outlook's Safe Links, Gmail's prefetch and corporate scanners open every
  link in a message, so an unsubscribe on GET would quietly turn the email off for every reader
  behind one. A mail client's one-click POST is safe because no scanner sends it, and it carries
  no session to take a token from, so `email/unsubscribe/*` is exempt from the CSRF check in
  `bootstrap/app.php`. **Not:** a link to Settings alone, which made a signed-out reader sign in
  to stop an email.
- **Money** is `DECIMAL(12,2)` with `decimal:2` casts; aggregate in SQL (`SUM`), format with the
  `<x-money>` Blade component (`Number::currency`) — in whole dollars on the dashboard, see the
  widget fit rule in `docs/frontend-rules.md`. Its *plain* form — data attributes, CSV cells, JSON
  payloads, never anything a page prints — goes through `App\Support\Money::plain()`, which
  rounds before formatting and adds `0.0` so `-0.0` folds. That matters because the worksheet
  compares two producers' figures **as strings** (see the ledger → worksheet rule); it is the PHP
  mirror of `round2()`'s `|| 0` in `tracking-totals.js`.
- **Day-range rule**: a span of days on a `date` column is asked for with
  `App\Support\DayRange::between()`, and a single day with `on()`. **Why:** SQLite stores the column as
  text with a time on the end, so `<=` or `whereBetween` against a plain `Y-m-d` string leaves out the
  last day, and `=` matches nothing. The worksheet lost December 31 and every running balance could
  slip at a page break, on SQLite only, which is what a self-hosted install runs by default. A plain
  day is safe with `>=` and `<`. **Not:** `whereDate`, which wraps the column in a function and gives
  up its index on the ledger. `DayRangeTest` covers the readers.
- **Years** are plain small integers clamped by `App\Support\YearParam` (1900 … current+2).
- **Services** hold the domain logic and are unit-tested. Most live in `app/Services/`; the
  others are named by namespace. One line each here. The rules live in the doc named.

  | Service | What it answers | Rules |
  |---|---|---|
  | `YearNavigationService` | which budget years exist; copy a year (with its items), start a blank one | `budget-planner-rules.md` |
  | `BudgetSummaryService` | grouped budget totals; year-to-date budget vs actual, prorated by month | `budget-planner-rules.md` |
  | `BudgetByMonth` | what each line's budget is in each month: bills where they fall due, the rest spread evenly. Everything that judges a month asks it | `budget-planner-rules.md` (budget by month) |
  | `BudgetVarianceService` | how far each worksheet cell is from its budget | `tracking-worksheet-rules.md` |
  | `TransactionSummaryService` | the ledger rolled up to category × month, signed by cash flow and unclamped | `tracking-worksheet-rules.md` (ledger → worksheet) |
  | `PaymentCapacityService` | how much this person could pay each month, as five tiers; a missing tier is null with a reason, never zero | `debt-rules.md` (payment capacity), `retirement-rules.md` (shared capacity) |
  | `RetirementProjector` | growth per account, the `simulate()` drawdown, the `basis()` affine series, `lifeStage()`. `outlook()` is the one place the app asks whether the money lasts. `monthsToRetirement()`, `valueAt()` and `retirementYear()` are what `InsuranceNeedsProjector` reaches through: do not change them | `retirement-rules.md` |
  | `RetirementAxis` | what contributing $C and spending $W would buy, factored so both sliders compose live; `courses()` defines a course | `retirement-rules.md` (affine basis, retirement axis) |
  | `RetirementMonteCarlo` | one course through a thousand `simulate()` walks, as a percentile fan; a button, never a preference | `retirement-rules.md` (Monte Carlo) |
  | `app/Retirement/` | the milestone registry and `ProjectionState`; every handler operation must be affine | `retirement-rules.md` (milestones, timeline) |
  | `RetirementStrategyApplier` | `preview()` and `apply()` for a strategy; `spreadContribution()` also serves the model commit | `retirement-rules.md` |
  | `MarketAssumptions`, `AssetClass`, `Glidepath` | what a stocks/bonds/cash mix earns, how much it bounces, how it moves as retirement nears. Bundled, dated and cited, never fetched | `retirement-rules.md` (allocation) |
  | `RetirementSpendEstimator` | what retirement will cost, seeded from tracked spend, then the budget, then category groups | `retirement-rules.md` (spend) |
  | `RetirementBudgetReconciler` | the budget's contributions against the accounts'; an unlinked account is left out | `retirement-rules.md` (shared capacity) |
  | `DebtPayoffCalculator` | the month-by-month avalanche/snowball walk, with promos, balance targets, pay-by dates, rollover and the cascade gate. Query-free | `debt-rules.md` |
  | `DebtPlanApplier` | writes a plan's month-0 moves and settings onto the real debts | `debt-rules.md` (debt plans) |
  | `CardChargeObserver` | what a linked card is still taking on each month; the only thing that reads transactions for a debt | `debt-rules.md` (charge forecast) |
  | `PaymentAxis` | what paying $X a month would buy, a real projection at every point; serves the offer analyzer and the Overview | `debt-rules.md` (payment axis) |
  | `OfferAnalyzer` | a transfer or consolidation offer over one or more balances, and the verdict | `debt-rules.md` (transfer analyzer) |
  | `GoalBudgetReconciler` | a goal's funding line against what the goals on it need a month; an unlinked goal is left out | `savings-goal-rules.md` (funding line) |
  | `CloseoutService` | finishing a goal and closing out a debt, often in one act; a moment, not a link | `savings-goal-rules.md`, `debt-rules.md` (close-out) |
  | `StaleFigureReview` | which stored figures have gone quiet; shared by `/balances` and `debt-balances-stale` | `debt-rules.md` (balance freshness) |
  | `InsuranceNeedsProjector` | the life-insurance need in every year, each one a candidate death year | `insurance-rules.md` |
  | `HealthPlanCostCalculator` | a health plan's year at each care level and in the worst case; query-free, `prepare()` once and `run()` many times | `health-insurance-rules.md` |
  | `TransferService` | a transfer as two cross-linked transactions (`transfer_id`) that share an amount, with one optional category on the side that counts it right | `transfer-rules.md` |
  | `CardPaymentPairing` | which two rows look like one payment to a card, offered in the ledger's review and never applied | `transfer-rules.md` |
  | `CsvImportService` | bank CSV parse, mapping, preview and commit; its source-agnostic half is `app/Import/`, shared with bank sync | `csv-import-rules.md`, `bank-sync-rules.md` |
  | `LedgerRuleService` | what a payee rule written from the ledger would claim in the account, and saving it with the rows it files | `csv-import-rules.md` (ledger-rule rule) |
  | `TrackingCsvService` | worksheet CSV export and import | `csv-import-rules.md` |
  | `App\Support\CategoryMatcher` | a foreign category name onto one of the user's: aliases, then names, then meaning | `csv-import-rules.md` (concept) |
  | `App\Support\CategoryRuleMatcher` | the user's own payee rules; the first match in `sort_order` wins | `csv-import-rules.md` (category rule tier) |
  | `App\Support\TransactionClassifier` | a category guessed from the payee, always a suggestion; its labels are one dataset's vocabulary, not a standard | `csv-import-rules.md` (merchant category) |

- **Transactions** store signed amounts (inflow +, outflow −) and a sha256 `fingerprint`
  (`date|amount|normalized payee`, maintained on save for manual rows, **frozen at import** for
  imported ones) used for import dedupe, beside a same-amount/nearby-date near-match tier; see the
  dedupe rule in `docs/csv-import-rules.md`. `status`/`source`/
  `external_id`/`imported_at` exist now so a future bank-sync platform needs no schema change.
- **Bulk-edit rule**: `POST /accounts/{account}/transactions/bulk` (`TransactionBulkController` →
  `App\Enums\BulkAction` → `App\Services\TransactionBulkEditor`, answering with
  `App\Support\BulkEditResult`) applies **one** action to a selection: set category, rename payee,
  mark cleared, delete. The front-end half is the ledger bulk-edit rule in `docs/frontend-rules.md`.
  - **The selection becomes a plain id list first.** It is either the ticked rows, or `all` plus the
    page's filter re-run through `LedgerFilter`, the same seed `LedgerController::index()` and
    `LedgerExportService` use, so the rows written are the rows the page showed. Every
    `LedgerFilter` clause is a `where`, so a forged filter or another user's id matches nothing
    rather than reaching across.
  - **Three actions are one query; rename must not be.** The fingerprint hashes `date`, `amount` and
    `payee`, so an `update()` of `category_id` or `status` skips a `saving()` hook with nothing to
    recompute, while a rename must reach it: it rehashes a manual row and leaves an imported row
    frozen on the bank's payee (the dedupe rule). Rename is therefore the one `lazyById()` loop.
    A transfer's category goes through `TransferService` too, which picks the side. Delete removes
    transfer legs one at a time through it, taking the peer with them unless a bank or a file
    recorded either side, and everything else in one statement. That skips `Transaction`'s `deleting`
    hook, so the batch asks `OpeningBalance::release()` for what the hook does (the opening-balance rule
    in `docs/bank-sync-rules.md`); `transaction_splits` cascades in the database. Its `$seen` map keeps a
    selection holding both legs of one transfer safe, since `transfer_id` is `nullOnDelete`.
  - **Partial application is normal and always named.** A transfer's receiving side is
    left out of a category batch (`docs/transfer-rules.md`), and a split row's own `category_id` is no longer the operative fact, so a batch reports
    "Categorized 47 · skipped 3 (2 transfers, 1 split)" rather than refusing fifty rows over three.
    Eligibility is a **query scope**, not a per-row check, since `isSplit()` is a query per row.
