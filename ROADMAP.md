# Roadmap

Agreed work not yet built, plus the decisions not to build something, so neither gets proposed
from scratch again. Check the section for an area before proposing work in it, and read the
rules doc it points at. Finuoso is open source (AGPL-3.0); read `CONTRIBUTING.md` first.

Each entry says what is wanted, what blocks it, and any constraint on how. Shipped work is removed
rather than struck through; its reasoning lives in the `docs/*-rules.md` file for that surface.

## Observability

See `docs/status-reporting.md` and `docs/backup-rules.md`, in particular the counts-never-rows rule.

- **Error alerts.** An `AlertOnError` listener mailing `ALERT_EMAIL` behind the `Cache::add`
  cooldown `AlertOnAuthAnomaly` uses. No Sentry-style service; nothing reads `laravel.log` today.
- **A public status page** (Upptime off `/up`). Revisit with public registration, not before.
- **Product analytics** only as server-side aggregate route counters in the
  `auth_event_counts` `(date, kind, total)` shape. No cookie-based or third-party analytics.
- **Free disk from the backup sidecar.** One `disk_free_bytes` field in its heartbeat would give
  the status page a days-until-full figure. It overturns a recorded decision in
  `docs/status-reporting.md`, so amend that rule rather than slipping a field in.
- **Narrow the restore drill's MySQL credentials** to a user scoped to `<db>_drill` instead of
  root. Needs a manual `GRANT` on existing deployments (`docs/backup-rules.md`).

## Accounts and sign-in

See `docs/user-accounts.md` and `docs/google-sign-in.md`.

- **mkcert LAN HTTPS.** Google sign-in and passkeys only work from the Docker host today
  (`localhost` is a secure context; a LAN IP over http is not). mkcert CA, nginx TLS, a LAN hostname
  and an https redirect URI unblock other machines.
