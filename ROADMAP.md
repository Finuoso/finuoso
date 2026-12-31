# Roadmap

Agreed work not yet built, plus the decisions not to build something, so neither gets proposed
from scratch again. Check the section for an area before proposing work in it, and read the
rules doc it points at. Finuoso is open source (AGPL-3.0); read `CONTRIBUTING.md` first.

Each entry says what is wanted, what blocks it, and any constraint on how. Shipped work is removed
rather than struck through; its reasoning lives in the `docs/*-rules.md` file for that surface.

## Observability

See `docs/status-reporting.md` and `docs/backup-rules.md`, in particular the counts-never-rows rule.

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
- **Bank sync's dates on the reader's clock.** The reader's own day is built (the reader's-day rule in
  `docs/architecture.md`), and bank sync's posted and balance dates were left out of it on purpose.
  SimpleFIN sends them as timestamps (`SimpleFinProvider::day()`) and banks mostly report dates, so
  reading them in UTC is probably correct and a per-user conversion would move them back a day. Verify
  against real feed data before changing it.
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
adoption rule in `docs/guidance-framework.md`; `debt-unplanned`, `savings-without-goal`,
`retirement-unplanned` and `debt-without-asset` are built). One rule per tool, Class A.

| Key | Tool | Evidence | Note |
|---|---|---|---|
| `giving-tool-off` | Giving (module) | Offered and off for this reader; a line named Charity/Donations/Tithe/Giving/Church with money this year | not bare "Gifts", which is presents; the module branch of the adoption rule |
| `life-insurance-tool-off` | Life insurance (module) | Offered and off; a line named Life Insurance with money this year | they pay for cover the needs analysis would size |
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

## Interop

Arriving with a year of history should cost minutes and leaving should be possible, so neither is
a reason not to try the planning half. Export (ledger CSV and QIF) and remembered mappings are built.

