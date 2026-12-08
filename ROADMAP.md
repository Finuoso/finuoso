# Roadmap

Planned enhancements that have been discussed and agreed on, but not yet built.
Items here should be checked before proposing new work in the same area.

Finuoso is open source (AGPL-3.0). Read `CONTRIBUTING.md` before proposing work.

## Observability (follow-ups to operator status reporting shipped 2026-09-12)

The admin page at `/settings/status`, `php artisan finuoso:status`, the daily snapshot, the
operator digest and — since 2026-09 — the Backups panel and its dead-man's switch are all
built; see `docs/status-reporting.md` and `docs/backup-rules.md` before proposing anything
here, in particular the counts-never-rows rule and the reasons a per-user daily hash table
and a `users.last_seen_on` column were both rejected. What that pass deliberately left out,
ranked by value per unit of cost on a 2 GB / 1 vCPU Linode:

- **Linode's own monitoring and alert thresholds** — free, already in Cloud Manager, covers
  CPU, disk I/O and network with email alerts. This is the zero-cost answer to "is load
  climbing", and the reason host metrics were cheap to leave out of the status page. Set it
  up before building anything else in this section. Steps: the hosting operator's upgrade notes, 0.2.4.
- **Switch production `LOG_STACK` from `single` to `daily`.** One `.env` line.
  `laravel.log` is unbounded in production today; only Docker's json-file cap and 50 GB of
  disk stand between it and a full volume. The `auth` channel already rotates (host
  logrotate, 90 days) — this is the other one. Steps: the hosting operator's upgrade notes, 0.2.4.
- **MySQL slow query log** (`slow_query_log=ON`, `long_query_time=1`). Works with
  `performance_schema` off, which is how production runs, and costs almost nothing. It is
  the only way to find *which* query starts hurting once the working set outgrows the 256M
  buffer pool — the limit the status page already counts down to. Steps:
  the hosting operator's upgrade notes, 0.2.4.
- **Error tracking.** Sentry/Bugsnag/GlitchTip is the industry default and the wrong size
  here. The proportionate version is an `AlertOnError` listener mailing `ALERT_EMAIL` with
  the same `Cache::add` cooldown `AlertOnAuthAnomaly` already uses — no new service, no new
  dependency, and it reuses a pattern this repo has twice. Nothing reads `laravel.log`
  today.
- **A public status page.** Upptime runs free on GitHub Actions off the same `/up` probe.
  Worth it once there are users who would otherwise email during an outage — which is a
  reason to revisit it with public registration, not before.
- **Privacy-respecting product analytics.** Plausible/Umami/Fathom are the cookieless
  options; for an app holding complete financial histories the defensible version is
  server-side aggregate route counters, reusing the exact `(date, kind, total)` shape
  `auth_event_counts` already has. Read the counts-never-rows rule first — the same
  reasoning applies and the same alternatives are still wrong.
- **Prometheus + Grafana + node/mysqld exporters** — the full picture, and the wrong trade
  at this size: several hundred MB of RAM on a 2 GB box, plus its own attack surface to
  secure. **Netdata** (one agent, ~150 MB, good defaults) is the realistic middle if
  dashboards ever become necessary. Do not reach for either while Linode's own graphs and
  the status page cover the questions actually being asked.
- **Falco runtime detection** — the tripwires shipped 2026-09-23 (the hosting operator's tripwire notes)
  watch the host, the Docker events stream and the honey account. None of them can see what
  happens *inside* a container between execs. Falco (eBPF, with falcosidekick → the same ntfy
  topic) can, trimmed to the rules that mean compromise: a shell spawned in `app` or `mysql`,
  a write under a binary directory, an outbound connection from `mysql`, a read of
  `/etc/shadow`. About 100–150 MB and a round of rule tuning. **Trigger:** the 4 GB resize
  that the test environment needs anyway. Before then it competes with mysqld for a box whose
  container ceilings already add up to more than 2 GB.
- **Off-host log shipping** of `auth.log` and the SSH journal, so an intruder with root can't
  rewrite the history. Better Stack, Grafana Cloud and Axiom all have free tiers that are
  enough. Deferred on privacy rather than cost: `auth.log` carries users' addresses and IPs,
  so this adds a processor `resources/legal/privacy.md` must name. The tripwires' push channel
  was designed specifically not to need that. Revisit together with the policy's next edit.
- **Synthetic transaction monitoring** — a scripted sign-in and page load, beyond a bare
  uptime ping. The `verify` skill's Chromium already does most of this; what is missing is
  somewhere to run it on a schedule and somewhere to report to.
- **Free-disk reporting from the backup sidecar.** `docs/status-reporting.md` records the
  absence of a days-until-disk-full figure as a decision, partly because the app container
  cannot see the MySQL volume. The backup sidecar can, and already writes a heartbeat the
  status page reads — so one `disk_free_bytes` field would supply it. Worth having on a 50 GB
  box that keeps every tagged image, but it overturns that paragraph, so do it as an amendment
  to that rule rather than as a field quietly appearing in a JSON blob.
- **Narrow the restore drill's MySQL credentials.** The `backup` service carries
  `DB_ROOT_PASSWORD` so the weekly drill can `CREATE`/`DROP DATABASE`. A dedicated user
  scoped to `<db>_drill` would be narrower; it needs a manual `GRANT` on an existing
  deployment, since MySQL's init scripts only run on a fresh data directory. Tracked in
  the hosting operator's hardening checklist.

## Authentication / multi-user (follow-ups to the v1 shipped 2026-07)

Fortify auth, invitations, TOTP 2FA, Google sign-in, and passkeys are built (passkeys on
`laravel/passkeys` since 2026-08-05, replacing the archived `laragear/webauthn`).
the hosting operator's hardening checklist holds the full pre-public checklist; the headline items:

- ~~**Changing an account's email address**~~ — **built 2026-12-07** as Settings → Security's
  Email address card, confirmed from the new inbox (the email-change rule in
  `docs/user-accounts.md`). Two things found while building it, fixed separately:
  - ~~**`/setup` stores the administrator's address as typed.**~~ — **fixed 2026-12-07**, on
    `0.3.x` too. Worse than first logged: Fortify lowercases what is typed at `/login` and on
    Forgot password, so on SQLite such an owner could neither sign in with a password nor get a
    reset link. `User` now stores every address lowercase, `/setup` lowercases before validating,
    the console lookups lowercase their argument, and a migration lowercased existing rows (the
    addresses-are-lowercase rule in `docs/user-accounts.md`).
  - ~~**`email` is still in `User`'s `#[Fillable]`.**~~ — **fixed 2026-12-07** (master only, as
    hardening). The three creators use `forceCreate`, the seeders too, and `MassAssignmentTest`
    pins it beside `suspended_at`/`is_admin`.
- ~~**The self-host template's blank passkey secret**~~ — **done 2026-12-06** on `0.3.x`. A
  blank `PASSKEYS_USER_HANDLE_SECRET=` does not fall back to `APP_KEY`: `env()` reads it as `''`,
  so the handles are HMAC'd under an empty key — stable, but not opaque. The templates and README
  said so from 2026-11-13; the key check now says so too (`KeyHealth::$passkeyHandleSecretBlank`,
  a Watch on the status page and in `finuoso:status`). It only *advises*: a self-hoster who already
  registered passkeys under `''` must keep it, so `config/passkeys.php` is deliberately unchanged.
- **mkcert LAN HTTPS** (agreed 2026-07-13) — Google sign-in and passkeys only work
  from a browser on the Docker host (`localhost` is a secure context / allowed OAuth
  redirect; plain-http LAN IPs are not). mkcert CA + nginx TLS + LAN hostname +
  https redirect URI in Google Cloud console unblocks other LAN machines.
- ~~**Account deletion + data export**~~ — **done 2026-09-20** as Settings → Your data
  (`UserDataController`, `App\Support\UserDataManifest`, `App\Services\UserDataExportService`,
  `App\Services\UserAccountDeleter`). Two export formats over one manifest, every column
  declared and test-enforced, records linked by export-local **refs** rather than database ids
  (reworked 2026-09-23). See the entry in the hosting operator's hardening checklist for the four things a delete
  cascade cannot reach and the two records that deliberately outlive the account.