- **Import from a Finuoso export.** The JSON export (`format: finuoso-export`, version 1) is shaped
  to rebuild an account but nothing reads it. The importer checks the format and version, creates
  rows section by section and then resolves refs in a second pass, recomputes what the export omits
  as derived (but keeps an imported row's fingerprint), goes through the row-quota rule and
  `user_id`'s sanctioned writers, and **never** sets `is_admin`, 2FA or a social identity from the
  file. Open question: restore into an empty account only, or merge.
- **Categories from an imported file.** The Set up categories modal used to carry a Planned
  placeholder for it, hidden for 0.4 as no option at all. The ledger CSV preview can already create names it finds, but needs an `Account` and
  `accounts-enabled`, which a category-less user lacks. Either a category-only upload or a guided
  create-account-then-import chain from the modal or the first-run setup. The tracking importer is
  not the shortcut: an unknown name there is an error by design.
- **More sign-in providers** (GitHub, Microsoft, Apple): a Socialite block plus an entry in
  `services.socialite_providers`.
- **Public registration.** Accounts come only from `finuoso:invite` and `/setup`. That is not an
  onboarding story for a wide release; it needs a decision (open registration, or a guided
  multi-tenant sign-up) before one. Invitations stay either way.
- **Per-user timezone (0.5).** `app.timezone` is UTC and there is no `users.timezone`, so a timestamp
  shown as a date (`applied_at` on plans and strategies, the follow-ups page) can read a day ahead.
  The symptom is wider than those timestamps: for US readers the server's day runs ahead from late
  afternoon to midnight, so month and year edges driven by `today()` (prompts, guidance, dashboard
  widgets) flip early, and dates stamped from `today()` at write time (an account's `started_on` from
  the setup or a bank connection) can be a day late. The fix is a column plus one shared formatting
  helper, not patching the known sites. Plain `date` columns are unaffected. **Bank sync's posted
  dates must not be converted blindly:** SimpleFIN sends them as timestamps
  (`SimpleFinProvider::day()`) and banks mostly report dates, so reading them in UTC is probably
  correct, and a per-user conversion would move them back a day. Verify against real feed data
  first. **Not** a change to `app.timezone`, which reinterprets every stored timestamp.
- **Shared logins (reviewer, contributor).** Low priority: build only when someone asks, and do not
  propose it. Most of the cost is splitting "signed-in person" from "data owner" across ~75
  `$request->user()` sites. Server-side, a `web`-group middleware refusing writes is a complete
  backstop for a reviewer; demo mode's field lock is its UI. Ship reviewer first.

## Guidance framework

See `docs/guidance-framework.md`, in particular the deficit classes and the volume rule.

- **Per-family suppression.** Each family is kept quiet by hand-written disjointness arguments in
  docblocks; four debt rules and five savings rules now carry them, plus `enactment-stale` exists
  partly to avoid growing the debt family. A mechanism is now cheaper than the next argument.
- **Priority bands.** Priorities are loose integers (5–80). Bands (onboarding, plan and execution,
  structural, opportunity, hygiene) would keep a growing list ordered.
- **One projection per snapshot.** A cold snapshot runs thirteen `RetirementProjector::outlook()`
  calls and two insurance projections over every scenario. Needs a per-snapshot store rules ask for
  a projection from. Trap: a container-scoped memo outlives the user in tests, where
  `RefreshDatabase` reuses ids (the guidance cache rule).
- **Act in place.** A rule that has already computed its answer offers it on the nudge ("Use
  $189.50/mo") behind a confirm modal. Needs a per-rule action contract and would be guidance's first
  domain write. Candidates: the two charge rules, `debt-paid-off` with no goal involved.
- **Help topics for the remaining rules** (`GuidanceRule::helpKey()`). A rule about a feature the
  reader may meet first in the nudge earns one; a rule about something they built does not.
- **Email for `backfill-history`.** One `channels()` line; held back until the digest has earned
  trust on dated rules.
- **A general banner component.** The views hold ~140 hand-rolled `alert alert-*` blocks;
  `<x-guidance-banner>` is shaped for guidance, so this is a question of what the general one is.

### Candidate rules

Each names the signal it would read. Class letters are the deficit classes.

| Key | Class | Signal | Note |
|---|---|---|---|
| `promo-apr-expired` | C | `promoExpired()` and the debt untouched since `promo_ends_on` | |
| `promo-relief-ending` | C | `promoPayByRelief()` rows with the promo ending within N months | quote `delta` |
| `debt-freed-payment-idle` | E | A debt reached its target and nothing rose to absorb the payment | build with extra-payment stacking |
| `no-extra-payment` | E | Simulate at a nominal extra and quote time and interest saved | premise stale until stacking exists |
| `uncleared-piling-up` | F | `currentBalance()` vs `clearedBalance()`, or old Uncleared rows | accounts |
| `uncategorized-transactions` | A | Uncategorized rows this year above a threshold | `ledger-review-overdue` covers synced rows only |
| `ledger-ahead-of-worksheet` | C | Ledger totals for cells with no `tracking_entries` row | CTA is the month strip's Fill from ledger |
| `ledger-disagrees-with-worksheet` | C | A stored cell differs from the ledger total by > X% | phrase as worth a look |
| `import-lapsed` | F | An account that was imported into, last import > ~60 days | |
| `overdrawn-account` | C | `currentBalance() < 0` on checking, savings or cash | |
| `thin-cash-buffer` | D | Liquid balances under a month of budgeted outflow | read the emergency-fund ladder's fund where one exists |
| `closed-account-nonzero` | F | Inactive account with a non-zero balance | |
| `budget-over-allocated` | B | `BudgetRemaining` < 0 for the current year; amber band as branching copy | highest value of the budget set |
| `income-not-budgeted` | A | No income budgeted while expenses are | |
| `nothing-to-savings` | B | No transfer budget while Budget Remaining > 0 | CTA a savings goal |
| `budget-chronically-wrong` | C | A line over its prorated budget in ≥ 3 months | CTA the planner |
| `budget-never-spent` | E | Under ~40% of expected with ≥ 6 months gone | |
| `spending-untracked-category` | A | Tracking on a line with no budget | |
| `savings-rate-falling` / `-negative` | D / B | `savingsRate()` trend, or below zero | null income reads as unknown |
| `discretionary-heavy`, `fixed-cost-heavy` | E / D | Spend share by `show_as` | descriptive, never scolding |
| `big-mover` | C | `topMovers()` top row past a dollar and a percent floor | |
| `estimates-never-refined` | F | Estimated tracking rows unchanged for N months | |
| `year-half-tracked` | A | Low tracking coverage with ≥ 6 months gone | one of this or `track-last-month` |
| `goal-deadline-passed` | C | `target_date` passed and not funded | `goal-behind` leaves this case alone |
| `goal-not-linked` | A | Manual goal unchanged for months while Accounts is on | accounts |
| `term-policy-expiring` | C | A term policy on the active plan ending within ~2 years | must suppress against `insurance-coverage-runs-out` |
| `whole-life-coverage-stale` | F | `coverageIsStale()` | |
| `scenario-on-no-coverage-baseline` | A/D | Plans exist but none is active, need > 0 | phrase as a question |
| `insurance-link-broken` | F | Any projector row with `link_broken` | |
| `over-insured` | E | No gap all horizon and cover well above the peak need | needs a generous floor |
| `self-insured-year-reached` | E | Self-insured year passed while premiums are paid | ask first what act goes unrecorded, not for a `done` state (`docs/enactment-rules.md`) |
| `surplus-unassigned` / `next-best-dollar` | E | Unassigned Budget Remaining, ranked buffer → high-APR debt → retirement gap → goals | one nudge naming one destination |
| `income-up-plan-unchanged` | E | Income YTD above budget while transfers are flat | |

Fold rather than add: `goal-overfunded` into `revisit-savings-goal`, `no-goals-at-all` into
`nothing-to-savings`. Data the app lacks: paydays. (The employer match now has a rate and a cap, so
the match left unclaimed is shown where a match is recorded; `no-employer-match` still only asks,
because it fires where none is — the match rule in `docs/retirement-rules.md`.)

### Adoption candidates

Rules that point a reader at a tool they are not using, from evidence elsewhere in their data (the
adoption rule in `docs/guidance-framework.md`; `debt-unplanned` is built). One rule per tool, Class A.

| Key | Tool | Evidence | Note |
|---|---|---|---|
| `savings-without-goal` | Savings goals | No open goal, and a visible Savings account above a floor, or a `transfer`-concept line ("To Savings") budgeted this year | money set aside with no purpose recorded; disjoint from `nothing-to-savings` (its opposite) |
| `retirement-unplanned` | Retirement | No `RetirementAccount` and no `RetirementPlan`, and a visible Investment account, or a line named 401(k)/IRA/Retirement with money on it | an investment account may be a brokerage, so the copy asks |
| `giving-tool-off` | Giving (module) | Offered and off for this reader; a line named Charity/Donations/Tithe/Giving/Church with money this year | not bare "Gifts", which is presents; the module branch of the adoption rule |
| `life-insurance-tool-off` | Life insurance (module) | Offered and off; a line named Life Insurance with money this year | they pay for cover the needs analysis would size |
| `debt-without-asset` | Assets | An open debt named or categorised as a mortgage or auto loan with no `asset_id` | net worth shows the loan but not the home or car |
| `imports-could-sync` | Bank sync | Bank sync offered; an account imported into in 3 of the last 4 months with no remote link | Class E rather than A |

Not adoption rules: a **card balance alone** (a pay-in-full card has one; why `debt-not-in-plan`
was dropped for `debt-unplanned`); **health insurance**, which has no standing signal that passes the
honesty test, so its moment, open enrollment, is a seasonal sign-in prompt candidate
(`docs/prompt-rules.md`); **mortgage payees** as debt-advisor evidence, until someone asks to plan a
mortgage there.

## Backfilling history

See the backfill rule in `docs/tracking-worksheet-rules.md`.

- **QFX / OFX / QIF import.** A ledger feature for the Quicken, MS Money and GnuCash end of the
  market (every budgeting app named in Interop exports CSV). `external_id` takes an OFX `FITID`.
  Costs: `StagesCsvUploads` assumes CSV; the mapping step is column indices; the date formats lack
  OFX and QIF forms; OFX 1.x is SGML, not XML. As the third consumer of the CSV seams it should
  bring the format registry `docs/csv-import-rules.md` names. A parser library would be the first
  non-Laravel dependency, so decide that deliberately.
- **Estimated years in the Summary report.** The Planner flags a figure fed by an estimate; the
  Summary's multi-year sections say nothing. Per-figure, not a whole-year badge.
- **A tracking start date.** An optional per-user month before which the current year is not
  expected to hold tracking, so the dashboard widgets stop naming those months as untracked and
  guidance stops asking for them. Raised by a December newcomer told to track November. Decide
  first how it meets the first-run setup's "Record what you spent last month" (the first-run setup
  rule), the reports' tracked-month counts, and its default (account creation, or none).

## Interop

Arriving with a year of history should cost minutes and leaving should be possible, so neither is
a reason not to try the planning half. Export (ledger CSV and QIF) and remembered mappings are built.

- **Bank sync** (`docs/bank-sync-rules.md`):
  - **Plaid, committed, beside SimpleFIN.** Each user is offered one provider
    (`users.bank_sync_provider`, `finuoso:bank-provider` and the card's one-way Move, built). There is
    no self-service way back to SimpleFIN, since that would be a provider picker. What remains:
    - The adapter, on the widget connect seam (`CspAllowances`, `WidgetNonces`, `verifyConnect()`,
      `bank-widget.js`). Its proof is the server-side token exchange. Settle in the sandbox: date
      windows (`/transactions/get`) or a cursor (`/transactions/sync`), the sign of money out,
      update mode for Reconnect, the OAuth redirect URI, and the popup under
      `Cross-Origin-Opener-Policy`. Each connected item is billed monthly, so revoke on disconnect
      (`/item/remove`) is a cost control. A bank Plaid cannot reach points to CSV import.
  - **How long a consent record outlives a closed account.** Open, to investigate. `bank_consents`
    rows null their `user_id` on account deletion and are otherwise kept forever, with the IP and
    browser they were given from, so a provider can still be shown the agreement (the consent rule).
    Settle what Plaid's addendum actually requires a record to be kept for, then either age the rows
    out or drop their IP and browser once the account is gone. The privacy page's "Three things
    outlive a deleted account" changes with it.
  - **Reconciliation.** Does not exist; the provider's reported balance is stored on
    `remote_accounts` as the figure to compare against. Also what gates inline ledger edits.
  - **MCC as a category hint** beside `category_hint` in `ImportCategoryResolver`.
  - **A queue worker of its own** (`queue:work --queue=bank-sync`, `onQueue()` on
    `SyncBankConnection`) once volume makes syncs delay mail.
  - **A first feed into a ledger opened at today's balance counts its history twice.** The
    own-history rule (`BankConnector::ownHistoryStart()`) starts a feed into a ledger with no rows of
    its own at everything received, up to 90 days, but `Account::currentBalance()` is
    `starting_balance` plus every transaction and `started_on` bounds nothing. A ledger made by the
    first-run setup or the Accounts page with today's balance therefore ends that far off the bank.
    *Create a new ledger* is right because `createLedgerFor()` opens at the bank's balance less the
    staged rows. The fix belongs in the start the page suggests for such a ledger (or in rebasing its
    opening balance on link). The setup's accounts step points at a new ledger until then.
  - **Readiness-review leftovers:** posted dates are read as UTC dates, which is probably right (see
    per-user timezone before changing it); synced transfers are never paired;
    a new ledger's type is guessed from its name; staging is one SELECT per row.
- **The worksheet's view of pending rows.** Bank sync keeps pending rows in staging, so nothing
  feeds the worksheet. If that changes, decide it once for the ghosts, the clear-impact count,
  `adoptLedger()` and `MonthlyCashFlowWidget`.

## Mobile app

A native Expo app for the hosted instance, proprietary and in a private repo, speaking only to
`/api/v1` (`docs/api-rules.md`). Jobs: quick capture, a glance plus notifications, the bank-sync
review queue.

- **Phase B, the app.** Gate before starting: a passkey sign-in on a real iPhone and Android phone
  against a test deployment, and a token dying at suspension and at sign-out-everywhere.
- **Endpoints the review queue needs:** held review, suggestion review, a counts summary, edit and
  delete of a plain transaction, and sync now. Shape them from the prototype; additive only.
- **The app draws the tracked-month glance.** `/api/v1/glance` now carries `months_tracked`,
  `untracked_months` and the `…_tracked` figures beside v1's calendar ones; the app should draw
  those, as the web widget does, and name the untracked months the way the widget's gap line does.
- **A claimed https redirect** (universal links / app links) instead of `finuoso://`.
- **App Store 4.8.** Hide the Google button when the login page is reached from an OAuth
  authorize request, so the app uses Finuoso's own accounts. Decide before submitting.
- **Account deletion from the app** by opening `/settings/data`; no API endpoint needed.
- **Phase C, push.** A `PushChannel` gated by env, content-free payloads, a device-token table and a
  manifest entry, with the privacy policy updated in the same change.
- **App use counts as activity for the digest.** A throttled last-seen stamp in the `api` group, so
  someone who reads the app daily is not mailed. Decide whether push replaces the digest for them.

## LLM access (MCP server)

Built for 0.4 behind `FINUOSO_MCP_ENABLED`; see `docs/mcp-rules.md`.

- **MCP Apps UI** for the retirement chart first (affine and cheap), as hand-written SVG: the
  package's helpers load Tailwind and non-CSP Alpine from CDNs, which the CSP rule refuses. After
  0.4.0, checked through a live claude.ai connection the way the 2026-12-13 test was
  (`docs/mcp-rules.md`).
- **Client ID Metadata Documents** after 0.4.0. Needs a fetch of a stranger-named URL (bank sync's
  SSRF discipline), a client repository in front of Passport's rows, and a new `oauth-token` limiter
  key.
- **A one-click install link** on the Security tab, and a local stdio transport as the
  household-only option.

## Optional tools

See `docs/module-rules.md` and `docs/giving-rules.md`.

- **Giving:** what was actually given per cause (needs a payee-match field on `giving_causes`); pace
  through the year; a year-end summary with a deductible flag and CSV; a widget, guidance rules and
  an explainer, each tagged `module()`; causes as sub-items of the linked line.
- **Delete a tool's stored data**, the `LedgerDataPurger` counterpart. Deferred: visibility-only is
  the safe default and account deletion covers "forget everything".

## Categories

- **Archive a category** as a third choice in the delete confirmation: keep history, stop offering
  it. One boolean in the `accounts.active` idiom (no soft deletes). The feature is
  `createBlankBudget` and `copyBudgetFromYear` skipping it; the rest is every picker, the
  spotlight's options **and** `settingsRules()`, and both importers. Settle first: in a year with
  data it is shown, badged and read-only; reports must keep it.
- **Aliases on rename.** An alias follows the id, so an old import name can read oddly after a
  rename. Low stakes.

## Budget planner

See `docs/budget-planner-rules.md`.

- **Multiple budgets for one year.** The year is a budget's identity in the unique keys, the
  remembered year and `<x-year-nav>`. Shape: a parent table with today's rows under it. Settle first
  whether tracking is per budget or per year; that decides the migration.
- **Per-user thresholds** for Budget Remaining's warning and the worksheet's variance tints, in one
  `debt_plan_settings`-shaped table, edited from Settings → General.
- **CSV export of the planner**, through `CsvWriter`.
- **Planning into a year that already exists**, which is the Reset Budget question rather than the
  next-year wizard's.

## Budget report

- **Recurring charges:** a stored item-to-merchant link (the schema change the first pass avoided);
  the charges in the Planner's CSV; an explainer for the cadence test if asked; DemoSeeder history
  long enough to show one. A guidance rule for a charge that stopped must pass the honesty test.
- **Forecast:** a cumulative left-over chart; a savings-goal figure on *Where it could go* that
  follows goal status.
- **Plan Accuracy and Month in Review:** a typical-miss chart; top payees for the month; year
  arrows that carry the month; Month in Review's lines linking to Category Detail.
- **Category Detail:** a payee opening the ledger filtered to it.

## Tracking worksheet and import

See `docs/tracking-worksheet-rules.md` and `docs/csv-import-rules.md`.

- **Copy a month onto other months.** The selection strip makes the UI cheap. It must write
  `TrackingSource::Estimate` (a seed to edit, not a record), and its confirm must name overwrites
  apart from writes. Designed for a partly tracked year; an empty one is the backfill wizard's.
- **A budget hint a phone can read on a cell with no ledger activity.** The ledger popover carries
  it where there is one; elsewhere it is still only the hover `title`.
- **The numbers behind the charts:** CSVs of the debt payoff schedule, the retirement series
  (including the fan) and the insurance needs grid, all already computed.
- **A ledger PDF statement** through the browser print pipeline, as the report does it.
- **Locale-aware number parsing.** `parseNumber` refuses a decimal comma rather than guess. The fix
  is a per-import locale choice on the upload screen, never inference from a cell.
- **Account-number guard on import**, as a per-row mark and a count in the preview with a tighter
  threshold than typed fields. Deferred because bank memos routinely carry check numbers.
- **Classifier and suggestions:**
  - Grow `CategorySynonyms` from real misses; avoid ambiguous words.
  - Tune the fuzzy tiers once there is an accepted/overridden signal (dismissed suggestions are half
    of it).
  - Derive rules across a file's payees in the CSV preview, as the suggestion review does for
    synced rows.
  - A descriptor shorter than a table key never matches it (`delta air` vs `delta air lines`).
    Measure first; it costs coverage, not correctness.
  - Refresh the merchant table and show `MerchantLexicon::asOf()`.
  - A second tier (pure-PHP n-gram over the same dataset, ≤1.5 MB) only once the lexicon is
    measured on real statements.
  - Suggest a category during manual entry, only once the tier is measured.
  - Delete a rule from the preview: a deliberate gap. If added, a confirm naming how many rows it
    releases.
  - `historyFor()` scans every categorized row per preview with no payee index. Do not add a stored
    merchant key until the scan is actually slow.

## Debt advisor

See `docs/debt-rules.md`.

- **Timed plan actions.** Every action applies at month 0. A lump sum in month 6 or a future rate
  change needs an `$events` parameter in `DebtPayoffCalculator::simulate()` and a `start_month` per
  action. Blocks several offer-analyzer items below.
- **Leave recognized interest out of the charge forecast.** `CardChargeObserver` counts every outflow
  on a linked card, interest included, while the engine also charges interest from the APR, and
  `ChargeNotice::interestCaveat()` can only ask the reader to turn the figure down. Since
  `App\Support\InterestCharges` (built for `debt-unplanned`) recognizes the rows, the observer could
  skip them and the caveat could go.
- **`promo_starts_on`**, so deferred interest already accrued on a running promo is exact rather
  than a floor.
- **Extra payment that stacks on the monthly amount**, as a conditional top-up triggered by data the
  app has (a budget surplus, a freed payment), not a checkbox. Project it as two runs, with and
  without, and never let that band read as a probability. The `extra_payment` columns and
  `simulate()`'s `$extra` are kept for it.
- **The monthly pool shared by debts and goals**, a budget-level allocation surface.
  `PaymentCapacityService` is its first piece; the Debts tab's *Use it as your monthly amount* and
  `DebtBudgetSurplusRule` are the next consumers.
- **Pay-by residues:** a partial transfer still counts the whole source's cost, and
  `OfferAnalyzer`'s current-payment figures sum `minimum_payment` rather than asking the engine.
- **Read the issuer's minimum** for a linked card, rather than a typed figure.

## Offer analyzer

- **Competing offers.** The chart already takes N series; the cost is turning
  `TransferOfferVerdict` from a comparator into a ranker, which is where advice gets worse.
- **A verdict that follows the slider**, as a per-point verdict in the payload. Never recompute the
  copy in JS.
- **Needs timed actions:** slipping back to minimums after month N; transferring now vs after paying
  down; a charge that starts again once a card is clear.
- **A per-category charge worksheet** for a card, so an issuer's interest line is not counted twice.
  Lands in `ChargeDerivation`'s JSON with no migration.
- **Rate surfing**, only ever as a labelled optimistic assumption.

## Retirement planner

See `docs/retirement-rules.md`.

- **A glide path over the projection.** A preset resolves at today's distance from retiring and
  then runs one rate for forty years. Build it with the next item, as a mix series on
  `ProjectionState`.
- **σ follows a `ReturnChange` milestone.** `ReturnSequence::draw()` fixes one σ per phase, so a
  move to safer money at 75 changes the rate but not the fan. Best done by making `ReturnChange` a
  mix change. Touches `simulate()` and the sequence only.
- **Per-account drawdown**, which needs a fixed-weight withdrawal rule (pro-rata is not affine) and
  an answer for one account draining first.
- **Milestone guidance:** an income stream with no end date; a retirement-anchored milestone on a
  strategy since applied. Bump `CACHE_VERSION`.
- **Reordering milestones.** Rare; remove and re-add meanwhile.

## Assets

See `docs/asset-rules.md`.

- **Equity and loan-to-value on a secured debt's row.** Needs the net-worth-only rule widened
  deliberately, and the isolation test's list edited.
- **An `asset-value-stale` nudge**, yearly on `valued_on`, the `goal-balance-stale` shape.
- **Seed the retirement *sell the house* milestone** from an asset's value, once, on click.
- **Sold rather than deleted** (`sold_at`), only once net worth keeps a history.
- **A help topic** for `/assets`.

## Savings goals

See `docs/savings-goal-rules.md`.

- **A job-loss runway source.** Needs one new input, the income that would continue, which does not
  belong inside a savings goal.
- **A percentage-of-a-typed-base source** (a down payment). Derives from nothing the app holds;
  maybe a calculator beside the amount rather than a source.
- **A linked insurance goal** on the needs-analysis page, rather than a sixth source.
- **`InsuranceGap` is expensive** (a full projection); a widget wanting a derived target needs a
  cheaper path.
- **The leftover after closing a linked goal.** Only manual goals can take it today; the general
  answer is the monthly pool.
- **Emergency-fund ladder:** the reader's own approach (debt-first, balanced, saving-first) as a
  `user_settings` column read by `EmergencyLadder::floorOf()`; the reader's own high-rate line; a
  "what is modest for me?" calculator seeded from deductibles, with any ranges bundled, dated and
  cited; an "this is my emergency fund" flag for a flat-target goal.

## Life insurance

See `docs/insurance-rules.md`; the guidance candidates are listed above.

- **A COLA on drawdown income** as its own `cola_pct`; the workaround is an unlinked Alternate
  income with a growth rate.
- **A savings goal as an Asset.** Needs a year series first; settle what an ongoing goal's looks like.
- **Feed the retirement links from the real drawdown series**, so `retirement_income` and
  `retirement_total` stop being alternatives. Mind the matrix rule: a balance never feeds a
  cumulative kind.

## Health insurance

See `docs/health-insurance-rules.md`.

- **What-ifs:** the month an event happens; per-plan prices on an event; correlation between people;
  a heavier tail.
- **New views:** a who-wins map; which estimates matter most (a tornado); when the money goes out.
- **Outlay chart:** premium and medical inflation; a fair investment comparison (needs a tax
  treatment of investment income); a year-by-year HSA walk that draws down.
- **Remember chart controls** (the outlay's level and horizon, the curve's view) through
  `ViewPreference`, once someone misses it.
- **Coverage options:** coordination of benefits; HSA catch-up per adult; employer money that varies
  by tier; a dependent aging off mid-year.
- **From phase 1:** apply the chosen plan to the budget behind a preview; a dashboard widget;
  guidance (open enrollment, HSA room); out-of-network computation; plan-rule refinements (copay then
  coinsurance, ER copay waived on admission, separate Rx deductible); inputs (a reality-check
  category picker, a state-taxes-HSA flag, the Social Security wage base, reordering needs).
- **IRS limits** each year: 2028's HSA figures in spring 2027, its FSA limit that autumn.

## Follow-ups

See `docs/enactment-rules.md`.

- **A dashboard widget**, built knowingly: it competes with Next Steps, and a `WidgetRegistry` key
  can never be removed.
- **A richer `due_on` source** than `pay_by_date`.

## Show my math

See `docs/explain-rules.md`. Explainers worth building next:

- **The offer-analyzer verdict** (a Rule): `TransferOfferVerdict`'s decision tree plus the level-payment
  solve behind `OfferAnalyzer::clearingPayment()`.
- **The payment axis** (a Method): `PaymentAxis`'s grid and zones.
- **The ongoing-charges figure**: `CardChargeObserver`'s transactor test and gross/net median.
- **Insurance line-item resolution**, one layer below the receipt: `InsuranceNeedsProjector::resolveSeries()`'s
  per-kind link dispatch and standalone-liability amortization.
- **`RetirementSpendEstimator`'s three-source waterfall.**
- **`retirement.allocation` for a strategy course.** It describes the accounts as they stand, but the
  Monte Carlo footer offers it from a dialog that may be about a strategy, whose σ comes from
  `RetirementStrategy::volatility()` and a glidepath-resolved mix. Take the course key as an input and
  resolve the mix through `RetirementAxis::courses()`, as `retirement.simulation` takes live inputs.

## Dashboard

- **Widget suggestions, as a guidance rule (0.5.0).** Suggest a widget when the reader has the data
  it would show and does not have it on the dashboard, e.g. open debts and no Debt Payoff widget,
  with **Add** and **Not now**. Debt Payoff stays out of `WidgetRegistry::DEFAULTS` meanwhile, since
  not every user has debts. Constraints from what exists:
  - **Never re-suggest a widget the user removed.** Today removal deletes the row
    (`DashboardWidgetController::destroy()`), so nothing remembers it; the rule needs a per-type
    record of removal, and Restore defaults must not clear it. The same lesson as the Next Steps
    backfill migration: a widget that comes back after it was removed is the one behavior a
    dashboard widget must not have.
  - **Not now is remembered per widget.** `user_nudges` holds one answer per (user, rule key), so
    either one rule per suggestible widget type or a subject on the answer row; "Not now" for Debt
    Payoff must not silence a later suggestion for another widget.
  - **Add places the widget**, not just links to the add modal. That makes it guidance's first
    domain write, so it shares the per-rule action contract with *Act in place* above.
  - The suggestion is a data condition on the *suggestion*, never on the layout: the dashboard
    still renders exactly the saved rows (seeded once, `docs/frontend-rules.md`).
- **Widget sizing** (normal/wide, a `settings.size` key).
- **Per-widget display options** (how many rows, which year).
- **An insurance scenario spotlight.**
- **Multiple named dashboards**, only if a real need shows up.

## Settings

- **Currency and locale.** `Number::currency()` takes the framework default, and `money-cell.js` and
  `import-preview.js` also format in the browser.

## Layout

See `docs/frontend-rules.md`.

- **An `auto` fit mode** for `<x-grid-zoom>` that re-fits on rotation. A computed level cannot be
  server-rendered, so it flashes on load.
- **Safe-area inset** in landscape on notched phones (`viewport-fit=cover`). Measure on a device
  first.
- **`<x-toolbar-actions>` on the worksheet, planner and report.** The planner hides buttons by id in
  Edit Categories mode, and the component renders each action twice, so those bindings move to
  `[data-toolbar-action]`. Measure the breakpoint against the grid's width, not the viewport.
- **Ledger date-range presets** (This month, Last 90 days, Custom…) in
  `_filter-fields.blade.php`, as a new rung in `LedgerFilterLadder`. The app has no date library;
  adding one would be the first.

## Transaction ledger

- **Inline editing of payee, memo and amount**, generalizing `money-cell.js`'s loop to text. An
  amount must keep `TransactionController::update()`'s split guard, and a transfer row needs
  `TransferService`'s dual write and category lock. Category is done, on a lighter path; do not fold
  it in.
- **Reconciliation**, then gate inline and modal edits on it. No such concept exists yet.
- **Bulk:** memo (nobody has asked); a date shift (relative, and moves rows out of the filter); across
  accounts (really a global search page); undo (needs soft deletes on `transactions`).
- **Payee rules** (the ledger-rule rule in `docs/csv-import-rules.md`; writing one from a row, from a
  selection, and naming the rule that matches a row are built):
  - **Offer a rule just after a category change** on a row (the inline picker or the edit dialog).
    Deferred twice for the same reason: a rule list that grows faster than it earns its keep is worse
    than none. If built: only when the payee already has another row in the same category, never
    pre-ticked, and a refusal recorded as `dismissed_suggestions.kind` `rule`, which already exists, so
    a one-off is not asked about again.
  - **Amount or direction conditions** ("VENMO *JANE DOE*, outflows under $50"). A rule is a substring
    and nothing else; this needs columns on `category_rules`, the matcher, the Import Memory card and
    both authoring dialogs. Wait for a reader with a payee that files two ways by amount.
  - **Reach across accounts.** `GET rules/reach` and *file waiting* read this account only, while a
    rule is per user. Widen both together, and name the account in the counts.
  - **Who filed a row.** The dialog re-matches rules as the page is drawn, so it can only say *files*
    or *would file*. Saying *filed* needs a rule id stored on the row by each writer (sync, CSV,
    *file waiting*), which no one has needed yet.

## Developer stack

Found during the claude.ai test on 2026-12-13. None reaches a self-hosted or hosted install.

- **The entrypoint opens the OAuth key files to 666.** Its dev branch runs
  `find storage … -type f -exec chmod 666` on every start (`docker/php/entrypoint.sh`), and
  league/oauth2-server refuses a key file more open than 660, so every `app` restart breaks MCP and
  the client API with a 500 until `chmod 600 storage/oauth-*.key`. Deployed installs sign from the
  `PASSPORT_*_KEY` variables, never files. Exclude `oauth-*.key` from the chmod.
- **`TRUSTED_PROXIES` in the dev `.env` is never read.** `bootstrap/app.php` reads it when the
  kernel is built, before `.env` loads, and `compose.dev.yaml` has no `env_file` to make it a real
  variable, as `compose.yaml` does. Only a tunnel or proxy in front of the dev stack needs it.
- **The dev SQLite has no busy timeout.** `compose.yaml` sets `DB_BUSY_TIMEOUT` to 5000, the dev
  `.env` sets nothing, so an assistant's parallel tool calls collide on the rate limiter's `cache`
  row and answer 500 ("database is locked"), as plain browsing did once too. Set it in
  `.env.example`, or in `compose.dev.yaml` beside `DB_CONNECTION`.

## Declined — do not propose without new evidence

- **A standing outlier rule over stored history**, or any guidance that false-positives whenever
  life changes (the honesty test). Likewise `duplicate-payees`.
- **`strategy-costs-more`** (avalanche vs snowball): the payoff order is always avalanche now
  (`docs/debt-rules.md`).
- **A live debt ↔ savings-goal link**: see the debt–savings contact rule.
- **A fixed-dollar allocation shift milestone**: `min()` is not affine. If ever wanted, recompose on
  the server on slider release with a visible loading state.
- **An amount × payment heatmap** in the offer analyzer, and **a JSON recompute endpoint** for its
  curve (build that only if `TransferAnalyzerTest`'s query budget starts failing).
- **iCalendar export of follow-ups**: Google ignores VTODO. Milestones as dated follow-ups go with it.
- **A cross-comparison side-by-side** in health insurance.
- **Deleting orphaned spotlights automatically**: the degraded card with *Choose another* says what
  happened.
- **An offline service worker**: every page is server-rendered.
- **Paycheck recognition from the merchant table**: its employers are invented. A keyword tier on
  `payroll` / `dir dep` is the honest version if ever needed.
- **A public extension API for modules**: only after two modules ship with no change to `Module`, and
  only as operator-installed packages.
- **Holdings, price or market-assumption feeds**: figures are bundled, dated and cited.
- **MCP write tools that move money**, ever; any other write goes through a Finuoso preview
  (`docs/mcp-rules.md`).