- **Bank sync** (`docs/bank-sync-rules.md`):
  - **Plaid, committed, beside SimpleFIN.** Each user is offered one provider
    (`users.bank_sync_provider`, `finuoso:bank-provider` and the card's one-way Move, built). There is
    no self-service way back to SimpleFIN, since that would be a provider picker. The adapter is
    built and proven in the sandbox (the Plaid adapter rule). What remains:
    - **Production access** from Plaid, and a production run on the test environment before the
      hosted instance offers it.
    - **The OAuth popup in Safari and on a phone.** Proven only in Chromium on a desktop. If one
      fails under `Cross-Origin-Opener-Policy: same-origin`, the fix is a redirect URI (an OAuth
      return page) or a scoped `same-origin-allow-popups` on the Accounts page.
    - **Webhooks** (`SYNC_UPDATES_AVAILABLE`, `ITEM_LOGIN_REQUIRED`) instead of the six-hourly poll,
      once volume makes it worth a public endpoint.
    - A bank Plaid cannot reach points to CSV import.
  - **Reconciliation.** Does not exist (see "Transaction ledger"); the provider's reported balance is
    stored on `remote_accounts` as the figure to compare against. Also what gates inline ledger edits.
  - **MCC as a category hint** beside `category_hint` in `ImportCategoryResolver`.
  - **A queue worker of its own** (`queue:work --queue=bank-sync`, `onQueue()` on
    `SyncBankConnection`) once volume makes syncs delay mail.
  - **Transfers, what 0.5.1 left.** Pairing a card payment grew into three things, built together: a looser
    link between a transfer's two sides, one optional category on the side that counts it right, and the
    offer itself (`docs/transfer-rules.md`). Still to do:
    - **Linking two rows by hand,** for a pair the offer cannot see. `TransferService::link()` does the
      write; what is missing is a way to choose the other row.
    - **Pairing savings and loan transfers.** Their wording says less than a card payment's, so the check
      needs real descriptors first.
    - **Transfers in the phone app.** The API still refuses to edit or delete one, and sets a category on
      the outgoing row only.
    - **An IRA withdrawal on the Cash Flow card.** `MonthlyCashFlowWidget` leaves out every transfer, so one
      filed as income shows on the worksheet and not there.
    - **Whether the category's side is always right.** Automatic for now; revisit on reports. Testing turned
      one up, spending that comes back to checking, and it is fixed (the category side rule).
    - **What a card payment paid down (0.6).** Pay $500 of which $350 is new purchases, and only $150 is
      paydown. A category on the payment counts all $500, so the purchases count twice. The paydown is the
      payment less that card's new purchases and interest, which its ledger already holds, and a debt can
      name both its card (`account_id`) and its budget line (`category_id`). So the worksheet can suggest
      the figure on that line and the payment stays without a category. **Open:** a calendar month is not a
      statement, so someone who pays in full would see small ups and downs. No statement date is stored; it
      needs one, or an average.
  - **The drift notice on real feeds.** Built and tested on made-up feeds only (the drift-notice rule).
    Before a release carries it, watch a few live accounts for a week, a card with pending charges among
    them: it should name real differences and stay quiet otherwise. If it cries wolf, wait for a second
    reading that disagrees.
  - **A real card's signs.** Check one payment, one refund and one purchase on the test environment once
    Plaid grants production access, before the hosted instance offers it. The sandbox sends its card
    payment with the wrong sign (the Plaid adapter rule).
  - **Readiness-review leftovers:** posted dates are read as UTC dates, which is probably right (see
    "Bank sync's dates on the reader's clock" before changing it); staging is one SELECT per row.
- **The worksheet's view of pending rows.** Bank sync keeps pending rows in staging, so nothing
  feeds the worksheet. If that changes, decide it once for the ghosts, the clear-impact count,
  `adoptLedger()` and `MonthlyCashFlowWidget`.

## Mobile app

A native Expo app for the hosted instance, proprietary and in a private repo, speaking only to
`/api/v1` (`docs/api-rules.md`). Jobs: quick capture, a glance plus notifications, the bank-sync
review queue.

- **Phase B, the app.** Gate before starting: a passkey sign-in on a real iPhone and Android phone
  against a test deployment, and a token dying at suspension and at sign-out-everywhere.
- **An endpoint for the category suggestion review**, once the app wants more than one row at a time.
  Additive only. `GET /counts` is where its count belongs.
- **A claimed https redirect** (universal links / app links) instead of `finuoso://`.
- **App Store 4.8.** Decide before submitting whether to turn on `FINUOSO_API_HIDE_SOCIAL_SIGN_IN` (the app
  sign-in rule in `docs/api-rules.md`), so the app uses Finuoso's own accounts. Someone with only Google
  needs a password or passkey first.
- **Account deletion from the app** by opening `/settings/data`; no API endpoint needed.
- **Phase C, push.** A `PushChannel` gated by env, content-free payloads, a device-token table and a
  manifest entry, with the privacy policy updated in the same change. Decide whether push replaces
  the digest for someone who has the app.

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
- **Drop `giving_plans.category_id` (0.7.0).** It held a plan's one budget line until 0.6 gave every
  line a `giving_plan_lines` row, and nothing has read or written it since. It waited because a
  rollback moves code and not schema: 0.5 selects and saves the column, so dropping it in 0.6 would
  have broken giving after a rollback. A 0.7.0 rolls back to 0.6, which does not use it.
  - **To build:** a migration dropping the foreign key and the column, and the `omit` entry for it in
    `UserDataManifest`. Version 1 exports still convert, since the shim reads the file.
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

- **Recurring charges:** the charges in the Planner's CSV, and an explainer for the cadence test if
  asked. The stored link and the rule for a charge that stopped are part of "Bills & Subscriptions".
- **Forecast:** a cumulative left-over chart; a savings-goal figure on *Where it could go* that
  follows goal status.
- **Plan Accuracy and Month in Review:** a typical-miss chart; top payees for the month; year
  arrows that carry the month.

## Bills & Subscriptions

Agreed 2026-12-29. **Phase 1 is 0.6.0**, and **Phase 2 is a later 0.6.x.** The page and its records are
built: adding a bill by hand, its due dates, marking one paid, skipped or changed, pausing and ending. Its
rules are in `docs/bills-rules.md`. What is left extends the recurring-charge rule
(`docs/budget-planner-rules.md`), which reads what repeats in one budget line and stores nothing.

### Paychecks (0.6.0), ahead of Phase 1

Agreed 2026-12-31. A user may budget the whole paycheck instead of take-home pay, and nobody has to. The
mark on a line is built (the paycheck rule in `docs/budget-planner-rules.md`). Next, in order:

1. **Break down a deposit by hand.** A button in the split editor: enter the deductions and the gross is
   worked out. Split lines may be negative on a **deposit only**, with no new table. Both `abs()` calls on
   split lines in `LedgerExportService` drop the sign and must go.
2. **Save it as my paycheck.** A `bills` row with money coming in, its lines in a new `bill_lines` table,
   and a Paychecks section on `/bills` that the yearly cost leaves out. *Use my paycheck* fills a later
   deposit, puts the difference on gross, and marks that payday received. *Twice a month* arrives here, on
   Add Bill as well.

Phase 1 below then covers both directions: a matched payday **offers** the breakdown and never applies it,
and the budget link offers yearly figures line by line.

### Phase 1 (0.6.0), in build order

1. **Suggestions from the ledger.** `RecurringChargeObserver` reads the lines it is handed and skips
   uncategorized rows, so a merchant filed under two lines, or none, is missed. Read a merchant across the
   whole ledger, keeping one cadence test for both callers.
   - Add twice a year (car insurance). Add weekly and every two weeks only where the amount holds steady,
     or every grocery store becomes a bill.
   - **Add**, **Not now**, or **Don't suggest again**, kept per merchant and frequency so a yearly charge
     refused does not silence a monthly one, and listed in Settings → Import Memory with Forget. It needs
     its own table, since `dismissed_suggestions` requires a category.
2. **Matching.** Merchant, a window of days around the due date, and the amount (loosely where it varies)
   mark a date paid, due or not seen. A match can be undone, and one transaction pays one bill. On an
   account kept by hand, **Record payment** opens the transaction form filled in. An Upcoming dashboard
   widget.
3. **The budget link.** An itemized line's item can point at a bill: the stored link the recurring-charge
   rule left out. Both writers that copy items (`YearNavigationService`, `NextYearPlan::write()`) carry it.
   A changed price **offers** the new figure and never moves the budget by itself (the charge-basis rule's
   explicit act), and the line's *Everything else* item keeps its total honest.
4. **The budget by month.** One shared service answers what a line's budget is in a given month: its bills
   in the months they fall due, the rest of the budget spread evenly. It lands alone, because it moves
   figures on most reports.
   - Every reader that divides a budget by 12 to judge a month moves to it together, or two reports
     disagree about one line: `BudgetSummaryService`, `BudgetProjectionService`, `BudgetFocusService`,
     `BudgetVarianceService` (and so `OverBudgetRule`), `BudgetMonthReviewService`,
     `BudgetCategoryReportService`, `BudgetAccuracyService`, `BudgetSeasonalityService`,
     `BudgetReportService`, `BackfillEstimator` (Fill from budget), the worksheet's `_grid` and the
     "Budget / 12" CSV headings. A reader that wants a monthly *rate* (`PaymentCapacityService`, the debt,
     goal and retirement reconcilers) keeps 12.
   - **The client API keeps its old figures' meaning.** `/glance`'s `expected` fields are published as the
     budget prorated by months, and v1 cannot change what a field means, so publish the new measure under
     names of its own, there and on `GET /budget/{year}` (the budget-lines rule in `docs/api-rules.md`).
   - The projection reads what is paid plus the dates still to come. That fixes two limits of *Paid a few
     times a year* (`categories.irregular`): it stops `pace` and nothing else, so the line still reads as
     over budget for months, and a premium that moved from October to March is counted twice, once as paid
     and once from last year. **Keep the checkbox** for lines with no fixed dates, such as travel; a line's
     bills win over it.

Three more things ship in 0.6.0:

- **Price increases and "not seen since".** Guidance about bills the reader saved, never about a merchant
  the ledger merely repeats, which is what lets it pass the honesty test. "Not seen" speaks only once the
  account holds newer transactions than the due date, so a stopped sync raises nothing, and it never says
  "cancelled" (the recurring-charge rule). A bill whose amount varies raises no price increase.
- **Setting aside for a big bill.** A `GoalTargetSource` that takes a savings goal's target and date from
  an annual bill. A recipe like the others (the derived-target rule): when the bill changes, the goal
  offers the new figure.
- **Renewal and trial-end reminders**, ahead of the date by a choice kept on the bill. Next Steps carries
  them. `Channel::Email` adds the weekly digest, which reaches only a reader who has gone quiet
  (`docs/prompt-rules.md`), so it is a backstop and not the reminder. Copy must not promise an email.

### Phase 2 (a later 0.6.x)

- **A low-balance warning.** The lowest an account will reach before the next payday. Paydays are the
  data the candidate guidance rules lack. Settle first what it says when an account's spending is mostly
  unscheduled: bills alone understate what leaves, so the figure must say what it leaves out.
- **Debt payments as bills.** A debt has a minimum payment and a budget line but no due day. The debt
  stays the owner of the amount. A synced card payment is two rows until pairing is built ("Pairing a card
  payment"), so build on that and do not match around it.
- **A connector tool** listing upcoming bills: read-only, with its bounds, in `docs/mcp-rules.md`.
- **Client API endpoints** for the mobile app: upcoming bills, and marking one paid or skipped. Additive,
  under a scope (`docs/api-rules.md`). Push reminders wait for the app's `PushChannel`.

### Its own decision, not scheduled

- **Posting a bill to the ledger automatically.** Opt-in per bill, for an account kept by hand, and never
  for one a bank feed writes to. Posted **on** the due date, not before, since totals count every status,
  and marked so it can be told from a typed row. Settle first what a later CSV import does with it: the
  near-match tier looks three days either side, and a bill paid a week late falls outside that.

## Tracking worksheet and import

See `docs/tracking-worksheet-rules.md` and `docs/csv-import-rules.md`.

- **An opt-in "Done" checkpoint for a month.** Today a month counts in the reports once it has begun and
  holds any entry (the month-status rule), so a half-entered month counts as a whole one. This lets the
  reader say when a month is finished. Not "Cleared", which is a ledger transaction status.
  - A setting, off by default; while it is off nothing changes. While it is on, only Done months count,
    every total, average and budget-to-date figure uses the same months, and the page says which are
    waiting. Turning it on lists the finished months that hold entries, already ticked, to confirm.
  - **It always asks; no month becomes Done by itself.** The app offers "Mark November done?" once a
    finished month has an entry in every category in use. With some blank, `track-last-month` lists them
    and offers "Mark done, count these as $0". A month can be reopened at any time.
  - **"Count these as $0" writes real zeros** in the blank cells, since an entered `0` is already an
    answer (the tracking rule). A zero also hides that cell's ledger suggestion, so the prompt names the
    categories that have one before it writes. **Not:** reading the blanks as zero, which would count
    figures the worksheet does not show.
  - **Editing a Done month leaves it Done**, so a corrected typo does not drop a month from the reports.
    Clearing its last figure reopens it, and the app says so.
  - The current month can be marked Done by hand, but the app never offers it. A future month cannot be.
  - On the worksheet a month that holds figures but is not Done takes the same gray as one not counted,
    labeled "not done": gray keeps one meaning, that the reports leave the month out.
  - **The forecast and the Next-Year Planner estimate a month that is not Done**, as they do one nobody
    has entered, and the page says so. Today one entry makes the month count and its blanks read as $0
    (the year-end projection rule). The cost: a large expense already entered in that month is missing
    from the forecast until the month is Done, so the page should say its figures are waiting.
  - Needs a table, covered by export, restore and account deletion, and one source of counted months for
    the reports, the dashboard, the client API and the MCP tools. `BudgetSummaryService::trackedMonths()` is
    the start of one, but the projection, the forecast, the planner and other services query
    `tracking_entries` themselves, so begin by listing every reader of that table.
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
- **`promo_starts_on`**, so deferred interest already accrued on a running promo is exact rather
  than a floor.
- **Extra payment that stacks on the monthly amount**, as a conditional top-up triggered by data the
  app has (a budget surplus, a freed payment), not a checkbox. Project it as two runs, with and
  without, and never let that band read as a probability. The `extra_payment` columns and
  `simulate()`'s `$extra` are kept for it.
- **The monthly pool shared by debts and goals**, a budget-level allocation surface.
  `PaymentCapacityService` is its first piece; the Debts tab's *Use it as your monthly amount* and
  `DebtBudgetSurplusRule` are the next consumers.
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

## Your situation

See `docs/situation-rules.md`. A new fact needs a reader first.

- **An assistant's view of it.** No MCP tool reports the profile, so an assistant asks again. Settle
  which scope covers personal facts before adding one.
- **Retired and still projecting to a later age.** `employment` retired beside a retirement age still
  ahead is a contradiction worth a question; keep it apart from `retirement-age-reached`.
- **A partner's birth date**, with *Couples* under Retirement planner.

## Retirement planner

See `docs/retirement-rules.md`.

- **Costs that end.** After 0.5.0. A milestone mirroring `IncomeStream`, with a start, an end and its
  own growth.
  - Start from the reported case, not yet reproduced: a mortgage ending in January 2030 whose payment
    stayed in retirement spending. The worksheet drops a debt only when it names a budget category and
    clears by the retirement year, so find which condition it missed.
  - For a debt that clears later, the worksheet offers to move the payment into a cost ending at payoff.
  - For someone retiring before 65, it asks what health cover costs a month until then: typed, or copied
    from a health comparison, never a suggested price. The copy says Medicare has premiums too.
- **Couples.** After the item above. A partner's birth date on `situations`; their retirement and
  plan-until ages on `retirement_plans`; an owner on each account whose contributions and match stop at
  the owner's date, in `simulate()` and `basis()` alike; a partner's-age milestone anchor. Withdrawals
  start at the user's date, and nothing changes while these are blank.
  - The horizon covers the longer of the two lives, only once the partner's plan-until age is given.
    Pay the partner earns after the user retires is an income milestone.
  - Also reads these: the Monte Carlo cache key, strategies, life insurance's linked retirement totals
    (`InsuranceNeedsProjector` passes contributing months to `valueAt()`, so leave `valueAt()` alone),
    export and restore, the explainers, the MCP tools and the demo seeder.
  - Leaves out survivor benefits, spousal Social Security, joint brackets and withdrawal order.
- **Before either of those two ships:** `RetirementDrawdownTest` still matches to the cent with them in
  play, a plan using neither projects as before, the suite passes on MySQL for couples, and the upgrade
  notes warn that an older version cannot read what they store.
- **The year on an age-anchored chart tick.** `RetirementAxis::ticks()` rounds months to a year, so
  late in the year an age reached in March 2033 is titled 2032. A calendar-year anchor already uses
  the year it names.
- **A glide path over the projection.** A preset resolves at today's distance from retiring and
  then runs one rate for forty years. Build it with the next item, as a mix series on
  `ProjectionState`.
- **σ follows a `ReturnChange` milestone.** `ReturnSequence::draw()` fixes one σ per phase, so a
  move to safer money at 75 changes the rate but not the fan. Best done by making `ReturnChange` a
  mix change. Touches `simulate()` and the sequence only.
- **Per-account drawdown**, which needs a fixed-weight withdrawal rule (pro-rata is not affine) and
  an answer for one account draining first.
- **Word the retirement question with the bank's own subtype.** After 0.5.0. Plaid says 401(k), IRA or
  brokerage, so the list of unlinked investment accounts could say so beside each one. It words the
  question and never answers it (the ledger link rule).
- **An *Other investments* line in net worth**, apart from Accounts, once enough people mark accounts
  *Not for retirement* to want it.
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
- **A saved scenario that counts a linked account twice.** The setup leaves out a ledger linked to a
  retirement account, but a scenario saved earlier, or a row added by hand, can still follow both that
  ledger and the retirement total. Warn on the row, as the pot and drawdown pair does.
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
  amount must keep `TransactionController::update()`'s split guard, and a transfer row goes
  through `TransferService`, which locks an amount a bank recorded. Category is done, on a lighter path; do not fold
  it in.
- **Reconciliation (0.6.0 or later)**, then gate inline and modal edits on it: statement by statement,
  locking what is reconciled, and finding the transaction behind a difference. No such concept exists yet.
  What exists corrects the balance only: *Doesn't match your bank?* (the set-from-bank rule in
  `docs/bank-sync-rules.md`).
- **A typed row from before the starting balance. Skipped for now (2026-12-29).** A row typed by hand and
  dated on or before `balance_as_of` moves today's balance, even when the starting balance already held it.
  CSV imports and feeds do not have this problem: their rows go through `OpeningBalance::absorb()`, and a
  typed row never does.
  - **Why skipped:** the set-from-bank dialog already repairs it, and the fix is one more question while
    typing a transaction, one that takes some accounting to answer. **Revisit when** people report balances
    that moved after they typed in an old transaction.
  - **If built, ask about the result, not the accounting:** "This is from before your starting balance.
    Should it change today's balance?", answered "No, keep it at $1,000" or "Yes, lower it to $960".
    **Not:** a checkbox reading "Already cleared, and included in my starting balance", the first design.
  - **"No" does four things:** saves the row as cleared (or Cleared is off by its amount), takes it out of
    the starting balance, marks it `in_opening`, and moves `started_on` back if the row is older. Reports
    count the row either way.
  - **What the question starts on.** A new row starts on "Yes", since it starts uncleared. A row dated back
    into that period follows its status: "No" when cleared. A row already there shows how it is counted now,
    so editing its memo changes nothing, and a bank row that posted late keeps counting.
  - **Still open:** transfers. The client API keeps today's behaviour.
- **A memo on each line of a split (0.7.0).** `transaction_splits.memo` exists, but the split editor offers
  only a category and an amount, so nothing fills it in. No migration needed.
  - **To build:** an optional memo per line in the split editor (`ledger-splits.js`), checked in
    `TransactionController::validatedSplits()` and written by `TransactionSplitWriter`. The ledger's search
    and the assistant's `find_transactions` look only at the transaction's own memo, so extend both.
  - **Already reads it:** the CSV and QIF exports, and the tracking cell's transaction list. The CSV and the
    list use the transaction's memo when a line has none; keep that. Splitting and *Remove split* leave the
    transaction's own memo alone; keep that too.
  - **Then the client API:** `memo` on each entry of a transaction's `splits`, null when blank. It is
    additive, and replaces the "not published" rule in `docs/api-rules.md`. The phone app shows it in the
    split's lines. **Not:** publishing it before the editor can write one.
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