- **Import from a Finuoso export** (agreed 2026-09-23) — the JSON export (`format:
  finuoso-export`, `format_version` 1) was reshaped so it can rebuild an account, but nothing
  reads it back yet. What the importer owes: check `format`/`format_version` first; create
  rows section by section, then resolve refs in a second pass (they point forwards as well as
  back, e.g. a goal's `target_derivation` names debts, and a transfer's two legs name each
  other); rename each ref key back to its column (`category` → `category_id`, `debts` →
  `debt_ids`, including inside JSON params); **recompute** what the export deliberately omits
  as derived (`alias_key`, `import_layouts.signature`, a manual transaction's fingerprint)
  while **keeping** an imported row's carried fingerprint, which cannot be recomputed after a
  rename; and **never** set `is_admin`, 2FA or a social identity from the file (the file has
  no such fields, and a hand-edited one must not be able to add them). It must go through the
  row-quota rule and `user_id`'s two sanctioned writers like any other bulk writer. An
  undecided question is whether it restores into an empty account only (simple) or merges.
- **Welcome tour / richer onboarding** — sign-up now seeds nothing at all, and the
  **Set up categories** modal is the first-run experience (shipped 2026-08-05, see the
  category-onboarding rule in `docs/budget-planner-rules.md`). Every page renders safely with zero data.
  **User-facing documentation shipped 2026-09-13** — `/help` over a Markdown corpus in
  `resources/help` (read in chapters since 2026-09-23), a guided setup for the
  life-insurance needs analysis, and `GuidanceRule::helpKey()` putting a "What is this?" beside
  a nudge on all three of its surfaces. See `docs/help-rules.md` before adding to any of it.
  What is *still* missing from this entry is the tour proper: nothing greets a brand-new account
  with "here is the shape of the app", and `getting-started.md` is a page they have to go and
  find. The cheapest honest version is probably a `helpKey()` on the one non-dismissible rule
  plus a link from the setup modal, not a step-through overlay. The greeting half now exists as
  the `welcome` sign-in prompt (2026-11-28, behind `FINUOSO_PROMPTS_ENABLED`; see "Prompts and
  wizards" below), and since 2026-11-29 it opens the step-by-step first-run setup for an account
  with no categories.
  Guidance past that first step shipped 2026-08-12 as the **guidance framework**
  (`app/Guidance/`, `user_nudges`, a Next Steps dashboard widget and a landing-page
  banner) — see `docs/guidance-framework.md` before proposing anything here; adding
  a scenario is one rule class plus one registry line. Its own deferrals are below.
  Backfilling the years *before* a user arrived shipped 2026-08-13 as `/backfill` — see the
  backfill rule in `docs/tracking-worksheet-rules.md` and that section's own deferrals below.
  The two follow-ups the setup modal left behind are further down.
- **Categories from an imported file** — the modal's third option is a "Planned"
  placeholder. The machinery half exists: the ledger CSV preview already lists the
  distinct category names in a file (`ImportController::distinctCategories`) and lets
  the user create each one inline via `<x-new-category-modal>`. What is missing is the
  handoff — that flow needs an `Account` first and is gated by `accounts-enabled`, so
  a category-less user cannot reach it. Either a category-only upload path that stages
  a file (`StagesCsvUploads`) and offers nothing but "create these names", or a guided
  create-account-then-import chain from the modal. The tracking CSV importer is *not*
  the shortcut it looks like: an unresolved name there is an error, by design.
  `/import`, the front door that briefly looked like the home for that handoff, was retired
  2026-09-23 (every door on it existed elsewhere), so the handoff belongs with the setup modal
  or `/backfill`. The blocker itself is unchanged.
- **Additional IdPs (GitHub/Microsoft/Apple)** — drop-in: a Socialite services
  block + an entry in `services.socialite_providers` (identities are stored
  per-provider in `social_identities`).
- **Public registration / a real multi-tenant sign-up story** — `config/fortify.php` has no
  `Features::registration()`, so the only way to create an account is
  `php artisan finuoso:invite` from the console (`docs/user-accounts.md:3`). That invite-only
  model was fine while the product's own direction was single-owner-plus-invitees, but it is not
  a viable onboarding story for a mass release, and should not be treated as a settled/defensible
  constraint going forward. It surfaced while scoping the open-source release, but it is a
  mass-release blocker in its own right. Needs
  an actual decision — public registration vs. a guided multi-tenant onboarding flow — before
  either release; `manage-invitations`/`is_admin` stay either way as how a deployment adds
  trusted co-users on top of whatever the primary sign-up path ends up being.
- **Per-user timezone** — the app has no timezone concept anywhere: `config/app.php` is
  hardcoded `UTC`, there is no `users.timezone` column, and no shared display-conversion helper
  exists. This showed up as the retirement Strategies page's "Applied {date}" badge reading a day
  ahead for a user west of UTC, but the exposure is systemic: every place a `timestamp`/`datetime`
  column is formatted as a bare date shares it — `retirement_strategies.applied_at`
  (`resources/views/retirement/strategies.blade.php`), `debt_plans.applied_at`
  (`resources/views/debts/plans.blade.php`), `enactment_items.applied_at` and that page's own
  `now()`-formatted "printed on" line (`resources/views/enactment/index.blade.php`). Plain `date`
  columns (`due_on`, `target_date`, `promo_ends_on`, `pay_by_date`, transaction `date`) carry no
  time-of-day component and are unaffected. A real fix is a `users.timezone` column (Settings →
  General, browser-detected default) plus one shared formatting helper every timestamp-as-date
  display goes through — not patching the three known sites and leaving the gap open for the
  next one.
- **Shared logins — reviewer and contributor roles** (assessed 2026-11-18; **low priority —
  build only when someone asks for it**, and do not propose it unprompted). A reviewer is a
  second login on one owner's data that can only read; a contributor can edit but cannot invite
  or remove people, export or delete the account, or (ideally) delete plans, scenarios, accounts
  or budget years.
  - **Most of the cost is splitting one identity into two.** Today the signed-in user and the
    data owner are the same person. Ownership already funnels through one seam
    (`CurrentUser::id()`, `BelongsToUser`'s creating hook and its `resolveRouteBinding()`), so
    pointing that at the owner covers most data access. The project is the rest: about 75
    `$request->user()` / `auth()->user()` sites to classify as identity (password, 2FA,
    passkeys, sessions, throttles, suspension, auth log) or data (settings, preferences,
    guidance, row quota), plus the lifecycle (inviting and removing a delegate, the owner
    deleting their account, the data export, keeping delegates off the API). Classifying a site
    wrong means either a data leak or a delegate changing the owner's security. Every later
    feature then has to get the same identity-or-data question right.
  - **Server-side enforcement is the cheap part.** Every write route is non-GET (178 today), so
    one `web`-group middleware refusing POST/PUT/DELETE for a reviewer is a complete backstop,
    with a short allowlist: sign out, the reviewer's own credentials, session keep-alive.
    A contributor is the same middleware with a route-name deny list. "No deletes" by blocking
    the DELETE verb is leaky, because some destruction arrives as POST or PUT (ledger bulk
    delete, resetting or copying over a budget year, the ledger purge). Treat it as a guard
    rail, not a guarantee.
  - **The browser side is already written.** Demo mode's field lock (`resources/js/demo.js` and
    its `body[data-demo]` CSS block) locks every control that would write. Driven by the
    signed-in person's role instead of config, it is a reviewer's UI. It is cosmetic only; the
    middleware is the real protection.
  - **Why not now.** No user needs it yet. The advisor case is covered by the budget report's
    PDF/CSV export and Settings → Your data. The real case is a household member, which needs
    contributor, the expensive half, and raises questions with no answer yet: an audit trail of
    who changed what, and what a delegate can still see after the relationship ends.
  - **If it is ever asked for:** delegates linked to one owner, with `CurrentUser::id()`
    answering the owner and delegates web-only. Ship reviewer first, since it is the only role
    whose enforcement is airtight. Add contributor only if reviewer gets used. Decide up front
    what is shared and what is per person (view preferences, guidance dismissals, the
    remembered year).

## Guidance framework (follow-ups to the v1 shipped 2026-08-12)

`app/Guidance/` (rule registry + eleven rules as of 2026-08-17), `user_nudges`, `GuidanceEvaluator`,
the Next Steps widget and the landing-page banner are in place. The snapshot cache, the `/guidance`
page and the widget cap followed on 2026-08-14 — see `docs/guidance-framework.md`. These were deferred *from* those builds with their reasons, and are listed here
rather than in a handoff doc of their own:

- **The rules themselves** — `docs/guidance-catalog.md` catalogs ~40 candidate rules
  grounded in columns and service return values the app already has, ordered into four
  tranches. It is the menu, and it is now a *partly eaten* one: all of §1 and §2, 5.7, and
  6.1/6.2/6.5 have shipped, so read the catalog's own built markers rather than assuming
  anything in it is free. Read it before proposing a new rule, and note that two of its
  entries are recorded specifically *to be rejected*.
- **One projection per snapshot** — a projector-backed rule runs its own simulation, so a
  cold snapshot pays for thirteen `RetirementProjector::outlook()` calls and two full
  `InsuranceNeedsProjector` passes over every scenario. `docs/guidance-catalog.md` §9 has
  named this since the catalog was written; the insurance batch of 2026-09-08 made it one
  pass larger and is why it is worth writing down here too. `GuidanceEvaluator` already
  memoizes its snapshot per user per request, so the shape exists — what it needs is a
  per-snapshot store a rule can ask for a projection from, and the trap to design around
  is the one the guidance cache rule already describes: a container-scoped memo dies with
  the container in production but **not** in tests, where `RefreshDatabase` hands the next
  test a fresh user with the same id.
- ~~**Email / push nudge channels**~~ — email **built 2026-11-29** as the weekly digest shared
  with sign-in prompts; push waits for Mobile Phase C. See "Prompts and wizards" below. Kept for
  the history.
  (Agreed 2026-08-08, not built.) `GuidanceRule::channels()`
  and `App\Guidance\Channel::Email` already exist and the evaluator already filters on
  `Channel::InApp`, so this is additive rather than a reshape. What it actually costs is deploy
  surface, and less of it than when this was written: the `scheduler` service and
  `routes/console.php`'s schedule exist now (the status snapshot and bank sync run on them). It
  still needs a `finuoso:send-nudges` command on that schedule, a queued digest mailable +
  markdown template (the `InvitationMail` shape), and a per-user opt-out separate from
  `guidance.enabled`, since silencing an inbox and silencing a banner are different asks.
- ~~**The next-year budget wizard**~~ (agreed 2026-08-08) — **built 2026-11-29**; see "Prompts and
  wizards" below.
- **Act in place** (agreed 2026-11-28, not built). This is the step after the arrival rule. A rule
  that has already computed its answer offers it on the nudge itself: "Use $189.50/mo" on
  `debt-charges-unmodelled`, confirmed through a modal (the "offer behind a button" pattern
  `/balances` uses). The reader then never visits the debt modal at all. It needs a per-rule action
  contract (what the offer is, its preview, its write, validated server-side like any form), and it
  would be **guidance's first domain write**. Every write today belongs to a page's own controller,
  and `PUT /guidance/{key}` only answers the nudge. That is why it was split from the arrival build
  rather than folded in. Candidates: the two charge rules (the observation is already in hand), and
  `debt-paid-off` with no goal involved (the close-out's zero-amount path). `FollowThrough`'s
  closing sentence would serve it unchanged.

## Prompts and wizards (0.4, planned 2026-11-28)

The owner's direction: guide users toward success with **(a)** reminders at sign-in, **(b)**
situational guidance, **(c)** proactive email (push once the app exists), and **wizards** for
first-run setup, next-year budgeting and a step-by-step budget review. (b) is the guidance
framework above and stays there. The rest is three primitives sharing one delivery layer, all on
master, since every piece touches files the 0.3.x line shares and prompts must honour modules.

- ~~**Sign-in prompts**~~ — **built 2026-11-28** behind `FINUOSO_PROMPTS_ENABLED`: `app/Prompts/`,
  `user_prompts`, the first-page card and the `welcome` prompt. See `docs/prompt-rules.md`, in
  particular the occasion-vs-condition test. The dashboard's tip tile was considered for
  migration and left alone: it is a sample tile in the widget grid, not a sign-in message.
- ~~**The wizard engine**~~ — **built 2026-11-29** as `app/Wizards/` + `resources/views/wizards/`,
  shaped by the needs-analysis setup (moved onto it, its tests untouched) and the budget wizard
  below. `/backfill` turned out not to be a step-through at all and stays as it is. See
  `docs/wizard-rules.md`.
- ~~**The next-year budget wizard**~~ — **built 2026-11-29** at `/budget/manage/plan/{year}`: the
  Add modal's fourth option, reached also from the Planner report's toolbar and `plan-next-year`'s
  CTA. See the next-year wizard rule in `docs/budget-planner-rules.md`. Two deliberate departures
  from the plan above. `CreateBudgetRule` was **not** repointed: it fires for a user with no
  budget for the current year, often a new account with no history to suggest from, and the
  planner's own setup is the better door there. And there is **no seasonal prompt**: "next year
  has no budget" is a condition, so it is guidance by `docs/prompt-rules.md`'s own test.
  The per-section **Use every suggestion / Keep every budget** shortcut was added 2026-11-29. Left
  for later: planning into a year that already exists, which is the Reset Budget question rather
  than this wizard's.
- ~~**Email**~~ — **built 2026-11-29** as the weekly digest, `finuoso:send-digest`, behind
  `FINUOSO_DIGEST_ENABLED`: one email to a reader with no web sign-in for 22 days, read from the
  same guidance snapshot and prompt rows as the app, opt-in per rule or prompt by listing
  `Channel::Email`, mailed once per cadence period or occurrence. The opt-out is
  `user_settings.digest_emails` (named for what it covers, since it carries guidance as well as
  prompts) and the privacy policy says what it sends. See the digest section of
  `docs/prompt-rules.md`. **Push** is still to come, as a third channel added *with* its sender
  in Mobile Phase C, never declared ahead of it. Worth revisiting once there is a real quiet
  reader to watch: which rules list Email (today the four dated ones), and whether `quiet_days`
  (22) is right.
- ~~**Later wizards**~~ — **built 2026-11-29.** The **first-run setup** at `/budget/setup`
  (categories → accounts → a typical month per line), the Set up categories modal's first option
  and the `welcome` prompt's link for an empty account; see the first-run setup rule in
  `docs/budget-planner-rules.md`. The "categories from an imported file" handoff would land as a
  second way to fill its categories screen, and is still blocked on what that entry says. And the
  **budget review walk-through** at `/reports/budget/{year}/walkthrough`, a GET flow that writes
  nothing, from Month in Review's toolbar and the new **`month-review`** prompt (an occasion: a
  tracked month has closed); see the walk-through rule there.
- ~~**An accounts-gated rule**~~ — **done 2026-08-26.** `debt-charges-unmodelled` and
  `debt-charges-drifted` are the first shipped rules with `requiresAccounts() === true`, so the
  registry's filtering is proven by real rules rather than only by `GuidanceEvaluatorTest`'s
  invented ones (`DebtGuidanceTest::test_both_charge_rules_require_accounts`). "Uncleared
  transactions piling up" (catalog 3.1) is still worth building, but no longer as the *first*
  exerciser of that path.
- **A help topic per guidance rule** (2026-09-13) — `GuidanceRule::helpKey()` exists and about
  half the rules name a topic; the rest return null, which is a legitimate answer rather than a
  gap to be closed mechanically. The three named here as next — `DeferredInterestDeadlineRule`,
  `PromoRateEndingRule` and `NoEmployerMatchRule` — **got theirs 2026-10-24** on `0.2.x`
  (`debt-promotional-rates`, `retirement-employer-match`), and three more **on 2026-11-13**:
  `HighAprVersusSavingsRule` (`debt-versus-savings`), `RetirementReturnUnsetRule`
  (`retirement-expected-return`) and `DebtChargesUnmodelledRule` (`debt-ongoing-charges`). What
  remains is the same test applied rule by rule: a rule about a feature a user could plausibly
  meet for the first time in the nudge itself earns a topic, and one about a feature the user is
  demonstrably already using keeps its null — which is why `RetirementContributionHeadroomRule`
  and `RetirementStrategyUnappliedRule`, both about a plan or strategy the user built, were
  passed over in the same batch. `HelpRegistryTest::test_every_guidance_help_key_resolves`
  already covers whatever is added.

- **Unifying the ~24 hand-rolled `alert alert-*` blocks** onto the banner's shape — explicitly
  out of scope for v1. `<x-guidance-banner>` is the app's first reusable banner and is shaped for
  guidance specifically (a severity, a CTA, a dismiss control), so this is a question of what the
  general component looks like, not of retrofitting this one.

## Backfilling history (follow-ups to the v1 shipped 2026-08-13)

`/backfill` (hub + estimate wizard + coherence review + bulk adoption of ledger totals),
`tracking_entries.source`, `App\Support\TrackingCoverage`, `BackfillHistoryRule` and the
budget-plus-tracking union in `YearNavigationService::navigableYears()` are in place — see the
backfill rule in `docs/tracking-worksheet-rules.md`. Deferred *from* that build, with the reasons:

- **QFX / OFX / QIF import** (agreed 2026-08-13, not built) — the big one, and structurally a
  *ledger* feature rather than a worksheet one: these are transaction formats, they need an
  `Account`, and they reach the worksheet only through the bulk adoption that now exists. Note
  that Mint/YNAB/Monarch/Copilot/Empower all export **CSV**, which `CsvImportService` already
  handles with its mapping step, so this is specifically for the Quicken / MS Money / GnuCash
  end of the market. Groundwork already present: `transactions.external_id` (string 100,
  nullable, written by bank sync since 0.3.0 and unique per account) is the natural home for an
  OFX `FITID`, and
  `index(account_id, fingerprint)` already backs dedupe. Costs to expect: `StagesCsvUploads`
  hardcodes `mimes:csv,txt`, a 2 MB cap and a `.csv` extension in the parked filename;
  `CsvImportService`'s `$mapping` is column *indices*, meaningless for a self-describing format
  (it would skip the mapping step the way `TrackingCsvController` does); `DATE_FORMATS` has no
  `YYYYMMDDHHMMSS` (OFX `DTPOSTED`) or QIF `M/d'yy`. OFX 1.x is SGML with unclosed tags and is
  **not** parseable by an XML reader; 2.x and QFX are XML. This would be the *third* consumer of
  the CSV seams — the point `docs/csv-import-rules.md` already names for building a format registry (the
  `app/Dashboard/WidgetRegistry` idiom) rather than a third bespoke service. A third-party OFX
  library would also be the first non-Laravel dependency in `composer.json`, which is a decision
  to take deliberately rather than by accident.
- **A standing outlier rule over already-stored history** — offered alongside the review step and
  declined. The review works because the user is already looking at the number; a rule that
  flags stored history has no such moment, and it produces a false positive every time life
  genuinely changed (a move, a new baby, a paid-off car). Revisit only with real data to tune on.
- **The report caveating an estimated year** — `tracking_entries.source` makes it a query away and
  nothing reads it for that yet. The open question is what it should *say*: a whole-year badge is
  easy but wrong for a year that is half measured, and a per-figure marker is a lot of ink on a
  page that is already dense. Decide it once there is real estimated data to look at.
- **Email nudges for `BackfillHistoryRule`** — no longer blocked: the digest exists
  (2026-11-29), so this is one `channels()` line. Left off on purpose for now; an invitation to
  backfill is not dated the way the four rules that list Email are, and the digest should earn
  trust on those first.

## Interop — the tracker somebody already uses

**The position, agreed 2026-09-04.** Most people who would want the planning half of this app
(retirement, debt payoff, insurance needs) already track their spending somewhere — YNAB, Monarch,
Copilot, a bank export, a spreadsheet — and none of those answer *what does this mean in ten
years*. Finuoso's own tracking layer stays first-class and keeps being built; what is decided is
that **arriving with a year of history should cost minutes, and leaving should be possible**, so
that neither is a reason not to try the planning half. The export direction largely shipped
2026-09-04 (ledger CSV + QIF). Import is the half with work left, and the work is *not* new
formats — it is the repeat cost.

- **A remembered column mapping was the actual gap — shipped 2026-09-07** as `import_layouts`
  (see the remembered-layout rule in `docs/csv-import-rules.md`). It landed in the shape sketched
  here with **one deliberate departure**, worth recording because this section argued the other
  way: the key is `(account_id, signature)`, not the header row alone. Keying on the header row
  alone would have let two institutions that both export `Date,Description,Amount` share one
  answer about which sign means money out, and the account is the only thing that tells those
  files apart. What that costs — a second account at the same bank re-answering — is bought back
  by a second tier that offers another account's layout for the same header row as a *guess*
  rather than applying it, the `resolve()`/`suggest()` split. The changed-header question this
  entry said to settle first is settled by the signature being *in* the key: a changed header is a
  miss, so the fallback is `guessMapping()` and there is no stale row to detect.

- ~~**`guessMapping()` does not know YNAB's words**~~ — **done 2026-10-24** on `0.2.x`:
  `outflow`/`inflow` joined the debit/credit lists, pinned by a test over YNAB's register header
  row. That row was taken from YNAB's documented export, **not yet from a real file**, so the
  caveat below still applies to the first real one that arrives. The category half followed
  **2026-12-06** on `0.3.x`: the guess took the first header *containing* "category", which in that
  row is the combined `Category Group/Category`, and now a header that is exactly `Category` wins.
  The original entry (verified 2026-09-04): The alias lists are
  `'debit' => ['debit', 'withdrawal']` and `'credit' => ['credit', 'deposit']`; YNAB's register
  export names those two columns **Outflow** and **Inflow**. The Debit/Credit *machinery* already
  handles the shape correctly (see the sign-convention rule in `docs/csv-import-rules.md`), so the
  fix is two strings — the cheapest interop win in the app. Do it from **real export files** rather
  than from remembered column names: the first draft of this section stated Monarch's layout from
  memory and got it wrong, and a mapping guess that is confidently wrong is worse than no guess,
  because the preview looks plausible.

- **The onboarding placeholder gains weight.** "Categories from an imported file" is listed under
  Authentication above as the setup modal's Planned third option. Under this position it stops
  being a nicety: if the front door is *bring the file you already have*, that path is the
  first-run experience rather than an alternative to it. Its blocker is unchanged — the flow needs
  an `Account` and is gated by `accounts-enabled`, so a category-less user cannot reach it today.

- **A ledger-less user is not a second-class case.** The accounts-off rule stands: a user with
  Accounts off has nothing to import a transaction file *into*, and the tracking CSV importer is
  not the substitute it looks like (an unresolved category name there is an error, by design). Their
  route in is the worksheet importer plus `/backfill`'s bulk adoption, both of which already exist.
  Any import front door has to answer for both users or it is a door only half the app can use.

- **Bank sync** — **in progress for 0.3.0** (started 2026-10-21, on master behind
  `BANK_SYNC_ENABLED`, while 0.2.x ships from the `0.2.x` line). Rules: `docs/bank-sync-rules.md`.
  Of the four costs this entry used to list, two are settled: the scheduler exists (the status
  snapshot added one) and the first outbound integration was taken on deliberately, as
  **SimpleFIN Bridge** (with **Teller** added since as the hosted instance's second provider, which
  proved the contract portable before the service shut down and the adapter was removed) — the user buys their own access and pastes a setup token, so neither the
  operator nor a self-hoster needs a developer account and the CSP is untouched. Built so far: the
  shared import core (`app/Import/`), the provider contract and registry, the staging tables, the
  sync engine and its queued job and schedule, the SimpleFIN adapter, `finuoso:bank-connect` /
  `finuoso:bank-sync`, the Accounts page's Bank connections card (with the ledger's "Synced from"
  line, the `bank-connection-attention` nudge, a status-page count and a help topic), and the pivot
  machinery — one provider offered per
  environment, the rest drained, ledgers handed over without losing days (the offered-and-served
  and handover rules in `docs/bank-sync-rules.md`). Since 2026-10-25 also: **a widget connect flow
  on the card** (the widget rule — a per-page CSP allowance, a session nonce, and the provider's
  own proof checked before anything is claimed; built for Teller, kept provider-neutral), the
  **privacy disclosure**
  (`resources/legal/privacy.md`, "Who can read a bank credential"), and **`finuoso:rotate-key`**
  with the status page's **key check** (the hosting operator's hardening checklist). Still to build, roughly in order:
  - **Teller: removed, 2026-12.** Never offered — unreachable from 2026-11-14 (a dangling CNAME
    for its script, no answer from its API) and since confirmed shut down. The adapter left the
    tree; its lessons for the next widget provider are the Teller note in `docs/bank-sync-rules.md`.
  - **A next widget provider: Plaid is under evaluation, not committed.** It would reuse the widget
    seam (the Widget connect flow, `CspAllowances`, `WidgetNonces`, `verifyConnect()`,
    `bank-widget.js`) and the pivot machinery. Plaid Link's answer is a short-lived public token
    exchanged server-side, so the exchange, not a signature, would be its `verifyConnect()` proof;
    and it brings an app half (client id and secret) and per-item billing, which is what an
    evaluation has to price.
  - ~~A review inbox for Held rows~~ — **built 2026-11-14** as `/bank-review` (the held-review
    rule): the same one / a different one / dismiss, per row or per ledger. A Dismiss can be
    restored from the page's Dismissed list (2026-11-16), and a pairing from its Paired list
    (0.3.4).
  - **Reconciliation** — cost (3) below still stands and is what the inbox's "match to existing"
    half needs anyway. The provider's reported balance is now stored on `remote_accounts`, which
    is the figure a reconciliation compares the ledger against.
  - **The pending question** (the "Should a *pending* row feed the worksheet?" entry under
    Transaction ledger) — still deferred: pending rows stay in staging by design.
  - **MCC as a category hint** — the Bridge sends an `mcc` per transaction (seen in its demo data,
    not in the protocol spec). The category-rule tier doc already notes an aggregator feed could
    carry one; it would feed `ImportCategoryResolver` beside `category_hint`.
  - **Host cost** — cost (4) below: a sync is one HTTP request and a few hundred rows per
    connection every six hours on the 0.3-CPU queue worker. **First measurement, 2026-11-14**, on
    the dev host against the Bridge's demo data: a *first* sync (90 days, three requests, 340
    rows staged across three accounts) took 1.2 s wall and peaked at 44 MB, nearly all of it the
    framework's own baseline. A routine sync covers ten days and is one request. Still to do on
    the hosted box itself, with real connections, before inviting many users.
  - **A queue worker of its own for bank sync.** Sync jobs share the one `queue` worker with
    outbound mail, so many connections coming due together sit in front of a password reset. Each
    job is bounded (75 s, the timeout note in the failure rule) and a routine sync is about a
    second, so this waits for real volume; it is a host-side compose change (a second
    `queue:work --queue=bank-sync`) plus `onQueue()` on `SyncBankConnection`.
  - ~~**Undo for a wrong "the same one" pairing**~~ — **built for 0.3.4** as the review page's
    collapsed Paired list (`HeldReview::unpair()`): the ledger row gives the bank's id back and the
    bank row returns to Held. See the held-review rule.
  - **Found in the 0.3.0 readiness review (2026-11-16), deferred past it.** None is verified by
    a run; each is from reading the code. *Posted dates are UTC dates*
    (`SimpleFinProvider`'s timestamp conversion, `app.timezone` UTC), so a US evening purchase can
    be dated the next day — the near-match tier holds it rather than doubling it, at the cost of
    more held rows. ~~*Sync now and the first link run inside the web request*~~: since 0.3.4
    an inline fetch past 20 seconds hands the rest to the queue rather than 504ing.
    ~~*The status page counts connections by status only*~~: since 0.3.4 it also counts Active
    connections erroring for over a day. ~~*A non-USD account* is written
    with no warning~~: since 0.3.4 its feed and the link flash say so (still not converted). *Synced rows are never paired as
    transfers*, so a card payment arrives as two uncategorized rows. *The ledger type of a new
    account is guessed from its name.* And the staging walk is one SELECT per transaction, fine at
    340 rows.
  - ~~A **real-token round trip** through the page~~ — **done**, with a Bridge account of the
    maintainer's own: connect, link over a ledger with imported history, clear the review page,
    categorize, reconnect, disconnect. The claim step, which the 2026-11-14 live run's demo Access
    URL could not exercise, first failed in production on 2026-11-18 because the SimpleFIN host
    list had been narrowed to `bridge.` (see the SSRF rule in `docs/bank-sync-rules.md`). It passed
    once the list was back at its default. Linking over imported history on 2026-11-19 is what
    produced the start-date choice for a first feed into an existing ledger. Reconnect and
    disconnect were signed off on 2026-11-30.

  The original costs, for the two still open: (3) **reconciliation does not exist** (see the
  Transaction ledger section, where gating inline edits is already blocked on it), and a sync that
  writes rows the user has no way to reconcile is worse than no sync — which is why flagged rows
  are held rather than written; (4) a recurring per-item cost against a 2 GB / 1 vCPU host
  (the hosting operator's runbook).

- **Already settled elsewhere; do not re-litigate.** QIF over OFX/QFX for *export*, including the
  caveat that Quicken (US) has not read QIF for bank accounts since 2005 — `docs/csv-import-rules.md`,
  "The ledger export, and QIF as a second writer". QFX/OFX/QIF *import* and its real costs — the
  backfill section above; note its finding that Mint/YNAB/Monarch/Copilot/Empower all export CSV,
  which is why this section is about repeat cost rather than about parsers. The mapping re-edit
  defect — the tracking worksheet section below.

## Mobile app (follow-ups to the client API shipped 2026-10-26)

The decision (2026-10-26): a **native Expo (React Native) app for the hosted instance only**,
proprietary, in a private repo — AGPL obligations do not reach a client that only speaks HTTP to
the server, and the server half lives in the public core behind `FINUOSO_API_ENABLED`. Its three
jobs are **quick capture, a glance plus notifications, and the bank-sync review queue**; full
parity stays on the web app (which already installs as a PWA). Phase A — the token layer and
`/api/v1` — is built; see `docs/api-rules.md`. What is left:

- **Phase B, the app itself.** Expo with EAS cloud builds (iOS binaries without a Mac): sign-in
  through ASWebAuthenticationSession / Custom Tabs with PKCE, the token in the Keychain/Keystore
  behind biometrics, then the glance, an add-transaction sheet and the review queue. Gate before
  starting: the handshake completes with a **passkey** on a real iPhone and a real Android phone
  against a test deployment, and a token dies at suspension and at sign-out-everywhere there.
  The v1 contract it builds against is pinned and published in `docs/api/` (2026-11-19: one
  `{data}` envelope, coded errors, idempotent capture, the 426 version gate — the compatibility
  rule in `docs/api-rules.md`), so the app can be prototyped against the fixtures before any server.
- **Server endpoints Phase B's review queue needs and v1 does not have.** Today's API covers only
  the *uncategorized* queue. Missing, each web-only or absent: the **held-transaction review**
  (`App\BankSync\HeldReview` — same / different / dismiss / restore), the **suggested-category
  review** (`App\BankSync\SuggestionReview` — use / not now / never, plus a listing), a **review
  summary** of counts for badges and push text, **edit and delete** of a plain transaction, and
  **sync now** for a connection. Shape them from what the prototype asks for rather than in
  advance; each is additive under the compatibility rule and extends `ApiContractTest`.
- **A claimed https redirect** (universal links / app links) in place of `finuoso://`, which
  closes the look-alike-app risk the consent rule only narrows. Needs
  `apple-app-site-association` and `assetlinks.json` served by the hosted instance — private
  overlay material, since they name the app's bundle id and signing key.
- **App Store guideline 4.8.** Offering Google sign-in obliges an equivalent privacy-focused
  option (Sign in with Apple). The cheap answer is to hide the Google button when the login page
  is reached from an OAuth authorize request, so the app uses only Finuoso's own accounts
  (password, passkey); a Google-only user adds a passkey first. Decide before submitting.
- **Account deletion started in the app** (Apple 5.1.1(v)): the app can open `/settings/data`
  through the same browser session, which satisfies it without an API delete endpoint.
- **Phase C, push.** A `PushChannel` seam gated by env, hosted only, sending **content-free**
  payloads ("3 transactions to review") — financial detail must not transit Expo or Apple.
  Device push tokens are a new per-user table and a manifest entry. Update the privacy policy in
  the same change.
- **A phone in daily use counts as quiet for the email digest.** `users.last_sign_in_at` is
  stamped by web sign-ins only (`App\Listeners\StampLastSignIn`); a bearer-token request fires no
  `Login`, so someone who reads the app every day and never opens the web app would be mailed the
  weekly digest. Harmless while no app exists. Once Phase B's app shows guidance (`/api/v1/guidance`),
  count its activity too — a throttled "last seen" stamp in the `api` group, not a fake sign-in —
  and decide whether push (Phase C) replaces the digest for that reader rather than adding to it.

## LLM access — an MCP server (considered 2026-10-26, revised 2026-11-27 for 0.4.0)

**The position.** People already paste statements into a chatbot and ask "can I afford this?",
and the model does the arithmetic itself, badly. Finuoso already holds engines that get it right,
so an MCP server would let the user's *own* model (their choice, their provider bill, no AI
vendor of ours touching the data) **ask the engines instead of improvising**. Slotted for 0.4.0,
behind its own gate (below), now that bank sync, the OSS split and the mobile API's token layer
exist.

**What changed in 2026: the assistants link banks themselves.** ChatGPT's *Finances* (May 2026)
and Claude's *Personal Finance* (beta, November 2026) both link US accounts **through Plaid only**
and are read-only. The model sees balances, limits, up to two years of transactions with the
bank's own categories, card and loan terms and holdings. That is what *happened*. Neither offers a
way for a third-party app to feed data **into** the feature. The sanctioned path for an app like
this one is an ordinary remote MCP connector sitting **beside** it in the same chat: a Claude custom
connector (any HTTPS URL, every plan; a directory listing is a reviewed extra) or a ChatGPT
Apps SDK app. No bank-side standard governs any of it. §1033 is enjoined and being rewritten, and
FDX has said nothing about assistants. Peer budgeting apps (Monarch, Copilot Money, YNAB) are
reported to ship read-only MCP servers that expose rows, and none advertises a planning engine.

- **Position against the bank link, not inside it.** Beside the bank link, Finuoso supplies what a
  bank cannot: what was *meant* to happen and what it adds up to. That covers the user's own
  categories, budgets and Budget Remaining, years of tracked history, promo dates and payoff order,
  retirement intent, goals, the insurance need, health comparisons, guidance and follow-ups. The
  model can then hold "your bank shows $X on dining" against "your budget is $Y and Where to Focus
  ranks it first". *Instead of* the bank link, it is the answer for whoever will not hand bank
  credentials to an AI vendor: anyone outside the US or on a plan the vendor feature skips, or a
  user in a coding agent (Claude's feature is unavailable in Claude Code). The ledger there is fed
  by CSV or SimpleFIN.
- **Tools wrap engines first; ledger rows only when a question needs them.** The explain rule
  (`docs/explain-rules.md`), moved one step out: an explainer narrates a computed value object and
  never recalculates, and a tool hands the model that same value object for the same reason.
  **Decided 2026-11-27**: a bounded **transaction lookup** is allowed, because "what was that $84
  charge" and "what did I spend at Costco in March" are real questions, and only rows answer them.
  It filters by account, category, payee text, date range and amount. Its page is capped and its
  total is reported, so the model can see it was given a slice. It reuses `LedgerFilter` (the seed
  the ledger page, the export and bulk edit already share) and is scoped `read:ledger`. **Still not** a
  dump: no tool over the `UserDataManifest` export, and no unbounded listing. A question about a
  total goes to an aggregate tool, since rows invite the model to redo the math, the failure this
  exists to prevent. Tools are `laravel/mcp` classes calling services in-process, not HTTP calls to
  `/api/v1`. Each returns a value object restated field by field (the `/api/v1` resource rule) as
  `structuredContent` under an `outputSchema`, plus the text block the spec asks for.
- **The candidate tools, in three tiers.**
  - **A — what a page already computed:** a snapshot (reusing `/glance`'s restatement), budget
    status, the budget reports (Summary, Where to Focus, Month in Review, Year-End Forecast, Plan
    Accuracy, Seasonality, Next-Year Planner, Category Detail). These are the clearest gap in the
    bank-link products. Also `next_steps` (the guidance snapshot), open follow-ups, savings goals,
    the debt overview and payoff order, the retirement outlook, the insurance need, health plan
    costs, and `explain(key)` over the explainers, so the model cites Finuoso's working rather than
    inventing its own. The transaction lookup sits here.
  - **B — the what-ifs, which are the reason to bother:** extra debt payments (`PaymentAxis`),
    contribution and spend (`RetirementAxis`, affine and cheap), "can I afford $X/mo"
    (`PaymentCapacityService`'s tiers, a missing tier named with its reason), an offer the user
    pastes in (`OfferAnalyzer`), and the question that **crosses features** — "pay $300/mo more on
    debt, what happens to retirement and the goals" — which composes those engines and which no
    single page does. The Monte Carlo and health simulations stay out (below).
  - **C — host features, after v1:** ~~MCP *prompts* for guided sessions~~ (built 2026-12-02:
    `monthly_review`, `plan_next_year`, `debt_check_in`; the prompts rule in `docs/mcp-rules.md`),
    which the user invokes, so they carry no injection from our side; and MCP Apps UI
    (`laravel/mcp`'s `#[RendersApp]`, rendered by Claude, ChatGPT unconfirmed) for the payment-axis
    curve or the retirement chart, once the CSP rule has been checked against an iframe host.
- **Read-only first; writes only through a preview the model cannot skip.** Payees and memos
  are stranger-authored text (bank files now, bank sync next; the hosting operator's log-review
  notes already treat such text as aimed at LLMs), so every write tool is a prompt-injection
  amplifier. For the same reason the lookup labels payee and memo as data, and the aggregate
  tools leave that text out wherever a total will do. If writes ever land, the first candidates are
  a transaction's category and a nudge's snooze, each `write:*`. Anything that applies a plan answers with a
  link to Finuoso's own `preview()` and never applies it, so the human confirms in Finuoso, not
  in the chat. **Moving money is out permanently**: Anthropic's directory refuses connectors that
  transfer money and OpenAI's guidelines prohibit them, which matches an app that never had a
  transfer rail anyway.
- **Both vendors' published rules, and where they bite.** Read and write tools split, each with a
  `title` and explicit `readOnlyHint` / `destructiveHint` (and `openWorldHint: false`, which
  OpenAI asks of a bounded private account). No catch-all tool taking a `method` argument. Tool
  descriptions state literally what the tool does: no instructions to the model, no steering
  toward other tools, no promotion. Wording that says *calculates* and *projects*, never
  *recommends* a product, since Anthropic frames its own feature as "not investment advice" and
  OpenAI prohibits "unregulated financial services". Responses sized to the question (Anthropic:
  no "full database dump when a summary was requested"), which the capped lookup already is. A
  privacy policy URL, which `/privacy` is. Errors carry detail rather than a bare 500.
- **Authorization rides on the mobile API — settled by the spike, 2026-11-28.** MCP is a second
  client of the API's Passport: the same consent screen, the same *Connected apps and devices*
  card and the same scope vocabulary. The four gaps the research found are closed, and
  `docs/mcp-rules.md` records how. In short: (1) laravel/mcp serves the transport only, and
  Finuoso serves its own discovery documents, because the package's advertise a single `mcp:use`
  scope. (2) `oauth_clients.audience` records which door a client's tokens open, since Passport's
  `aud` is the client id, and each door refuses the other's token. (3) Self-registration stays,
  narrowed by a redirect allowlist, a per-address throttle sized for a vendor and a ceiling on
  unclaimed clients (2026-12-05), and Client ID Metadata Documents are a later addition. (4) The
  package requires no Passport version, so the pin stands. The gate is
  `FINUOSO_MCP_ENABLED`, and either it or the API's switch registers `/oauth`.
- **What it must not get for free by accident.** The `web`-group protections (suspension,
  throttle strikes, recent-auth) do not cover a new route group; reuse the API group's set
  rather than rebuilding it. Agents call in loops, so tools need a limiter **keyed per token**.
  The strike policy for automated clients is **built (2026-11-29)**: an assistant rate-limited
  persistently is disconnected and its owner is never suspended (the automated-client policy in
  `docs/mcp-rules.md`). The edge still needs the same care, since a hosted assistant's calls arrive from its vendor's published egress range
  (Anthropic's is `160.79.104.0/21`) as one busy block of addresses, and the IP jails must not
  ban it. The expensive tools (Monte Carlo, the health simulation) are better left out than
  throttled. Consent names the client and its abilities; the Security tab's revoke list shows it
  beside the phones.
- **Reaching a self-hosted install.** A connector for a hosted assistant needs a public HTTPS URL.
  An install on a LAN needs the vendor's tunnel (Anthropic documents MCP tunnels) or stays
  local. A **directory listing** fits the hosted instance only, since a listing names one URL. A
  self-hoster adds theirs as a custom connector, and the Security tab can offer the one-click install
  link Claude documents. A local stdio transport (`laravel/mcp`'s local servers) is the
  household-only option.
- **The self-hosted angle is the strongest one.** "Point a local model at your self-hosted
  Finuoso" is a privacy story no hosted AI feature can match: nothing leaves the household.
- **Testing without a model.** Tool correctness is ordinary feature tests (`laravel/mcp`'s
  structured-content assertions) plus MCP Inspector by hand. The everyday LLM client is a coding
  agent that speaks MCP on the developer's own machine, which reaches the dev stack's `localhost`
  without a tunnel, OAuth included. A connector to claude.ai or ChatGPT needs a public URL, so it
  is a one-off check of the consent and registration flow against a tunnel or a staging instance.
  The local-model demo needs real hardware: a CPU-only VM with two cores and no AVX2 runs only a
  model too small to choose tools reliably, at minutes per turn.
- **Order of work.** (1) ~~The spike~~: done 2026-11-28, with `financial_snapshot` as its one tool,
  proved end to end in `McpTest` (register → consent → PKCE exchange → call → disconnect). A
  live connection from a local MCP client is still to do, and needs a person to press Allow.
  (2) ~~`docs/mcp-rules.md`~~: written. (3) ~~The strike policy for automated clients~~: done
  2026-11-29. The edge jails' tolerance of vendor egress is the hosting operator's. (4) ~~Tier A~~:
  done 2026-12-01, every tool in it behind a per-area scope (`read:budget`, `read:goals`,
  `read:debts`, `read:retirement`, `read:insurance`, `read:giving`, plus `read:guidance`), with
  the Security tab's connect card and the `connect-an-assistant` help topic. Tier B's two cheap
  what-ifs came with it (`debt_payoff_at`, `retirement_outlook_at`, on unsaved copies). See the
  tools rules in `docs/mcp-rules.md`. (5) ~~The rest of tier B~~: done 2026-12-02 —
  `payment_capacity` (and a `funding` block on `debt_payoff_at`), `analyze_offer` throttled to the
  page's own rate, and `explain_figure`'s three record keys by name. The cross-feature question
  deliberately got no tool: the two what-ifs answer it, and choosing where the money comes from is
  the assistant's stated assumption rather than arithmetic Finuoso would invent. (6) Tier C's
  ~~prompts~~: done 2026-12-02, three guided sessions that only arrange existing tools. Apps UI
  waits until after 0.4.0: only a hosted assistant draws it, so it cannot be checked before the
  live claude.ai connection; the package's own helpers load Tailwind and the non-CSP Alpine from
  public CDNs, which the CSP rule and the self-hosted promise both refuse, so a chart would be
  hand-written SVG; and the payment-axis curve is the 64-simulation sweep tiers A and B kept
  out. The retirement chart, affine and cheap, is the first candidate.
- **Client ID Metadata Documents** (after 0.4.0). The MCP spec's preferred alternative to dynamic
  registration: the `client_id` is an https URL the server fetches for the client's name and
  redirects, so a vendor using one stops leaving a client row per sign-in attempt and the
  registration ceiling stops being the thing that bounds a busy vendor. Not 0.4.0 work, since
  Claude and ChatGPT both fall back to registration. It needs a fetch of a URL a stranger names
  (bank sync's SSRF discipline), a client repository in front of Passport's UUID rows, and a new
  key for the `oauth-token` limiter, whose per-client bucket would otherwise hold a whole vendor's
  users. `docs/mcp-rules.md`'s registration rules say why each.

## Optional tools (follow-ups to the module rule shipped on master 2026-11-28)

`docs/module-rules.md` has what was built: life and health insurance are optional per account,
the operator chooses what is offered, and a new account starts with the core.

- **Giving**: ~~the first tool built on the contract~~. v1 shipped on master 2026-11-28
  (`docs/giving-rules.md`): the pool and its recipe, causes split in dollars or as a share of the
  plan, over-plan shown rather than blocked, and *Set as my budget*. `Module` needed no change,
  which makes it the first of the two clean modules the extension-API item below waits for.
  Still to build, in rough order:
  - **Given so far**: what actually went to each cause, read from the linked line's worksheet
    totals and, with Accounts on, from ledger payees matched per cause (the
    `CategoryPayeeSummary` / `RecurringChargeObserver` reads). This needs a payee-match field on
    `giving_causes`.
  - **Pace**: planned vs given through the year, which is what a cause's cadence is for.
  - **Year-end summary**: per cause, with a deductible flag (a gift to a person never is) and a
    CSV, for the tax return.
  - A dashboard widget, guidance rules (over plan, behind pace, no plan for a new year) and an
    explainer for the pool, each tagged `module()`.
  - **Causes as sub-items** of the linked budget line: the itemize popup would then hold the
    split, and *Set as my budget* would work on an itemized line instead of refusing.
- **A public extension API**: deliberately not built. Revisit only once two modules have
  shipped on the contract with no change to `Module`, and only as operator-installed Composer
  packages, never anything a user installs. Weigh the cost first: a package gets full database
  access to every user's financial data, and every contract change becomes a breaking change
  for someone else.
- **Delete a tool's stored data**: the `LedgerDataPurger` counterpart for a tool that is off.
  It is deferred because visibility-only is the safe default, and the account-wide delete on
  Your data already covers "make it forget everything".
- ~~**Discoverability**~~ — **a first-run step built 2026-12-07**: the first-run setup's last
  screen offers every offered tool, unticked (the first-run setup rule in
  `docs/budget-planner-rules.md`). An account that skips the setup, or predates it, still only
  finds them in Settings → Tools; if that proves too hidden, a guidance rule is the next thing to
  try. Do not reverse the default.

## Categories

Deleting a category shipped 2026-08-05 (see the category-deletion rule in `docs/budget-planner-rules.md`).
The alternative discussed alongside it was deliberately deferred:

- **Archive / deprecate a category** (agreed 2026-08-05, not built) — keep the row and
  all of its history, but stop offering it: never seeded into a *future* budget year,
  gone from every picker, never matched on import. The intended home is a third choice
  in the delete confirmation, in the mould of the Close-or-Delete account modal, so a
  user who does not want to lose history has somewhere to go.

  Shape: one boolean on `categories` following the `accounts.active` idiom
  (`->default(true)` plus a `['user_id', <flag>]` index — this app uses no soft deletes),
  a `Category::scopeSelectable()`, and a badge + toggle wherever the row is edited.

  The work is not the flag, it is the enforcement sites. The two that *are* the feature:
  `YearNavigationService::createBlankBudget` (seeds every category into a new year) and
  `copyBudgetFromYear` (carries prior-year rows forward). The rest are about not offering
  it: the four `<x-category-options>` feeds (ledger filter, ledger transaction modal, both
  import previews), `CategorySpotlightWidget::configOptions()` **and** its `settingsRules()`
  (an archived id would otherwise still validate), both CSV importers via `CategoryMatcher`,
  and the planner/worksheet row queries.

  Open design question to settle first: what an archived category renders as in a year it
  already has data. The coherent rule is probably "shown, badged, and not editable in any
  year where a budget or tracking row already exists; absent everywhere else" — which means
  the planner and worksheet queries become "not archived, OR archived with data in this
  year", not a flat scope. Reports must keep showing it, or historical years silently
  restate.

## Budget planner (follow-ups to Manage Budgets + Budget Remaining, shipped 2026-08-12)

- **Multiple budgets for one year** (agreed 2026-08-12, not built) — the year *is* a budget's
  identity today, in more places than it looks: `budgets` is unique on `(category_id, year)`,
  `tracking_entries` on `(category_id, year, month)`, `YearParam::SESSION_KEY` remembers one year
  across the planner / worksheet / report, and `<x-year-nav>` navigates by year on all three.

  Shape: a parent table (`user_id`, `year`, `name`) with today's rows becoming `budget_entries`
  pointing at it, plus a "which budget" selector wherever the year selector is now. The design
  question to settle first is whether **tracking** is per-budget or stays per-year — the worksheet
  compares actuals against `annual ÷ 12` and the report against the year's totals, so answering
  "per-budget" puts the choice on three more pages, while "per-year" means two draft budgets both
  claim the same tracked history. Neither is obviously wrong, and the answer decides the migration.

  `/budget/manage` is the screen it lands on: one card per budget rather than per year, and the
  Add flow gains a name field. Note the manage screen's delete is scoped to the year today, so it
  becomes a per-budget delete with a different confirmation.

- **Per-user Budget Remaining threshold** — `config('finuoso.budget_remaining.warn_within')` is a
  flat $200/yr app-wide, which is the wrong shape for very different incomes. Same fix as the
  variance thresholds below, and the same table: whatever serves one should serve both.

## Budget report (the report lineup agreed 2026-11-16)

The report selector is a route per report (`App\Enums\BudgetReport`). The agreed lineup is built: **Summary**, **Where to
Focus**, **Month in Review**, the **Year-End Forecast**, **Plan Accuracy**, **Seasonality** and the
**Next-Year Planner**, plus **Category Detail** (2026-11-19), the drill-down one line opens onto —
the over-budget nudge's destination for a single line. What is left is follow-ups:

- **Planner follow-ups** — "Use this figure" is answered by the next-year wizard (2026-11-29),
  including the itemized-line question: such a line is carried with its items. Still open: the
  projection's low–high spread is computed per line and not yet shown.
- **Recurring-charge follow-ups** — the reader, the itemize popup's offer and the Planner's
  pointer are built (the recurring-charge rule in `docs/budget-planner-rules.md`). Left out on
  purpose: a **guidance rule** for a budgeted line whose repeating charge has had none since,
  which has to pass the honesty test that rejected `implausible-history` (a standing rule
  false-positives every time a card number changes) and needs somewhere to record "I know";
  a **stored item-to-merchant link**, which is what would let an item itself be watched and is
  the schema change this pass avoided; the charges in the **Planner's CSV**; an **explainer**
  for the cadence test, if "why is this monthly" turns out to be asked; and **DemoSeeder
  history** — the demo ledger holds two months, under the three a monthly charge needs.
- **Forecast follow-ups** — a chart of the year's cumulative left over with the projected tail
  (the page is tiles and tables today); a savings-goal figure on *Where it could go* that follows
  goal status rather than a bare sum of shortfalls.
- **History-report follow-ups** — Plan Accuracy has no chart (a typical-miss-by-year line is the
  candidate) and treats an estimated year like any other beyond naming it; Month in Review
  has no top payees for the month (the Where to Focus follow-up below, at a month's grain) and
  its year arrows do not carry the month across.
- ~~**Where to Focus follow-ups** — top payees inside a category when Accounts is on~~ — built on
  Category Detail (`CategoryPayeeSummary`), which every Focus row links to.
- **Category Detail follow-ups** — Month in Review's lines could link here as Focus's do; a payee
  could open the ledger filtered to it and the category.
- **Estimated years** — settled for the Planner (a per-line flag where an estimate fed the
  figure). The Summary report's multi-year sections still say nothing; the same per-figure
  approach is the candidate there.

## Tracking worksheet / CSV (follow-ups to the import-export + variance work shipped 2026-08)

- **User-customizable variance thresholds** — the 15% / 25% tint thresholds live in
  `config/finuoso.php` and apply app-wide. Make them per-user with a `debt_plan_settings`-shaped
  table (dedicated table + `BelongsToUser` model + DB/`$attributes` defaults), read by
  `BudgetVarianceService`, edited from the worksheet toolbar.
- **Grow the synonym map** — `App\Support\Data\CategorySynonyms` shipped 2026-09-08 with ~166
  phrases across 26 concepts, which is the vocabulary we could name from the label set, the sample
  pool and the Mint/YNAB-style headings real exports use. It is **not** the tuning entry below and
  should not wait on it: a synonym either matches the pair or it does not, so it needs no
  real-export corpus to justify — what it needs is misses, which only real files produce. Read the
  concept rule in `docs/csv-import-rules.md` first; the two traps are an ambiguous word (bare "gas",
  bare "food") and putting two of one user's plausible categories in a concept a label points at.
- **Tune the fuzzy suggestion tiers** — `CategoryMatcher::suggest()` offers a name on a concept
  match first, then whole-string edit distance, containment, or a shared ≥4-char word, refusing to
  break a tie. The
  thresholds are judgment calls made without real-world data (`tests/Unit/CategoryMatcherTest.php`
  documents the intended edges). Revisit once there are actual bank exports to test against; a
  "suggestion accepted / overridden" signal would be the honest way to decide. **That signal is now
  worth more than it was**: the merchant-category tier (shipped 2026-09-05) puts a suggestion on
  rows that previously had none, so the same instrumentation would measure three tiers rather than
  one — and it is the only way to find out whether the bundled merchant table earns its keep on real
  statements, which its synthetic holdout figures cannot say.

- **Follow-ups to the merchant-category tier** (shipped 2026-09-05 — see the merchant-category and
  bundled-merchant-data rules in `docs/csv-import-rules.md`):
  - ~~**Map a label from the preview, not just from Settings.**~~ **Done 2026-09-08**, and it went
    further than proposed: the card mirroring "Categories Found in File" shipped, commit learns the
    alias honestly because the user has now seen the label, and the standing seventeen-picker card
    in Settings was **retired** rather than kept alongside it — the concept tier below answers most
    labels with no mapping at all, leaving that card as seventeen pickers for a residue of one or
    two. Settings now shows one list of both kinds with a Source column. See the merchant-category
    rule in `docs/csv-import-rules.md`.
  - **Deleting a rule from the preview.** Adding and editing both ship there (2026-09-07 and
    2026-09-08); removal is still Settings → Import Memory only. Narrowing a pattern covers the
    mistake the preview is where you notice, and a delete would be the one destructive action on a
    screen that is otherwise all proposals — so this is a deliberate gap rather than an oversight.
    Worth revisiting if a user actually gets stranded: the honest shape is a confirm inside the edit
    modal naming how many rows on this page it would release, which the diff already computes.
  - **Rules the user does not have to write out.** Authoring a rule from a preview row shipped
    2026-09-07 (see the authoring-from-the-preview rule in `docs/csv-import-rules.md`), and it is
    deliberately one explicit click per rule. Two extensions were considered and deferred together,
    for one reason: a rule list that grows faster than it earns its keep is worse than no list.
    **Auto-creating a rule from the category the user picks on a row** needs a way to not propose
    the same merchant twice and not propose one for a row the user is categorizing as a one-off.
    **Deriving one pattern across several descriptors** — the shared part of `SHELL OIL 5721` and
    `SHELL OIL 1180` — is the more useful half and the harder one: `MerchantNormalizer::candidates()`
    only ever shortens a single descriptor, so a common-prefix pass across the file's payees is a
    new thing, and it has to survive the same verification `RulePattern` does (the derived pattern
    must be a literal substring of *every* row it claims). Worth doing once there is evidence about
    how many rules real imports produce; `category_rules` needs no schema change for either.
    **Both shipped for synced rows 2026-11-16**, in the ledger's suggestion review (the
    suggestion-review rule in `docs/bank-sync-rules.md`): a rule is a tick beside an accepted
    merchant, its pattern checked against every row of the group. Still open on the **CSV
    preview**, where the pass would have to run across a file's payees rather than a merchant group.
  - ~~**Re-categorize rows already imported.**~~ — **built 2026-11-20** as the category review's
    manual run (the ledger header's *Review categories*, the suggestion-review rule in
    `docs/bank-sync-rules.md`): every uncategorized row in a ledger, whatever its source,
    classified on request rather than on page load, which is how the `historyFor()` cost was
    settled.
  - **A second classifier tier for merchants the table does not know.** Deliberately not built:
    the honest baseline had to ship and be measured first. A bundled n-gram model over the same
    dataset would generalize over *format* and over keyword families ("PHARMACY", "MTG PMT",
    "TOLL") where the lexicon needs an exact merchant, but its ceiling is the same synthetic
    generator, so it should be judged against the lexicon rather than assumed to beat it. Pure
    PHP over a pruned const array, ≤1.5 MB, on the same footing as the lexicon; an ONNX/embedding
    runtime stays refused on the host-capacity ground in the hosting operator's deployment notes.
  - **Refresh the merchant table.** `MerchantLexicon::asOf()` exists so a screen can say how old it
    is, and nothing prompts a rebuild. Same shape as the `MarketAssumptions` annual bump.
  - ~~**Outbound person-to-person payments are not recognized**~~ — **settled 2026-11-13** on
    `0.2.x`, and **not** as the Transfer answer this entry first proposed. A payment to a person
    says who was paid and nothing about what for — a share of the rent, a dinner split, a gift — so
    Transfer is as much a guess as the bundled table's first names (`andrew`, `ashley`… all
    Transfer), which is what the lead-in strip was handing it. The payment-app tier in
    `TransactionClassifier::suggest()` therefore runs *before* the table and **suggests nothing**
    for money sent through Zelle, Venmo or Cash App (`MerchantSuggestion::VIA_PEER`, which the
    preview says in words). The user's own signals still apply: history answers for a recipient
    they have filed before, since the key keeps the name, and `RulePattern` proposes the
    **recipient** rather than the app as the row's rule pattern, so a routine payee is one rule.
    A descriptor naming nobody ("VENMO PAYMENT 1023456789 WEB ID…") gets no history answer either,
    or one past choice would paint every payment the app makes. Money arriving is untouched.
  - **A descriptor shorter than a stored key can never match it.** `TransactionClassifier` walks
    `MerchantNormalizer::candidates()`, which shortens *the descriptor* one trailing word at a time,
    so `DELTA AIR 00621234567890` reaches `delta air` and `delta`, and the table's
    `delta air lines` is unreachable from either. Longest-first is right for the case it was built
    for (`google cloud` beating `google`), but it only ever *shortens*, so a table entry more
    specific than the descriptor is dead weight. Options are to also index a key's own prefixes at
    build time, or to keep the shortest unambiguous form of each merchant. Measure first: this
    costs coverage, never correctness, so it is a smaller problem than it looks.
  - **The table cannot recognize a paycheck, and is not going to.** All 67 Income keys are the
    generator's invented employers (`acme corp payroll`, `adobe inc payroll`), so a real user's
    employer will never be among them — and the ones that *are* there are a hazard rather than a
    help, which is what the "must stand alone" and stopword rules exist to contain. Income
    realistically arrives only from the user's own history tier, after they have categorized one
    paycheck by hand. If that turns out to be worth improving, the honest signal is the **marker**
    (`payroll`, `dir dep`, `direct dep`) rather than the employer name, which argues for a keyword
    tier and not for more merchants.
  - **`TransactionClassifier::historyFor()` rescans the whole ledger on every preview.** One query
    over every categorized transaction the user has, normalized in PHP, with **no index on
    `payee`** (`transactions` indexes `account_id,date,id` / `user_id,date` /
    `account_id,fingerprint` / `user_id,category_id`) and no caching. Correct and unnoticeable at
    a household's scale, and the first thing to look at if a preview ever feels slow. A stored
    normalized merchant key on `transactions` would make it indexable, but it duplicates state
    that `MerchantNormalizer` derives — do not add one before the scan is actually the problem.
  - **Suggesting a category while typing a transaction by hand** — considered when this was scoped
    and deliberately left out of the first pass. It needs an AJAX endpoint and touches the modal
    form contract, where the import preview needed neither. Worth doing only once the tier has
    been measured on real imports; a suggestion that is wrong is cheap to ignore on a preview of
    forty rows and irritating on every single manual entry.
  - Note for whoever picks these up: the **tracking-worksheet importer is out of scope by
    construction**, not by omission — see the rule doc. Its file is a category grid with no payee
    column, so there is nothing for this tier to read.
- **Aliases on rename** — an alias survives its category being renamed (it points at the id), but
  nothing tells the user their old mapping now reads oddly in the `/categories` list. Low stakes;
  worth a look if the list gets long.
- ~~**Re-editing a mapping needs Start Over**~~ — **done 2026-11-13** on `0.2.x`: every name this
  import's own mappings resolved (merged sources included) is re-offered in a closed
  `<details>` — "Change a mapping you made on this import" — with its picker showing the choice
  and its once box as left, replacing the hidden re-posted copy. Closed rather than open so a
  settled question is not re-asked; a `<details>` rather than a collapse because it needs no
  script and its fields post either way. Names resolved by a remembered alias are still changed
  from Settings → Import Memory, which the "resolved from previously remembered mappings" line
  links to.
- **CSV export elsewhere** — the **budget report** shipped 2026-08-18
  (`BudgetReportCsvService`, `GET /reports/budget/{year}/export`) and the **ledger** shipped
  2026-09-04 (`LedgerExportService`, `GET /accounts/{account}/export`, CSV or QIF), which leaves
  the **budget planner** as the remaining candidate. `CsvWriter` gained a `downloadRows()` sibling
  for a file that is blocks rather than one grid; the streaming body, the BOM and the
  formula-injection guard are still in one place. The registry-driven import/export type system
  (`app/Dashboard/WidgetRegistry` is the in-repo idiom) is still the right shape *if* a third
  import/export **pair** arrives — three exporters do not make one, and the ledger export added no
  import at all. What did change is that `App\Support\Qif\QifWriter` is now a second *writer*
  beside `CsvWriter`; see the ledger export rules in `docs/csv-import-rules.md`.
- **The numbers behind the charts** — three exports doing the job `BudgetReportCsvService` already
  does for the report, each reusing `CsvWriter` and each already computed and thrown away today:
  the **debt payoff schedule** (`DebtPayoffCalculator` returns a per-month `schedule` per debt,
  rendered behind a Show/Hide toggle on the Debts tab), the **retirement projection series**
  including the Monte Carlo percentile fan, and the **insurance needs grid**, which is already a
  table on screen. The cheapest remaining export wins.
- **Ledger PDF statement** — the browser print pipeline, exactly as the budget report does it
  (`window.printFromModal` plus two `@media print` blocks), so it needs no server-side renderer.
  Considered for the 2026-09 ledger export and cut in favor of QIF, which answers the "use my
  data elsewhere" job the modal exists for; a statement is a different job and can be added as a
  third radio whenever it is wanted.
- **Server-side PDF, if the deploy host is ever resized** — the report's PDF export is the
  browser's print pipeline, and that is the correct answer on the current box, not a stopgap
  (see the report export rule in `docs/budget-planner-rules.md`). What a server-side renderer
  would buy is a PDF the app can *generate without a browser* — emailed release-style reports, a
  scheduled monthly statement, an account-data export bundle. It needs headless Chromium
  (Browsershot, or a Gotenberg sidecar), because the report's five charts are drawn in JS and no
  pure-PHP renderer runs JS. Blocked on capacity, with numbers: production is 2 GB / 1 vCPU with
  ~900 MB headroom and **no `mem_limit` on any compose service** (the hosting operator's runbook), a
  Chromium render peaks at 200–400 MB RSS, and the OOM killer would pick one of the two mysqlds.
  Minimum price of admission is an explicit `mem_limit`/`cpus` on the `queue` service — a first
  for that file — the render moved onto the existing database queue, and a re-look at the sizing
  table. Also note `gd` is built with neither JPEG nor FreeType in either Dockerfile, and
  `memory_limit` is PHP's unset 128 M default.
- **Account-number guard on the import path** (agreed 2026-08-14, deferred with the guardrail that
  shipped that day — see the account-number rule in `docs/frontend-rules.md`) — the guard covers what a user
  *types*, and the ledger CSV importer writes bank-supplied `payee`/`memo` text into the database
  unexamined. Deferred rather than dropped for two reasons: those strings are bank-generated rather
  than a user choosing to store an account number, and bank memos routinely carry check numbers and
  partial refs, so the same heuristic would trip on a large share of a real import and train the
  user to ignore it. If it is built, it belongs in the **preview** as a per-row mark plus a summary
  count above the table — `looksLikeAccountNumber()` is already exported for it — and it should
  probably tighten the threshold rather than reuse the typed-field one.
- ~~**CSV import can write one character past a text column**~~ — **done 2026-10-21** on `0.2.x`
  (cherry-picked to master). Both importers cut a value to its column and *then* ran the formula
  guard, which prepends `'`, so a full-length value starting with `=`, `+`, `-`, `@`, tab or CR
  came back one character over and MySQL's strict mode refused the import. It was four sites, not
  the one first noted: ledger payee, memo and category name, and the tracking category name. The
  guard now runs before the cut, as `BankSyncer::clean()` already did; the
  `test_a_guarded_…_fits_its_column` tests in both importers' unit tests pin it.
- **Locale-aware number parsing on import** (agreed 2026-08-16, deferred) — `CsvReader::parseNumber`
  now *refuses* a comma that is not US thousands grouping rather than guessing at it: `1 234,56` used
  to strip both separators and return `123456.0`, a silent ~100× corruption. Refusing surfaces as
  the "Not a number" the preview already draws, which is strictly better than a plausible wrong
  figure, but a decimal-comma export is still unimportable. The honest fix is a per-import locale
  option on the upload screen, not inference from a single cell — one cell cannot distinguish
  `1,234` (US thousands) from `1,234` (EU decimal). Indian-style grouping (`12,34,567`) is
  unparseable for the same reason and would come along with it.
- **Should a *pending* row feed the worksheet?** (re-scoped 2026-10-20) — this used to read
  "ledger rollup counts pending transactions" on the premise that `Account::currentBalance()`
  counted Cleared only and so disagreed with `TransactionSummaryService::totalsForYear()`. It
  does not: `currentBalance()` and every balance reader count every status, as the rollup does;
  only the ledger header's "Cleared:" line (`clearedBalance()`) filters. Imports are stored
  `Cleared` (`CsvImportService`) and nothing writes `Pending`, so today nothing moves under the
  user. The question becomes real with **bank sync**, whose pending rows change amount and
  disappear: decide then whether they feed the ghosts, `TrackingClearImpact`'s count and
  `adoptLedger()` (the one path that *stores* the figure), and apply the same answer to
  `MonthlyCashFlowWidget`.
- ~~**Bulk-accept the ledger from the worksheet**~~ — **done 2026-09-08**, and it shipped as
  *two* actions rather than one, because the accepting half turned out to be only one side of
  the problem. Ghosts are excluded from every total by design and that still stands; what was
  wrong was the cost of accepting (one click per cell), and — the half this entry did not see —
  that there was **no way back**. A stored cell suppresses its ghost, so a month typed or
  imported wrong could not be handed back to the ledger at all, and `tracking_entries` had
  exactly one user-facing delete in the whole app. So clicking a month heading now selects that
  column, and a strip offers **Fill from ledger** and **Clear entries** over the selection.
  Two notes for whoever reads this next. The per-month variant this entry called "only worth it
  if the year-wide one proves too blunt" is what shipped, and it was cheap for a reason worth
  keeping: the selection Clear needed anyway is what scoped Fill, so the month filter is
  `MonthKeys::only()` applied on one line inside `BackfillController`'s existing pair rather
  than a second endpoint. And the guidance rule named here as the natural companion,
  `ledger-ahead-of-worksheet` (catalog 3.3), is now **more** worth building rather than less:
  its CTA used to be "N cells can be filled in with one click each", which was the honest
  version of a tedious job, and it is now one click for the lot. See the month-actions rule in
  `docs/tracking-worksheet-rules.md`.

- **Copy a month onto other months** (agreed 2026-09-08 alongside the month actions, not built)
  — with the selection built the UI is nearly free: tick the destination months, pick a source
  from a dropdown, confirm. What is not free is the semantic. Fill and Clear each hold one clear
  rule — Fill writes **only empty cells** (the ghost's own semantics), Clear removes rows — and
  a copy has to **overwrite**, which would be the third rule on one strip and the only one that
  is destructive and constructive at once.

  Three things to settle first. **The doctrine**: the worksheet is a record of what happened,
  and copying September's actuals onto October asserts something untrue unless it is framed as
  a *seed to then edit* — which is exactly the footing `/backfill`'s estimate wizard already
  stands on, and that wizard's "A typical month" answer is this same operation spread across
  twelve. So the honest version writes `TrackingSource::Estimate` rather than `Manual` and says
  so in the confirm; a figure the user then types over promotes itself back for free, since
  `upsertCell` writes `source` on every save. **The overlap**: for a year with no data at all
  the backfill wizard is already the better door, so this earns its keep on a *partly* tracked
  year, which is the case to design for. **The confirm** has to name overwrites apart from
  writes ("22 written to each · November's 4 existing entries replaced"), since those are two
  different things it does. No schema change: the endpoint is one more sibling of the clear
  pair and its impact class is `TrackingClearImpact`'s shape.

- **Per-cell variance popover** — the tint's `title` tooltip carries month target, percent and YTD.
  The ledger half of that tooltip became its own popover on 2026-12-08 (0.3.7: `.cell-ledger-btn`,
  the transactions behind the figure); the budget half is still a hover-only `title`, and could
  join the same popover as a header line.

## Debt advisor

The fixed monthly budget model agreed 2026-07-13 shipped 2026-08-16 as a plan's
**monthly amount** (`DebtPayoffCalculator`'s `$pool`), alongside payoff plans, the balance
transfer analyzer and the budget-category link. What is left:

- **Timed plan actions** — every `DebtPlanAction` applies at month 0, which covers the moves
  people make against an offer in front of them (a transfer, an immediate lump sum) and needs
  nothing from the simulation loop. A lump sum in month 6, or a rate change on a known future
  date, wants an `$events` parameter threaded through `DebtPayoffCalculator::simulate()` and a
  `start_month` in each action's params.
- **Deferred interest already accrued** — `deferredInterestAtRisk()` accrues from *today*
  forward, because no promo **start** date is stored. For an offer being evaluated the figure is
  exact; for a promotion already running it is a floor, and the UI says so. A
  `debt_accounts.promo_starts_on` column would close it.
- **A live debt ↔ savings-goal link** — deliberately *not* built; see the debt–savings contact
  rule in `docs/debt-rules.md`. Every cross-feature live link the app has (goals→accounts,
  insurance→accounts/debts) owes `AccountLinkReleaser` a freeze path, and this one would be the
  first bidirectional one. A lump sum is seeded from a goal's balance instead, and
  `HighAprVersusSavingsRule` carries the advice. The genuinely useful version — one monthly pool
  competed for by debt payoff and goal funding — is a budget-level allocation surface, not a debt
  page feature. **That surface now has its first piece**: `App\Services\PaymentCapacityService`
  (shipped 2026-08-17 with the payment axis) answers "how much could this person pay each month"
  in five tiers and is deliberately budget-layer rather than debt-layer. **Its second piece landed
  2026-09-03**: the savings stock is split at each goal's target, so money past a target bands
  apart from money still funding one, and `HighAprVersusSavingsRule` names the spare figure instead
  of hedging about the whole balance. That is the allocation question answered for a *stock*; the
  monthly-pool version is still the larger open item below. Two obvious next consumers
  before anything larger: the Debts tab's *Use it as your monthly amount* button (renamed
  2026-08-20 when it stopped posting `extra_payment` — see below), which offers the reconciler's
  surplus alone and could offer the whole funded ceiling with its tiers named; and
  `DebtBudgetSurplusRule`, whose already-committed arithmetic is the same sum.

- **Extra payment that stacks with the monthly amount** (surfaced 2026-08-20 while retiring the
  field's current UI) — `extra_payment` columns on both `debt_plans` and `debt_plan_settings` are
  gone from every form now, but the columns and `DebtPayoffCalculator::simulate()`'s `$extra`
  parameter are deliberately kept rather than dropped: the two payment modes were never actually
  redundant, they were only ever *implemented* identically (`$pool = $pool !== null ?
  max($pool, $committedTotal) : $committedTotal + $extra` — pool always wins, extra is only ever a
  fallback when no pool is set). A genuinely useful "extra" is a *conditional* top-up on top of a
  committed monthly amount — "if this month's paycheck clears, add $200" — not a second way to name
  the same total, which is what made the field confusing enough to remove. Two things a redesign
  needs to settle first. **The trigger**: some rule over data the app already has rather than a
  manual toggle — a manual "sometimes I add extra" checkbox is exactly the ambiguity this removal
  closed. `PaymentCapacityService`'s tiers and `DebtBudgetSurplusRule`'s already-committed
  arithmetic are the natural source (a debt-budget surplus not yet in the plan, unallocated income,
  a freed payment from a debt that just cleared — catalog 7.5's `debt-freed-payment-idle` is the
  same moment, unbuilt). **How a conditional amount enters a projection that has always assumed one
  deterministic monthly figure**: `DebtPayoffCalculator` has no notion of a payment that varies
  month to month by anything other than a promo rate step or a freed cascade payment, so "factored
  into projections with a range" means running the simulation twice — with and without the
  suggested stack — and showing both as a two-line band. Prefer that over a single
  probability-weighted figure: every other debt figure in this app is a real simulation, never an
  estimate dressed as one, and this should not be the first exception. **The retirement chart's
  `viz-area` shading is no longer the precedent it was** — that band was replaced by a Monte Carlo
  fan in 2026-08 (the Monte Carlo rule in `docs/retirement-rules.md`), and the two are not the same
  claim: two runs of a deterministic simulation are "with and without", while a fan is "in this
  share of futures". Borrow the `viz-area` drawing, not the meaning, and do not let a reader think a
  two-run band carries a probability.

- ~~**A transferred balance's fallback payment ignores a pay-by date**~~ — **done 2026-12-08**
  (0.3.7). `BalanceTransfer`'s fallback asks the engine through
  `DebtPayoffCalculator::committedPayment()` — the `max(minimum, required)` `simulate()` commits,
  clamped at the balance — read *before* the move, and the action modal and the offer analyzer
  render the same figure as `data-committed`, so placeholder, readout and projection agree. See the
  planned-payment rule in `docs/debt-rules.md`. Two residues stay open, both the same defect at a
  smaller scale: a **partial** move still counts the whole source's cost (the deadline stays with
  the remainder, so the requirement does not simply travel with the money, and the minimum sum
  double-counted the same way before), and `OfferAnalyzer`'s `currentPayment` and remainder figures
  still sum `minimum_payment` rather than asking the engine.

- ~~**`balance` and `minimum_payment` go stale with no way to notice**~~ — **done 2026-09-13**, and
  the investigation corrected this entry's own premise. It claimed "a balance derived from a linked
  account's own transactions is never stale"; it is not. `DebtAccountController` substitutes
  `$account->owedBalance()` *on save* and nothing reads the ledger afterwards —
  `owedBalance()` has three callers in the app, none of them a projection — so a linked debt rots at
  exactly the same rate as a mortgage, and only re-opening Edit ever surfaced it. The answer is
  `/balances` (`App\Services\StaleFigureReview`, `BalanceReviewController`), one screen confirming
  every such figure at once, plus `debt-balances-stale` to notice when nobody has. See the balance
  freshness rule in `docs/debt-rules.md`, including why "confirm you made N payments and we deduct
  N × minimum" was refused and what survived of it. **The second half of this entry stays open**: for
  a linked account, reading the minimum a statement or the card issuer publishes rather than having
  it typed once and forgotten. The review makes that minimum easy to *correct*; it still cannot
  *observe* it, and no amount of screen design changes that.

- ~~**A dated manual savings goal's `current_amount` is watched by nobody**~~ — **done 2026-11-19**
  as `goal-balance-stale` (`GoalBalanceStaleRule`), carried on `/savings-goals`, alongside
  `debt-balances-stale` now carried on every debt advisor tab and `/balances` saving only the rows
  the reader ticks. See the balance freshness rule in `docs/debt-rules.md`. (surfaced 2026-09-13 while
  building the balance review) — `revisit-savings-goal` owns *ongoing* goals, `goal-reached` fires
  only when funded, and `goal-target-drifted` requires a `target_source`, so a dated goal whose
  saved-so-far was typed eighteen months ago draws no nudge at all. It appears on `/balances`, so
  the *fix* is one click; nothing tells anyone to go and make it. Catalog §5.8 `goal-balance-stale`
  carries the construction, already checked disjoint from all three. Deliberately not folded into
  `debt-balances-stale`, which is dormant for a reader holding no debts — the population most likely
  to have nothing but goals.

- **Per-family suppression gains a fourth caller** — `debt-balances-stale` is disjoint from the two
  charge rules by construction (`account_id` null vs not), which is the bar this family has had to
  meet rule by rule. That is four disjointness arguments hand-maintained in docblocks now, each one
  a thing the next rule has to be checked against. See guidance catalog §0.1; this is the point at
  which the suppression mechanism starts being cheaper than the arguments.

- **A home's value in net worth** (raised 2026-12-08). The dashboard's net worth is accounts +
  retirement − open debts (`NetWorthWidget`), so a mortgage entered as a debt subtracts its whole
  balance with nothing on the other side of the ledger: a household with a $285k mortgage and an
  ordinary amount saved reads six figures negative. Today the honest workaround is the one the Add
  Debt modal already suggests, leaving the mortgage out of the debt advisor and paying it as an
  expense line, and `DemoSeeder` dropped its mortgage debt for exactly this reason. That keeps the
  number from being wrong, but it is still incomplete, since the house never appears at all. Two
  shapes:
  - **A property value on the debt.** `debt_accounts.asset_value` (plus an as-of date), counted
    on the plus side while the debt is open. Smallest change, but the value is tied to the loan's
    life: paying the mortgage off would make the house drop out of net worth at the moment it
    becomes fully owned, which is backwards.
  - **A separate assets class** (preferred). `assets` rows (name, kind such as home, vehicle or
    other, value, as-of date, optional appreciation rate), with an optional link *from* a debt
    to the asset it is secured against. The value outlives the debt. A car loan gets the same
    treatment for free, and a renter's car or a paid-off house can be entered with no debt at
    all. It also gives the life-insurance needs analysis a link target for its "sale of the
    home" asset row, which today is a typed figure. Decide before building: whether an asset's
    value is stated (and nudged when stale, the balance freshness rule) or projected by a rate,
    and whether the net-worth widget shows the home separately so a reader can see what part of
    their net worth they cannot spend.

- ~~**The charge dial looks chosen before it is**~~ — **fixed for 0.3.4** (surfaced 2026-11-28 while
  verifying the arrival rule). Opening the dial drew *Typical month* active while `state.basis`
  stayed 0, so Save wrote no charge. The first reading of an empty dial now takes the drawn claim as
  its basis (`resources/js/charge-forecast.js`), the option this entry preferred. See the
  charge-basis rule in `docs/debt-rules.md`.

- ~~**Consolidation as one action**~~ — **done 2026-08-18**, from the other end: rather than a
  single action wrapping `new_debt` + N × `lump_sum`, both `balance_transfer` and `lump_sum` learned
  to take a **list** of debts (the multi-debt action rule in `docs/debt-rules.md`). One transfer now
  clears four cards with one fee and one payment, and a lump sum splits across several. The
  `new_debt` + lump-sum pair the analyzer composes for its loan course is unchanged and still the
  honest shape for borrowing; what is left of the original item is only sugar over *that* pair, and
  the tedium it named is gone.

## Offer analyzer (follow-ups to the payment axis shipped 2026-08-17)

The payment slider, the sampled cost curve with its funding bands, the payment-aware verdict, the
best-affordable-move card, the consolidation-loan course, partial transfers, a month-0 lump sum and
the per-debt table are in place — see the payment-axis, affordability, offer-against-each-debt and
lump-sum rules in `docs/debt-rules.md`. Deferred *from* that build, with the reasons:

- ~~**The analyzer cannot evaluate a multi-debt offer**~~ — **done 2026-08-31**. The page took a
  single `debt_id` from a `<select>`, which made a consolidation loan unable to model the thing it
  *is* and a balance transfer unable to model its commonest use. It takes a ticked `sources` list
  now, capped at `BalanceTransfer`'s own 12, with one fee on the aggregate, one new card, and the
  lump sum apportioned through `PlanContext::order()`. Almost none of it was new machinery — the
  actions had taken a list since 2026-08-18 and `PaymentAxis` was already generic — so the work was
  the form, the per-source amounts and deleting `TransferAnalyzerController`'s duplicated copies of
  `movedAmount()`/`feeOn()`, which now come from `OfferAnalyzer::actionsFor()`. See the reworded
  transfer-analyzer and offer-against-each-debt rules in `docs/debt-rules.md`, in particular why
  "scoped to one debt" was the wrong statement of a rule that is still enforced.
- **Two or three competing offers at once** (agreed 2026-08-17, not built) — the chart already
  takes it: `curve.series` is a **list** with positional color slots exactly so another course is
  data rather than code. The cost is entirely in the copy. `TransferOfferVerdict::make()` is a
  two-course comparator (`stayCost`/`transferCost`/`stayMoreCost`/`transferMoreCost`) whose branch
  order is load-bearing, and N offers turns it into a ranker — the piece most likely to start
  giving *worse* advice, and best rewritten after looking at real curves. Also wants array-shaped
  validation and an "add another offer" fieldset cloner, a pattern the app does not have.
- **A verdict that follows the slider** — ship a per-point verdict in the payload (~25 KB), copy
  staying in `TransferOfferVerdict` where it belongs. Recomputing that copy in JS is never an
  option: it has one home. Today the paragraph is pinned against the 2×2's two server-rendered
  columns and the slider drives a third, which is what keeps `test_the_verdict_agrees_with_its_own_table`
  meaningful.
- **"Slip back to minimums after month N"** — the stress case that matches how transfers actually
  go wrong, and brutal with deferred interest. Blocked on the timed-actions (`$events` /
  `start_month`) item above. When that lands, `PaymentCapacityService` supplies the level to slip
  back *to*, and each course gains a dashed second series.
- ~~**Re-borrowing on the freed card**~~ — **largely done 2026-08-26** as the charge forecast (see
  the charge forecast rule in `docs/debt-rules.md`). `debt_accounts.monthly_charge` is the per-month
  spend figure this item asked the ledger for, `App\Services\CardChargeObserver` supplies it, and
  `DebtPayoffCalculator` posts it every month — so the arithmetic *can* see it now, and a balance
  transfer deliberately leaves the charging on the source card, which is the failure mode itself.
  What is left is the half that genuinely needs `$events`: a charge that **starts, stops or steps at
  a future month** ("the card is clear in month 8, and that is when it gets used again"). Today's
  figure is one constant applied from month 1, so modeling the re-borrow means charging it from the
  start — conservative, and honest about being so, but not the same claim.
  The other deferred piece is the **per-category charge worksheet**: `RetirementSpendEstimator`'s
  shape applied to a card, one row per category seen in the window, pre-filled at its monthly
  average and editable. It buys the one thing the dial cannot — zeroing an issuer's interest
  transaction so it is not counted twice against `apr_pct` (today that is disclosure, not
  machinery). `ChargeDerivation` is deliberately read-tolerant so those rows land in the same JSON
  column with **no migration**, and a figure saved by the dial simply carries none.
- **Timing — transfer now, or after paying down for three months** — the fee is a percentage of
  what moves, so waiting shrinks the fee and spends promo months. Same `$events` blocker; the
  lump-sum ordering rule is the month-0 shadow of this question.
- **Rate surfing** (a second transfer when the promo ends) — only ever as an explicitly labeled
  optimistic assumption, never as the default projection.
- **Amount × payment as one surface** — the curve is 1-D by construction. Two sliders is a heatmap,
  which is a different design; the partial amount stays a field that re-posts.
- **A JSON recompute endpoint** — `POST /debt-advisor/transfer-analyzer/curve`, `Accept:
  application/json`, skipping the debt context. Specified but deliberately unbuilt: the sweep is
  ~64 points × 2 courses of query-free float work and lands in one request, so a fetch per handle
  position would trade one page load for latency on every drag. Build it only if the query-budget
  test in `TransferAnalyzerTest` starts failing.
- ~~**The analyzer's floor ignores a pay-by date**~~ — **fixed 2026-08-19**, while extracting
  `App\Services\PaymentAxis` out of `OfferAnalyzer`. The floor is now the calculator's own
  committed figure, found by the $0.01 probe that already computed each course's `available_from`,
  rather than the `debt_accounts.minimum_payment` column — so the column's second definition is
  gone rather than corrected. It fixes the analyzer and the new portfolio axis at once. Pin:
  `PortfolioPaymentAxisTest::test_the_floor_honours_a_pay_by_date_the_minimum_does_not_meet`.
## Retirement planner (follow-ups to the milestones shipped 2026-08-25)

- ~~**Capture what the portfolio actually holds**~~ — **done 2026-08-31.** The metric this entry
  left open is a **stocks/bonds/cash split per account**, and the reason is which users a richer
  input excludes: a workplace plan's menu is usually collective investment trusts, which have no
  ticker and publish no holdings, so a ticker-and-price path fails hardest on exactly the accounts
  that most need it. `retirement_accounts.allocation` is that split, `expected_return_pct` is
  nullable and null means *derive it*, and `RetirementAccount::resolvedReturn()` is the one place
  either is read. The benchmark numbers are bundled and cited in `App\Enums\AssetClass` rather than
  fetched — they are long-horizon assumptions, not prices, and a feed would have been the app's
  first outbound integration. Applying a preset now writes the mix and clears the override, so the
  `Rebalance` follow-up **compares rather than asks** wherever every account it touches has stated
  one. The design record is the **allocation rule** in `docs/retirement-rules.md`, including the
  finding that the three `RiskProfile` presets are not internally consistent with any single
  asset-class table and had to be calibrated to rather than derived from. **That finding was the
  thread that unravelled them** — see the entry below. Deliberately left out: a **fund /
  target-date catalog** so a mix can be picked by name instead of typed (a maintenance burden
  that still misses every proprietary plan fund), and anything resembling a **holdings or price
  feed**.

- ~~**Ground the risk presets in real allocations**~~ — **done 2026-08-31**. The four `RiskProfile`
  rate tables were never sourced: they entered as bare `match` arms in a commit message that never
  mentions them, and everything since was solved backwards to reproduce them. Held against
  published guidance the three "risk levels" turned out to be three points on one glide path —
  90/10 is Vanguard's path at 25, 50/50 at 65, 15/60/25 is roughly Schwab's advice at 80+ — which
  is why Moderate read as a sixty-five-year-old's portfolio handed to everybody. All four tables
  are gone; `App\Support\Glidepath` states the path and a preset states only how far off it to
  sit, resolved at the user's own distance from retiring. Design record: "The presets were never
  three risk levels" and "The glide path" in `docs/retirement-rules.md`.

- **A glidepath that moves *over* the projection** — still not built, and now the only half
  missing. A preset resolves at the user's distance from retiring **today**, so a thirty-year-old
  gets a thirty-year-old's mix and the projection then runs at that one rate for forty years. The
  real thing is an allocation that moves *along* the horizon, which needs the same machinery as the
  σ-per-milestone entry below — a mix series driven by the timeline and carried on
  `ProjectionState` — and should be built with it rather than twice. Note it is a bigger change
  than it looks: a moving allocation means a moving *rate*, so `basis()`'s affine coefficients would
  have to absorb a rate schedule, which the affine-basis rule permits (a `ReturnChange` already does
  it) but nothing currently drives automatically.

- ~~**Sequence-of-returns / percentile outcomes**~~ — **done 2026-08-28**, and it landed in the
  shape this entry predicted: the affine basis did not survive it, so the fan is a second, sampled
  series fetched on demand rather than a change to `basis()`. The best/worst-case band and its
  `retirement.show_band` preference are gone; `App\Services\RetirementMonteCarlo` runs one course
  through a thousand `simulate()` walks with a drawn `ReturnSequence` and returns a 10–90 fan, a
  median and a success rate. The design record is the **Monte Carlo rule** in
  `docs/retirement-rules.md`, including why it is a button rather than either kind of view
  preference, why the current course now gets a fan when it never got a band, and the one thing to
  protect: `simulate()` has a production caller now, and optimizing it for simulation speed would
  cost `RetirementDrawdownTest` its oracle. Two follow-ups deliberately left out:
  **stochastic inflation** (one source of randomness is one thing to explain) and **rewiring the
  health score** to the success rate, which would put the dashboard widget and five guidance rules
  behind a run the reader may never make — and which the `project()` entry below is the better
  route to anyway.

- **σ should follow a `ReturnChange` milestone** (surfaced 2026-08-31 while retiring the strategy
  spread) — `ReturnSequence::draw()` fixes **one σ per phase**, accumulation and drawdown, before
  the walk starts. So a milestone saying "I move to something safer at 75" lowers the rate the money
  compounds at and leaves the width of the fan around it exactly where it was: the reader gets half
  of what they asked for, and nothing on screen says which half. `ReturnSequence`'s own docblock
  claimed the opposite until this was found.
  The fix is not a copy change. σ has to become a **series driven by the timeline** and carried on
  `ProjectionState`, the way the rate already is — which means the timeline has to state a σ
  alongside every rate it sets, and `ReturnChange` has to gain a volatility of its own (or,
  better, become a *mix* change, since a mix answers both halves at once and cannot state a rate and
  a risk that disagree — the same argument that retired `return_spread_pct`). Note the two engine
  walks part company here: `basis()` never sees a shock at all, so this touches `simulate()` and the
  sequence only, and the affine basis is unaffected. Weigh it against the fact that a milestone
  moving allocation *before* retirement is already expressed by `AllocationShift` between accounts,
  each of which carries its own mix — so the gap is specifically the merged post-retirement pot.

- **A fixed-dollar allocation shift** — deliberately not built. A milestone moves a *percentage* of
  an account because a dollar figure has to be clamped against what the account holds at that month,
  which depends on the contribution slider, and `min()` is not affine (see the affine-basis rule).
  Three ways out were considered: allow it unclamped, which distorts the split between rates at low
  slider positions; clamp against the contribution-independent term only, which is exact and affine
  but under-moves, and under-moving a *risk reduction* errs in the wrong direction; or recompose on
  the server on slider release, which gives up the whole point of the basis. If this is wanted, the
  honest version is the third with a visible loading state, not the first two.
- **Per-account drawdown** — the pot merges at retirement and is drawn as one balance, because a
  withdrawal order across accounts is a tax question this app does not model. `ReturnChange` covers
  the risk half without one. A real version needs a withdrawal rule that is *fixed weights* rather
  than pro-rata-by-balance (a ratio of contribution-dependent terms is not affine), and an answer to
  what happens when one account drains while another still holds money — which is the part to design
  rather than assume.
- ~~**A `contribution_change` milestone**~~ — **done 2026-12-08** (0.3.7), as a multiplier on the
  slider's figure with the employer match following a cut; see the milestone rule in
  `docs/retirement-rules.md`. It widens the `project()` gap below like every other kind.
- **`project()` does not see milestones** — the Outlook card's health score, status and
  `required_monthly_contribution` come from the accumulation-only `project()`, while the pot figure
  beside them comes from `basis()` + `compose()`. Two engines on one card was already true; a
  milestone widens the gap, because a one-off inheritance moves the pot and not the score — and a
  contribution stop is the sharpest case, since the score still assumes the slider's figure goes in
  every month until retirement. The fix
  is to derive the score from the composed curve at the retirement index, which also removes the
  second engine — but `project()`'s signature is a contract `InsuranceNeedsProjector` and five
  guidance rules depend on, so it is a change to make deliberately rather than in passing.
- **Milestone-derived guidance** — nothing reads the timeline yet. The obvious two: a plan whose
  drawdown depends on an income stream that has no end date entered, and a `retirement`-anchored
  milestone on a strategy that has since been applied (it now means the *situation's* date, which
  may not be what was meant). Both would need a `CACHE_VERSION` bump; see
  `docs/guidance-framework.md`.
- **Reordering milestones** — `sort_order` is append-only, exactly as `debt_plan_actions` is. It
  only matters for two milestones resolving to the same month, which is rare enough that no control
  exists; removing and re-adding is the workaround.

## Assets (follow-ups to the v1 built 2026-12-08)

The v1 is an asset as its own record that a debt may point at, `/assets`, the debt modal's *What
this loan pays for* block, an **Include property** switch on the net worth widget, a `/balances`
section and one close-out sentence. The reasoning is `docs/asset-rules.md`. Left out on purpose:

- **Equity on a secured debt's row.** *"Home equity $150k · loan-to-value 62%"* on the Debts tab.
  It is the first thing a reader would ask for, and the one that turns the link into advice: a
  "you may be able to drop PMI at 80% loan-to-value" nudge, an "this car loan is underwater" one.
  It is a debt surface reading an asset's value. That is not net worth, so it needs the
  net-worth-only rule widened deliberately, and the isolation test's list edited, rather than
  slipped in.
- **An `asset-value-stale` nudge.** `/balances` lists assets and a ticked row re-dates them, but
  nothing invites the reader there for an asset. A yearly threshold on `valued_on` fits the
  `goal-balance-stale` shape. Remember the guidance `CACHE_VERSION` bump.
- **Seeding the retirement *sell the house* milestone** from an asset's value: a one-time seed on
  click, never a live link, for the debt–savings contact rule's reason.
- **Sold rather than deleted.** v1 deletes an asset that is sold. A `sold_at` that mirrors
  `closed_at` only earns its keep once net worth keeps a history, which it does not.
- **A help topic** for the assets page (`resources/help/`, one file with a `pages:` line).

## Savings goals (follow-ups to derived targets shipped 2026-09-07)

`GoalTargetSource`, `GoalTargetEstimator`, `GoalTargetDerivation` and `goal-target-drifted` are in
place: a goal's target may be worked out from the user's own figures rather than typed, with the
stored `target_amount` staying authoritative and a recipe held beside it. The governing reasoning is
the derived-target rule in `docs/savings-goal-rules.md`; what follows was deferred *from* that build
with its reasons.

- ~~**Deriving the contribution rate instead of the target**~~ — **the figure shipped 2026-10-24**
  on `0.2.x` as `App\Support\GoalPace`, on the goal card and (replacing its own copy of the
  arithmetic) in the goal spotlight widget. It answers nothing for an ongoing, funded or overdue
  goal. The `goal-behind` nudge (catalog 5.1) quotes it too since 0.3.7. The original entry: the mirror case, and the more useful
  half for a *dated* goal. Given a target and a date, what has to go in each month is
  `(target − currentAmount()) ÷ months remaining`, which `docs/guidance-catalog.md` 5.1
  `goal-behind` already specifies and nothing computes. It is not a `GoalTargetSource`: those answer
  "what should the target be", and this answers "what does the target cost", so it wants its own
  small support object rather than a sixth case. The natural home is beside the progress bar on the
  goal card, and it is the one figure that would make a dated goal actionable rather than merely
  scored.
- **A job-loss runway source** — expenses minus the income that would continue, times N months. The
  sharper emergency fund, and the reason it was left out is that "income that would continue" is a
  fact the app does not hold: a budget's income total is gross of everything, and severance,
  a partner's earnings and unemployment insurance are all invisible. It needs one new input before
  it can be honest, and inventing that input inside a savings goal is the wrong place to put it.
- **A percentage-of-a-typed-base source** (down payment = 20% of a purchase price, plus closing
  costs) — the same affordance and genuinely wanted, but it derives from *nothing the app holds*, so
  it would be the first `GoalTargetSource` with no basis to drift from and no reason for a
  derivation blob. `goal-target-drifted` would have to learn a null case for it. Probably right to
  build; probably right to think about whether it is a source at all or a calculator beside the
  amount field.
- ~~**The three cross-feature sources are correct but blunt.**~~ **Settled 2026-09-08, before 0.1.8
  shipped**, and it came out as one removal plus one gate rather than a caveat on each.
  `RetirementShortfall` is **gone**: it restated a figure the retirement planner already owns *and
  maintains*, so the goal was a stale copy by construction, and the money belongs in a
  tax-advantaged account. `DebtBalances` is **kept and gated** on the debt's own rate
  (`App\Support\SavingsVersusDebt`), because ungated it invited precisely what
  `HighAprVersusSavingsRule` warns against — the app arguing with itself over one goal — while the
  promotional-rate and deferred-interest case it serves is real. `InsuranceGap` is **kept as is**:
  large, but no negative carry and a genuine strategy. The reasoning is now the cross-feature
  sources rule in `docs/savings-goal-rules.md`; what remains open is only the item below.
- **A linked insurance goal on the insurance page** — the honest version of `InsuranceGap`. A
  coverage gap is cover you would otherwise buy, and a goal *on the needs-analysis page* that knows
  it is offsetting a specific scenario says that better than a six-figure savings target sitting
  between an emergency fund and a vacation pot. Not urgent, and explicitly not a reason to add a
  fifth `GoalTargetSource` — the shape to reach for is a link on the feature's own surface.
- **`InsuranceGap` is the one expensive basis** — a full `InsuranceNeedsProjector` run per
  evaluation, which is why it is computed on the savings page and in guidance and nowhere else. If
  a dashboard widget ever wants a derived target, that source needs a cheaper path or an exclusion.
- **The savings page still asks the estimator once per derived goal.** Deliberately not memoized:
  the memo saves two queries and would make a read after a write in the same request answer with the
  figure from before it, which `retarget()` would hit immediately. If a user ever keeps enough
  derived goals for that to matter, the fix is a memo scoped to one read pass, not a service-lifetime
  one.
- **What to do with the excess, properly** (opened 2026-09-13 by the close-out) — finishing a goal
  names whatever is left over the amount it closed against, and offers to move it into another goal.
  That offer is restricted to **manual** goals, and the restriction is the open item: a linked goal's
  `currentAmount()` is a SUM over its accounts and ignores `current_amount` entirely, so writing a
  leftover there would change a column nothing reads. The honest version moves money in the ledger,
  which is a transaction the app would be inventing. Left alone deliberately; the general answer is
  the monthly-pool allocation surface already named under the debt advisor, and the leftover is that
  question asked of a **stock** rather than a flow — the same split `PaymentCapacityService` already
  makes.
- **A freed payment that is still idle** — `debt-paid-off` (built 2026-09-13) names the moment a debt
  reaches its endpoint and quotes what it was costing each month. Catalog 7.5's other half is
  unbuilt and genuinely does need the extra-payment stacking redesign above: noticing that *nothing
  rose to absorb it*. Build the two together, as that entry already says.
- ~~**Dated goals still have no guidance at all**~~ — **done 2026-12-08** (0.3.7): 5.1
  `goal-behind` (`GoalBehindRule`) quotes `GoalPace`'s catch-up figure for a dated goal behind its
  trend, beside 5.3 `goal-reached`. Still open: 5.2 `goal-deadline-passed`, the case `GoalPace`
  answers null for and so `goal-behind` deliberately leaves alone.

**The emergency-fund ladder** (shipped 2026-12-04, the balanced approach: a starter cushion,
then debts at 15% or more, then the full reserve; see the ladder rule in
`docs/savings-goal-rules.md`). Agreed with the owner and deliberately left for later:

- **The reader's own approach, as a setting.** Debt-first, balanced (today's only behaviour), or
  saving-first. It would move the fund's protected line: down to nothing (or a token) for
  debt-first, up to the full target for saving-first. `EmergencyLadder::floorOf()` is the one
  place that line is drawn, so the setting is a change there plus a `user_settings` column, not
  another rule. A column rather than a `ViewPreference` key, for the release-emails reason: it is
  not how a page draws itself.
- **The reader's own high-rate line.** `EmergencyLadder::HIGH_RATE` (15%) is shared by all three
  ladder rules for exactly this. It stays separate from `SavingsVersusDebt`'s cash-rate threshold;
  the cross-feature sources rule says why those two must not merge.
- **A "what is modest for me?" calculator for the starter cushion.** A small guided flow beside
  the cushion field. Its best seed is the reader's own **insurance deductibles**, read from the
  health tool when it is on, plus a typed repair or travel figure. Any ranges it shows (the
  owner's sketch: $500 to $2,000+ for a first cushion, about a month of essentials for a
  stabilizing reserve, 3 to 6+ months for resilience) must be **bundled, dated and cited**, the
  `MarketAssumptions` shape, never typed in as the app's own advice.
- **A fund typed as a flat figure is invisible.** Only a `MonthsOfExpenses` goal is the emergency
  fund. If readers keep flat-target buffers, the answer is a plain "this is my emergency fund"
  flag on any goal, not guessing from the name.
- **3.8 `thin-cash-buffer`**, the same question with no expensive debt in sight, is still unbuilt
  (`docs/guidance-catalog.md`). It should read the ladder's fund rather than account types where
  one exists.

## Life insurance (follow-ups to the link matrix shipped 2026-08-17)

The coverage cliff shipped 2026-09-08: `summary` gained `first_gap_year`, `last_gap_year`,
`peak_gap`/`peak_gap_year` and `end_year`, `status` gained a `coverage_runs_out` arm, the Outlook
tile falls back between "Underinsured from" and "Self-insured from", and three guidance rules read
the result. The reasoning is the coverage-cliff rule in `docs/insurance-rules.md`.

The guided setup shipped 2026-09-13 — `/life-insurance/{scenario}/needs/start`, five steps, one
per line-item kind, each seeded from the user's own debts, accounts, budget and retirement
savings. See `docs/help-rules.md`.

- **The rest of `docs/guidance-catalog.md` §6** — four candidates deliberately left for later, each
  with its own reason. 6.3 `term-policy-expiring` is the *concrete* sibling of the cliff rule that
  shipped: it names the policy and its expiry rather than deriving a year from the gap series, which
  is better copy but only fires for a policy that ends, where the derived one also catches level
  cover crossed by a growing need. Worth building once, not twice — they would need to suppress each
  other. 6.4 `whole-life-coverage-stale` is pure hygiene and `InsurancePolicy::coverageIsStale()`
  already answers it for the badge on the page. 6.6 `scenario-on-no-coverage-baseline` is ambiguous
  by design (the baseline is a legitimate choice) and has to be phrased as a question. 6.7
  `insurance-link-broken` is correctness and the grid already badges it. The two *new* candidates
  recorded there — 6.9 over-insured and 6.10 the self-insured year arriving — are the pair that hand
  money back rather than warning about exposure, and 6.10 needs the `done` state.
- **A COLA on drawdown income** — a `retirement_income` link resolves to a flat nominal drawdown,
  because a link owns its series and `growth_pct` is not applied to one (the modal now hides the
  field when linked, so this is visible rather than silent). Thirty years of flat nominal income
  understates the need in real terms. The workaround is deliberate and documented: model it as an
  *unlinked* Alternate income with a `start_year` and a growth rate, which is exactly the division
  of labour the year window buys. Honouring `growth_pct` on this one link would be the small
  version; the honest version is a separate `cola_pct` so growth and drawdown stay distinguishable.
- **A savings-goal link as an Asset** — the obvious next source, and the one a user asks for after
  linking a savings *account*. It needs a year series first: `SavingsGoal` exposes only
  point-in-time figures (`currentAmount()`, `actualProgress()`), so there is nothing for a horizon
  year to read. A goal with a `target_date` could project a straight line to its target and hold
  flat after; an ongoing goal has no such shape, which is the part to design rather than assume.
- **Feed the insurance links from the real drawdown series** — the decumulation model this entry
  used to ask for now exists. `RetirementProjector::simulate()` walks a balance through retirement
  and out the other side, `retirement_plans.life_expectancy` supplies the horizon, and
  `RetirementAxis` already composes the year-by-year path both `retirement_income` and
  `retirement_total` are approximations of. What is left is the *link* half:
  `InsuranceLineItemLink`'s two retirement kinds still compute the old way — a fixed share of the
  pot forever, or the pot compounding with nothing taken out — so the modal still warns against
  using both. Pointing both at one drawdown series would let them stop being alternatives. Note the
  matrix rule in `docs/insurance-rules.md`: a *balance* can never feed a cumulative kind, so
  `retirement_income` reading a depleting series needs care about which side of that line it sits
  on. See `docs/retirement-rules.md` for the basis the series is composed from.

## Health insurance (follow-ups to the v1 shipped 2026-10-10)

Phase 1 is the comparison itself — plans, care estimate, Overview, the year-to-year copy, the
reality check and one explainer. Phase 2, its charts, shipped 2026-10-13: the break-even curve
and the multi-year HSA outlay on the Overview, and the per-person bars on the Care estimate.
Phase 3, 2026-10-14, replaced the curve's one generic bill with three drivers (your own care, an
extra bill on top of a year, one need's count) and added user-built what-if events and a
per-person simulation. The reasoning for all three is `docs/health-insurance-rules.md`.

Left out of phase 3, deliberately:

- **The month an event happens** — a what-if's claims spread across the year like any need's.
  A January surgery and a December one meet the deductible differently and, beside an HSA
  funded by payroll, are very different cash-flow problems. Needs a month on the event and a
  calculator that takes a fixed month for some claims.
- **Per-plan negotiated prices on an event** — needs carry them, events do not.
- **Correlation between people** — the simulation's people have independent years; a household
  illness, or one parent's bad year driving a child's visits, is not modelled.
- **A heavier tail** — past High the simulation continues on the Medium→High slope, a modest tail
  by design. Catastrophe is what the what-ifs (with a chance) and the worst-case column are for.
- **Remembering the curve's "what changes"** and the what-if level between visits — the
  `ViewPreference` question already left open for the phase 2 charts below.

Candidates from the same brainstorm, not built (decided with the user 2026-10-14):

- **Who-wins map** — routine (copay-type) care on one axis, big-ticket care on the other, each
  cell coloured by the cheapest plan; or one person's care against everyone else's. Shows *why*
  plans trade places. About 1,200 estimates, cheap now that runs are prepared once.
- **Which estimates matter most** — each need moved from Low to High with the rest at Medium, a
  tornado of how far the gap between the top two plans moves. Tells the reader which guess to
  firm up; would suit the Care estimate tab.
- **When the money goes out** — cumulative out-of-pocket by month per plan beside the HSA
  balance building from payroll. Total cost is unchanged; liquidity is not. The calculator
  already walks claims by month.

Left out of the phase 2 charts, deliberately:

- **The outlay chart's two stated biases** — costs held flat from the plan year (no premium or
  medical inflation), and only the HSA's growth counted, while money a cheaper plan saves could
  be invested too. Fixing the second fairly means growing every plan's savings in a taxable
  account at an after-tax rate, which needs a tax treatment of investment income this app does
  not have. Both are stated under the chart rather than modelled.
- **A year-by-year HSA walk** — the outlay deposits each year's leftover and never draws on the
  balance, so a High year whose claims outrun that year's contributions does not dip into what
  earlier years saved. Exact for a repeated year (the leftover is never negative), wrong the
  moment years differ.
- **Remembering a chart's controls** (the curve's view, the outlay's level and horizon) across
  visits, through `ViewPreference`. Left out until someone misses it.

Left out of coverage options and premium tiers (2026-10-19), deliberately:

- **Dual coverage and coordination of benefits** — each person is on exactly one plan per option.
  Both spouses covering the whole family, one plan paying second, needs each plan's COB terms
  (birthday rule, non-duplication, carve-out), which no SBC states and the app would have to invent.
- **HSA catch-up per adult** — `hsa_catch_up` is the comparison's, which was unambiguous with one
  HSA. With two, each 55-or-older spouse has their own $1,000 and it must go into their own
  account; it wants a flag (or a birth year) on the person.
- **Employer HSA and HRA money that varies by tier** — one figure per plan, entered for the tier
  being compared. An employer seeding $500 self-only and $1,000 family is misstated in a mix
  unless the reader enters the plan twice.
- **A dependent aging off mid-year** — a 26th birthday moves a child onto other coverage partway
  through the plan year; every enrollment is a whole year.
- **A cross-comparison side-by-side** — rejected rather than deferred (the coverage-option rule),
  recorded so it is not proposed again.

Follow-ups held back from phase 1 (decided with the user 2026-10-10):

- **Apply the chosen plan to the budget** — write the premium into the Health Insurance line and
  the HSA/FSA election into its transfer, behind a confirm preview, the `DebtPlanApplier` shape.
- **Dashboard widget** — the current comparison's verdict and the gap at Medium.
- **Guidance rules** — "open enrollment is coming, start next year's comparison" (from the
  previous comparison's plan year), and "your HSA election leaves room under the limit".
- **Out-of-network computation** — a per-need network flag, its own deductible and maximum, and
  an estimate of balance billing, which no plan caps. The figures are already captured.
- **Plan-rule refinements** the benefits table cannot yet say: copay *then* coinsurance on one
  service, an ER copay waived on admission, copays that count toward the deductible, separate
  prescription deductibles.
- **Inputs** — a category picker for the reality check (today it is chosen by meaning), a
  state-taxes-HSA flag (California and New Jersey), the Social Security wage base instead of a
  FICA checkbox, and reordering care needs.
- **IRS limits** — add each year's figures as they are published. 2027 is complete since
  2026-11-13 (health FSA from Rev. Proc. 2026-35); next is 2028's HSA/HDHP figures, due spring
  2027, then its FSA limit that autumn.

## Follow-ups (after the v1 shipped 2026-08-30)

The feature and its reasoning are `docs/enactment-rules.md`. What was deliberately left out:

- **A dashboard widget** listing open follow-ups across every source. It costs a class, a partial
  and a `WidgetRegistry` line — but the dashboard already leads with Next Steps, and a second
  "things to do" card competes with the one that exists. A variable-length list also wants the
  carousel machinery Next Steps already has, so it should be built knowingly rather than by
  default. Note that a `WidgetRegistry::TYPES` key may **never** be removed once added
  (`get()` does an unguarded lookup), so this is a permanent commitment.
- **iCalendar export** — chosen during design and cut on sizing, recorded here so it is not
  re-litigated from scratch. `VTODO` is the semantically correct component for an undated errand,
  but **Google Calendar ignores VTODO entirely and Google Tasks cannot import ICS at all**, so most
  readers would get a file that imports as *silent nothing* — the exact failure mode this feature
  exists to remove. `VEVENT` would need dates that `due_on` almost never has. Against that, an
  `IcsWriter` is ~350 lines of RFC 5545 conformance (CRLF, 75-**octet** folding that must not split
  a multibyte character, escaping the commas `Number::currency` puts in every title) serving nothing
  else in the app. Revisit only if a user asks, or if `due_on` gains a broad source. The Markdown
  checklist covers the same job today.
- **Milestones as dated follow-ups.** They are excluded now because a milestone dated 2040 has no
  effect to commit today, and putting *"sell the house"* on a list headed *what to go do now* would
  be asking for it now. They are, however, the one thing in the app carrying real dates — so they
  are also the case that would make a calendar export honest, if the two ever land together.
- **A richer `due_on` source than `pay_by_date`.** That column is currently the only real date any
  follow-up gets, which is most of why calendar formats do not pay.
- **Per-family suppression**, shared with the guidance registry's existing concern: `enactment-stale`
  is one rule for both features specifically to avoid growing the debt family by another, but that
  is a workaround for the missing mechanism rather than a solution to it.

## Dashboard customization (follow-ups to the v1 shipped 2026-07)

The widget framework (`app/Dashboard/`, `dashboard_widgets` table, edit mode with
add/remove/drag-reorder) is in place; each of these slots into it:

- **Widget sizing** — per-widget normal/wide toggle in edit mode (wide spans 2 of the
  3 columns on large screens). Store as a `settings.size` key; deliberately deferred
  from v1.
- ~~**Edit a widget's settings in place**~~ — **done 2026-10-24** on `0.2.x`: a spotlight's
  **Change** button in edit mode (`PUT /dashboard/widgets/{widget}`, the type's own
  `settingsRules()`), keeping its place. A text button rather than a gear, since the app ships
  no icon set.
- ~~**Reset to default layout**~~ — **done 2026-10-24** on `0.2.x` as **Restore defaults**, in
  edit mode and on the emptied dashboard, which no longer reseeds itself on the next visit
  (`user_settings.dashboard_seeded_at` marks the one first-visit seeding). Restore is a clean slate, widgets hidden with Accounts off included. A tip tile pointing at Edit sits in the sixth slot until the user first changes the dashboard (`dashboard_hint_dismissed_at`).
- **Per-widget display options** — e.g. how many goals or transactions to list, which
  year a budget widget looks at. More `settings` keys with per-type validation.
- **Insurance scenario spotlight widget** — one scenario up close (need, coverage,
  gap, self-insured year). One widget class + one Blade partial + a registry line.
- ~~**Cleanup hook for orphaned spotlights**~~ — **settled 2026-11-13, not built**: a spotlight
  whose account or goal is deleted degrades to a "no longer exists" card offering **Choose
  another** (since 2026-10-24), and deleting a category with a replacement repoints its
  spotlight (since 2026-08-05). Deleting the row automatically was rejected: it would take the
  card and its slot away without saying so, where the degraded card tells the reader what
  happened and offers the repoint in one click.
- **Multiple named dashboards/tabs** — a larger lift; only if a real need shows up.

## Settings (follow-ups to the tabbed settings area shipped 2026-08)

General, Appearance, Security and About live under one **Settings** nav entry
(`<x-settings-layout>`, one route per tab), backed by the `user_settings` row. Default
landing page, the Accounts on/off toggle, per-user color mode and compact density
shipped with it. Next:

- **User-customizable variance thresholds** — the natural next occupant of the General
  tab; see the tracking-worksheet section above for the shape.
- ~~**Privacy policy / terms / support links**~~ — **done 2026-09-20**. Described here as
  "content, not code", which was true and was also why it stayed undone for months: an
  unconfigured deployment showed no policy and nothing failed. `resources/legal/*.md` now ship
  with the app, `LegalController` serves them outside the `auth` group (an invitee reads a
  privacy policy *before* they have an account), and `about.links` defaults to them. Support
  stays blank — there is no honest default for an inbox only the operator has.
- **Currency and locale** — `<x-money>` and eight other sites call `Number::currency()`
  with the framework default. Easy server-side, but `money-cell.js` and
  `import-preview.js` also format in the browser, so it is wider than it looks.
- ~~**Account deletion + data export**~~ — **done 2026-09-20**; it surfaced as its own
  **Your data** tab in `<x-settings-layout>`, between Security and About.

## Mobile / responsive follow-ups (after the phone pass shipped 2026-08-06)

That pass fixed the page-breaking overflow, the flattened phone navbar, the frozen
columns and the hover-only touch targets, and added the web app manifest + icon set.
Deliberately left, all found while doing it:

- **Year navigation is tall on a phone** — `<x-year-nav>` stacks Previous / title / Next
  onto three lines at phone width, spending a lot of the first screen before any data.
  The wide-grid pass shrank the title and the toolbar in *landscape* only; portrait is
  untouched and is where the three-line stack actually happens.
- **Documentation drift is roster-shaped** (observed 2026-08-17, during the split of the root agent instructions into `docs/*-rules.md`) — every
  stale claim the audit found was a *count or a roster* ("four grids", "nine modals", "six rules"),
  never a piece of reasoning. New features were documented correctly; what went stale was the older
  entry that should have gained a name. The mitigation adopted was to state a **predicate** ("every
  grid in the `.sticky-col` selector list") instead of enumerating. Worth re-checking the remaining
  enumerations in `docs/*.md` the next time a surface is added.
- **Offline service worker** — deliberately skipped: every page is server-rendered, so
  caching would buy a faster cold start at the cost of a real cache-versioning story
  against Vite's hashed filenames. Revisit only if launch latency becomes a complaint.

## Wide-grid follow-ups (after the wide-viewport pass shipped 2026-08-07)

That pass gave the worksheet, report, needs analysis and import preview their own width
tiers, split the phone rules at `md` so landscape stops taking the desktop treatment,
added the `<x-grid-zoom>` fit control, and unpinned the navbar on a short landscape
screen. Deliberately left:

- **An `auto` fit mode** — Fit is a one-shot tap today, so a rotation leaves the old
  level in place. A persisted `auto` *mode* that re-fits on `resize` would be the nicer
  landscape experience; it is ~10 lines on top of `fit()`, and was skipped only because
  a computed level cannot be server-rendered and so cannot avoid a flash on load.
  (The debt schedule's frozen Month column shipped 2026-08-16 with the payoff-plans work:
  `.debt-schedule` joined the shared `.sticky-col` block, and the `thead.sticky-top` z-index
  clash the old note worried about went away when the schedule moved into
  `debts/partials/_schedule.blade.php` on the standard `sticky-head` clone instead.)
- **Safe-area inset on notched phones in landscape** — with the default `viewport-fit`,
  the layout viewport may be inset by the sensor housing, costing ~45px of the landscape
  budget the wide-grid pass just bought. `viewport-fit=cover` plus
  `padding-inline: max(0.75rem, env(safe-area-inset-left))` reclaims the non-notch side.
  Measure `window.innerWidth` on a real device first; only worth shipping if the loss is real.
- ~~**Print and zoom**~~ — shipped 2026-08-18 with the budget report's Export modal.
  `.zoomable-grid { zoom: 1 }` is in the shared `@media print` block at the foot of
  `app.scss`, so every grid gets it, not just the report. See the report export rule
  in `docs/budget-planner-rules.md`.
- **The other toolbars have not adopted `<x-toolbar-actions>`** (shipped 2026-09 on the ledger only)
  — the tracking worksheet's `.grid-toolbar` carries zoom + View + Export + Import, the budget
  planner's carries Amounts + View + Reset Budget + Edit Categories, and the budget report's carries
  View + Export + a report selector. None of them wraps as badly as the ledger's header did, which is
  why the first pass was scoped to one page, but all three will as toggles accumulate — each of those
  View menus exists precisely because a fourth control had nowhere to go. Adopting is a few lines per
  page: build the action array, drop the loose buttons. Two things to check first. The planner's
  `setEditMode` hides Amounts / View / Reset Budget **by id** while Edit Categories mode is on, and
  the component renders every action twice, so those bindings have to move to
  `[data-toolbar-action]` and act on all matches — that is the one trap the collapse rule names.
  And `.grid-toolbar` sits inside `.grid-stack`, which shrink-wraps to the table, so the breakpoint
  that fits is a property of the *grid's* width rather than the viewport's; measure before picking a
  `collapse` value rather than copying `xl` across.
- **Ledger date-range presets** — the filter bar opens with two bare `<input type="date">`, which
  on a phone is two native date pickers to answer "this month". Wants a single select of common
  ranges (This month / Last month / This year / Last 90 days / Custom…). **Half of this shipped
  2026-09** with the filter ladder: `#ledgerFilterModal` already holds the full field set at every
  width (`ledger/partials/_filter-fields.blade.php`), so "Custom opens a modal for the full set"
  needs no new dialog — what is left is the preset select itself, which would go in the partial and
  be read into `from`/`to` before submit. Note it would also be a **rung**, so
  `App\Support\LedgerFilterLadder` needs a place for it and `LedgerFilterLadderTest` will say so.
  Still a control swap, not a filtering change: `LedgerController` and `App\Support\LedgerFilter`
  are untouched either way.
  Worth checking whether a prebuilt range picker is droppable in first; the constraint is that the
  app carries no date library and Bootstrap 5 has no range picker of its own, so a dependency here
  would be the first of its kind.

## Transaction ledger

Bulk edit shipped 2026-09-06 (`POST /accounts/{account}/transactions/bulk`,
`App\Enums\BulkAction`, `App\Services\TransactionBulkEditor`, `resources/js/ledger-bulk.js`)
with four actions — set category, rename payee, mark cleared/uncleared, delete — over either
a ticked selection or every row matching the current filter. Four things were considered for
that pass and deliberately left out:

- **Bulk memo** — the field is there and the endpoint would take it in one enum case, but a
  memo is per-transaction by nature ("check #1042", "split with Dana"), so one memo across
  fifty rows is a use case nobody has yet stated. Cheap to add when somebody does.
- **A bulk date shift** ("move these all forward a day") — the only action of the four kinds
  that is *relative* rather than absolute, so it needs a different payload shape and a
  different confirm. It is also the one that would move rows out of the filter that selected
  them, which the current "reload and show what matches now" repaint would make confusing.
  `date` is a fingerprint input, so it would follow rename's per-row save, not the fast path.
- **Bulk across accounts** — the ledger is per-account by construction (`LedgerController`
  binds one `Account`, the filter narrows within it) and the selection inherits that. A
  cross-account bulk edit is really a different *page* — a global transaction search — and
  that page does not exist. See "Real-time inline per-cell editing" below for the other
  feature waiting on the same idea.
- **Undo** — a bulk delete of 3,000 rows is the one action here with no way back, and the
  confirm modal plus the transfer-peer warning is the whole of the mitigation. Real undo
  wants soft deletes on `transactions`, which is a schema change with consequences for every
  balance query in the app; not worth it for the delete path alone.

- **Real-time inline per-cell editing** (raised 2026-08-25) — replace the ledger's
  add/edit modal (`#transactionModal` in `resources/views/ledger/index.blade.php`) with
  the budget planner / tracking worksheet's autosave-cell UX: click a cell, a field pops
  over it (with a decline icon to cancel — Escape-to-revert isn't discoverable the way an
  icon is), blur commits. `resources/js/money-cell.js` is the nearest precedent but is
  money-specific by construction (parses/formats currency, walks `[data-money-cell]`
  siblings) — generalizing its debounce/blur-commit/Enter/Escape/in-flight-guard loop to
  text (Payee, Memo) and a date input is new territory; no text-cell module exists yet to
  build from. **Category shipped 2026-08-26**, but via a lighter, purpose-built path rather
  than this generalization: a `<select>` needs no debounce/blur-commit/Enter/Escape, just a
  `change` event, so `.category-select` follows the ledger's own `.cleared-toggle` handler
  instead (see the ledger transfer-link rule in `docs/frontend-rules.md`) — nothing here should
  try to fold it into a future generalized module retroactively. What's left is Memo/Payee
  (plain text, no transfer wrinkle beyond the sync below) and Amount; Date is probably not
  worth inlining given how rarely it's edited after entry. **An inline Amount cell inherits a
  guard that now exists** (2026-09-12): `TransactionController::update()` refuses an amount
  edited down below what the transaction's splits already allocate, so a per-field amount
  endpoint has to make the same check rather than discover the invariant again — see the split
  handoff rule in `docs/frontend-rules.md`. The same pass made `#transactionModal` split-aware,
  which is the piece of this item that was actually urgent; a blank-last-line *insert* row was
  considered alongside it and left out, because the ledger reloads rather than patches on a
  write (balances, pagination totals and row order all move) and a blank **last** line is
  idiomatic only in an oldest-first register, where the bottom row is the next chronological
  entry — this ledger is newest-first and paginated, so a row added from page 4 does not belong
  on the visible page at all. Doing it properly implies an oldest-first entry mode, which is a
  bigger and separate decision. **Transfers are
  the sharp edge**: a transfer is two cross-linked `Transaction` rows kept in sync by
  `App\Services\TransferService::update()` (date/memo/amount/payee written to both legs in
  one transaction, category forced null on the inflow leg) — an inline cell on a transfer
  row needs that same dual-write and category-lock awareness the modal currently gets via
  `disabled`/hidden fields keyed on `data-transfer`.
- **Gate inline edits (and the modal today) on reconciliation once it exists** — raised
  alongside the item above: a reconciled transaction shouldn't be editable inline unless
  the reconciliation is broken first. **No reconciliation concept exists in this codebase
  today** — `Transaction::status` (`TransactionStatus` enum) only exposes Cleared/Uncleared
  in the UI; `Pending` exists in its enum but nothing sets it (bank sync writes `Sync` rows as
  Cleared and keeps pending ones out of the ledger). `external_id` and `imported_at` are a
  synced row's identity and arrival time, not a reconciliation mark. This has to be designed and built before
  either the modal or an inline editor can honor the gate.

## Forms and modals (follow-ups to the modal form rule shipped 2026-08)

The posting modals — twelve as of 2026-08-17 — now keep their contents when the server rejects a save
(`resources/js/modal-form.js`, `App\Http\Middleware\RedirectAsJson`).

Real server messages in the AJAX modals shipped 2026-08-08: `apiFetch` now throws an
`ApiError` carrying `status`/`errors`/`message` (`resources/js/api.js`), and the modals
that predate `modal-form.js` call the `applyFormErrors()`/`clearFormErrors()` pair through
`window`. Their success paths still patch the DOM rather than navigate, so they remain
**not** candidates for `modal-form.js` itself. Still open:

- ~~**The needs page's `#itemModal` and `#noteModal`**~~ — **done**. `#itemModal` moved onto
  `modal-form.js` with the modal form rule; `#noteModal` followed on 2026-10-24 (`0.2.x`), when
  it turned out to hide itself even on a rejected save, discarding the note. It now stays open
  with the server's message under the textarea, and the tracking worksheet's `#noteModal`, which
  stayed open but said nothing, does the same.

## Front-end tests (follow-ups to the vitest leg added 2026-08-24)

`resources/js/` had no test of any kind until the money-cell duplicate-save fix needed one:
the PHP suite renders Blade but never runs a line of the JS it loads. `npm test` (vitest +
jsdom, its own CI job) now covers `money-cell.js` (including the changed-value queue) and a handful of others. Still open:

- **The other load-bearing modules are still uncovered** — `grid-zoom.js` and `sticky-head.js`.
  Each records a failed simpler implementation in `docs/frontend-rules.md` and has no test; both
  measure layout, which jsdom does not implement (the money-cell suite already has to define
  `offsetParent` by hand), so they will fight it hardest. `modal-form.js`, `note-popover.js` and
  `modal-scroll-lock.js` got theirs **2026-11-13** on `0.2.x` — note that jsdom also lacks
  `CSS.escape`, which `modal-form.test.js` stubs — and `payment-curve.js` has one.
