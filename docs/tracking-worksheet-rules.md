# Tracking worksheet rules

The load-bearing reasoning behind the tracking worksheet and the history that feeds it
(`/tracking`, `/backfill`, `BudgetVarianceService`, `TransactionSummaryService`,
`resources/js/tracking-totals.js`). Moved out of `docs/architecture.md` verbatim.
Read this before changing anything it covers.

- **Backfill rule**: the app is built to compare years and a new account has none, which is the
  most likely reason a user decides it is not worth their time. `/backfill`
  (`BackfillController@index`, `resources/views/backfill/`) is the surface that closes it, and it
  holds **three doors deliberately side by side** — estimate a year from memory, upload a worksheet
  CSV (straight to the existing `tracking.import.create`, no new code), or adopt a year of ledger
  totals. Three rather than one because the wizard must not pose as the only way in; a future
  importer for the Quicken-shaped formats becomes a fourth here and reshapes nothing. The horizon is
  `config('finuoso.backfill.horizon')`, five years, because `budget-report.js` shades a past bar by
  `7 - yearsAgo` and clamps — a sixth year is drawn the same as the fifth, so offering it would be
  offering work that changes nothing. Every method **clamps** its year and none resolves it: the
  remembered-year rule, applied to a screen whose whole job is visiting 2019.
  The wizard's grain is **per row**: *For the year* / *A typical month* / *Skip*, because a user
  approximating 2023 can answer one of those two for any given category and rarely the same one
  twice. `App\Services\BackfillEstimator` turns those into cells and holds the **seeds**, which are
  what make it twenty-four figures to adjust rather than twenty-four blank boxes (stored figure →
  nearest tracked year, ties to the later one → this year's budget → no seed, and a row with no
  seed defaults to Skip). Every figure is spread **flat across twelve months** — an estimate carries
  no monthly shape, so that year's over/under chart reads level, which is a truthful picture of a
  guess rather than a fabricated one — and **December carries the rounding remainder**, since
  `$1,000 ÷ 12 × 12` is `$999.96` and the four cents would go missing from exactly the column
  (Totals by Year) the user checks it against. Commit is a **merge**, the tracking CSV rule: a
  skipped row writes nothing, so running the wizard can never wipe a year. It is also the one write
  in the app that cannot re-derive from a file, so it validates the posted figures directly against
  `upsertCell`'s own bounds. The review's **Back** is a `formaction` on the same form (the tracking
  import preview's shape), not a link, or going back would re-seed the grid and discard what was
  typed.
  `App\Services\HistoryPlausibilityService` is the coherence half and is deliberately unlike
  `BudgetVarianceService`: it compares against the **median of the user's other tracked years**
  (median, so one freak year cannot move the baseline) falling back to this year's budget, and it is
  **direction-agnostic**, because the question here is whether a figure is *true* rather than
  whether it is *good*. Every answer is advisory — nothing blocks, nothing is corrected, and a null
  reference produces silence rather than a guess. `min_reference` exists because a $30 category
  clears 2.5× on a rounding difference. Both services are **database-free**, taking the two matrices
  the controller fetched once, which is what makes the judgment calls unit-testable.
  Adopting the ledger fills **only empty cells** — not a safety bolt-on but the ghost's own
  semantics (the worksheet is the source of truth) applied to a whole year — and its confirm counts
  on demand behind a disabled button, `BudgetYearDeletionImpact`'s rule.
  `App\Support\TrackingCoverage` is the "6 of 24 categories" figure, `TrackingProgress` asked of
  twelve months instead of one; `byYear()` **omits** an untracked year, so every consumer needs
  `none($total)` and must pass the real category count — a zero total reads as "no categories at
  all", which is a different and much more alarming thing to say.
  `tracking_entries.source` (`App\Enums\TrackingSource`, `TransactionSource`'s shape) is written by
  **all four** writers on every save, not only on create: typing over an estimated cell promotes it
  back to `Manual`, so an estimate decays into real data as the user works. That is what earns the
  column a migration rather than a note. Nothing reads it yet but the coverage summary.
  `BackfillHistoryRule` is the guidance half, and its **gates matter more than its copy** — it stays
  silent until categories, a current-year budget and three tracked months exist, and stops at two
  prior tracked years, which is where `BudgetReportService::topMovers()` stops returning an empty
  collection. Asking a two-day-old account for three years of history is how you lose it.
- **Month-mode rule**: single-month tracking is a **mode on the worksheet**, not a second page —
  one route, one controller, one blade, one set of variance / ghost-accept / CSV / zoom wiring.
  Every query behind the page already loads the whole year, so the mode is a **render-time
  narrowing**: `$months` is `[$month]` instead of `range(1, 12)` and nothing else changes. Two
  consequences worth keeping: `upsertCell` and `TrackingPayload` still return **all twelve**
  variance states and `applyVariance` simply finds no cell for the eleven not rendered, which is
  why the mode needed no server change at all; and the CSV export/import stay **whole-year**,
  because the file is an interchange format rather than a view. The mode earns two columns with
  the room it frees — the ledger's own figure and `<x-tracking-delta>` against the month's budget.
  `App\Support\MonthParam` is `YearParam` applied to one page: an explicit `?month=` is
  remembered for the session, a bare visit reads it back, **only an explicit param writes**, and
  the write endpoint keeps calling `clamp()` so saving a cell cannot move the month the page opens
  on. It is deliberately *not* shared across pages — only the worksheet has months. The progress
  meter ("18 of 24 entered") is what makes a month feel finishable; it counts **categories
  touched**, so an explicit `0` counts, and the browser recounts it from the DOM after each save
  the same way the server counts it.
- **Worksheet summary rule**: the worksheet closes with a **Summary** section — the three
  section totals restated side by side and a bolded, color-coded **Cash Remaining**. It is
  `in − out − transfers`: `CashFlow::unfavorableWhenOver()` is true for `Expense` alone, i.e.
  moving *less* than planned into savings is the bad direction, so a transfer is cash leaving the
  month exactly as an expense is. The figures are the *same accumulators* the per-section footers
  print, carried down rather than recomputed, so the two can never disagree. A month nobody has
  tracked reads as an em dash, not `$0.00` — the convention the Over/Under rows and
  `BudgetVarianceService` already follow. Row labels come from `totalLabel()`, so they speak the
  user's cash-flow vocabulary.
- **Live totals rule**: those aggregate rows — each section's Total and Over/Under Budget, the
  three Summary rows, Cash Remaining, single-month mode's *vs Budget* column and the **Avg/mo**
  column — plus the `.credit` tint on every cell, are
  server-rendered by `_grid.blade.php` and then **recomputed in the browser** after every
  autosave by `resources/js/tracking-totals.js`, called from the page's one `onResult` hook
  beside `applyVariance`/`updateProgress`. The tint is the one state derived from a cell's *own
  value* rather than from a data attribute, and deliberately so — there is no policy to restate,
  only the arithmetic the module already performs four times. It lives in `paintCreditCells()`
  rather than in the page's `applyVariance()` because that is row-scoped and driven by the save
  payload, whose `variance[month]` is null for a category with no budget — which is exactly a cell
  that can hold a credit and still needs tinting. Without it the figure the worksheet exists to produce
  was the only thing on the page that never moved. That module is the JS half of
  `_grid.blade.php` and duplicates its conventions by construction — the em dash for "not
  tracked yet", the U+2212 sign, muted/danger/success, and "tracked means a row exists, and an
  explicit `0` is a row" — the same deliberate duplication `theme.js` carries against
  `theme-boot.blade.php`, so the two must move together. Four things are load-bearing. It is a
  **whole-grid pass on purpose**: the save endpoint never recomputed these at all (it returns
  only the edited row's variance), a full year is 288 inputs, and one pass costs less than the
  `updateProgress()` sweep already in the same callback — scoping it to the edited month and
  flow would save ~90% of ~1ms and buy a second code path that can disagree with the first,
  while repainting from the DOM is self-healing, so an out-of-order save, the ghost-accept ✓
  and anything added later all land correctly with no state to maintain.
  `CashFlow::unfavorableWhenOver()` and each section's monthly target reach it as **data
  attributes** (`data-flow`, `data-month`, `data-monthly-budget`, `data-unfavorable-when-over`,
  and `<x-tracking-delta>`'s own `data-target`), never restated in JS, so the server stays the
  single definition — `TrackingTest` pins that contract, since there is no JS test harness in
  this repo. `class` must stay the **last attribute** on the Over/Under cells, because the
  muted-dash assertion anchors on `class="…">`. And the diff is **rounded to cents on both
  sides**: `$monthlyBudget` is a sum of `annual / 12`, so a section tracked exactly to its
  budget lands a whisker off zero and printed a red `+$0.00`, and rounding only the JS half
  would let a reload flip a tint the user just watched settle. Note the grid **cannot** be
  reached with a bare `.tracking-table`: `sticky-head.js` clones the table *with its className*
  and inserts the copy **before** it, so the first match is a header holding no rows and every
  loop quietly does nothing — invisible to the feature tests, and it surfaces as a *failed
  save*, since `money-cell.js` runs `onResult` inside the save's own try/catch.
- **Avg/mo rule**: the last column is the year's tracked entries divided by the months
  **actually tracked** — not a fixed twelfth like Budget/mo, since a category three months into
  the year has three months of pace to report — and the section and Summary rows divide by the
  months in which *any* category in the section has an entry, not by a per-category count summed
  up. Nothing tracked prints an em dash, and unlike Over/Under it is an **untinted** one: a row
  with no entries has nothing to say rather than something neutral to say. The tint is the
  Over/Under row's own judgment (`CashFlow::unfavorableWhenOver()`, diff rounded to cents before
  its sign is read) applied to a pace instead of a month, and no budget to compare against prints
  untinted. `<x-tracking-avg>` is the cell — `<x-tracking-delta>`'s shape, `data-target` empty for
  both no-target cases — everywhere but Cash Remaining's, which has no target and so is tinted by
  its own sign, with the class on the `<td>` rather than an inner span so the server and
  `paintCashRemainingAvg()` write the same element. It is the one live figure that is *not* a
  statement about the rendered grid, and that is what `data-off-months` on each category row is
  for: single-month mode renders one of the twelve months the average covers, so the Blade ships
  the other eleven's stored amounts (`Money::plain`, a month with no entry **absent** rather than
  zero, which is exactly the denominator) and `readGrid()` folds them in. In full-year mode the
  map is empty and the attribute is not emitted at all. Nothing can stale it mid-session, since
  only a rendered month is editable. Shipping them beats the alternatives considered — returning
  the averages in the save payload would need a query across the whole section per keystroke and
  would give the Avg column a second mechanism, while leaving it server-only is the bug this
  replaced.
- **Credit rule**: a worksheet amount is **signed**. A negative is a *credit* — a refund, a
  chargeback, a corrected double charge — and is the honest record of a month that ran the other
  way; the app said "worksheet amounts are magnitudes" until 2026-08-16 and that claim is gone from
  every rule below. A cell therefore has three states, not two: no row (*not tracked yet*), a row
  holding `0` (*nothing happened*), and a row holding a negative (*money came back*). The bounds are
  **symmetric** (`min:-999999999`) at all three writers — `TrackingController::upsertCell`,
  `BackfillController::validatedRows`, `TrackingCsvService::parseMonths` — so the too-large guard
  still works in both directions; a bare `numeric` would let `-9999999999` through. Nothing needed a
  migration: `tracking_entries.amount` was always a signed `DECIMAL(12,2)` with no CHECK. Two
  consequences worth knowing. `resources/js/money-input.js`'s `cleanMoneyValue` must return a lone
  `-` rather than `''` — it runs on every `input` event, so the old guard erased the minus as it was
  typed and a user typing `-50` silently stored `+50`, which made a negative literally unreachable
  from the keyboard however permissive the server was. And the tint is `.currency-input.credit`
  (`--bs-info-bg-subtle`), which is uncontested precisely because the budget-variance rule declines
  to judge a credit at all. The one thing that stays a magnitude is a **budget**: a plan for
  negative spending is meaningless, and the figure is `levelFor()`'s divisor, so
  `BudgetEntryController` and `BudgetItemController` keep `min:0` deliberately.
- **Tracking rule**: an explicit `0` is a stored amount; only clearing a cell deletes the row.
  The budget planner's amounts are *not* deletable this way: a cleared cell there **stores
  `$0.00`**, which is a value and not a deletion — the `budgets` row survives with its note and
  its sub-items, and `Reset Budget` remains the only thing that removes rows. The two pages differ
  because the states differ. On the worksheet a missing row means *not tracked yet* and is
  genuinely distinct from "spent nothing", which is why `BudgetVarianceService` and the Over/Under
  rows print an em dash for it. In the planner a `$0` row and no row at all are the same figure
  everywhere money is added up (`totalsForYear()` and `ytdComparison()` are both
  `SUM(COALESCE(...))`), so there is no third state to preserve. Hence the **blank-amount rule**:
  `_category-row.blade.php` renders zero as an **empty box over a `0.00` placeholder** whichever
  of the two it is, so funding a category is typing rather than overwriting, and `money-cell.js`
  runs on `blank: 'null'` with the planner mapping that null to `0` so blank round-trips instead
  of springing back. Three sites write that field — the server's render, the Amounts toggle and
  `applyBudgetResponse` — and all three go through `amountFieldValue()` and `rebase()` its result,
  or money-cell's baseline drifts from the box and a clear costs a redundant save. None of it can
  move a figure: every total on the page sums the row's `data-amount`, which stays the annual
  truth (`"0.00"`), never the field's text. The one place the distinction still bites is
  **presence**: a `$0` row keeps the year in the picker, 422s `POST /budget/{year}`, prints
  `$0.00` in the Previous Year and next-budget columns, and is overwritable by copy-year — all
  deliberate, and all listed against `totalsByYear()`'s docblock.
- **Month-actions rule**: a month column heading is a **selector**, and the two things that can
  be done to a selection are **Clear entries** and **Fill from ledger**. They are one feature
  because they are the two halves of one round trip: a stored cell suppresses its ghost, so
  clearing is the only way back to *what does my ledger say*, and filling is what accepts the
  answer. Before them the ledger cost one click per cell, which is why a fully-ledgered month
  stayed un-accepted and the ghost's deliberate exclusion from every total bit hardest exactly
  where the data was best.
  The controls live in **their own strip between the toolbar and the grid**, never in
  `.grid-toolbar` — the ledger bulk-edit rule's reasoning, and that row is already carrying the
  zoom control, the View menu and the CSV pair. It is deliberately **not sticky**, which is the
  one place it parts company with the ledger's bulk bar: that one is sticky because a bulk edit
  is something you scroll *down* to do, while a month is picked from its column heading, which
  is at the top of the grid where the strip already is. The selection is a `Set` in
  `resources/js/tracking-months.js` and a class on the cells, **not** a `ViewPreference` key —
  it fails that registry's own test exactly as the ledger's bulk mode does, since a selection
  made in a session that ended has no business greeting the reader next week.
  Four things are load-bearing. **Clear deletes rather than writing zeros**, and the contrast
  worth knowing is `TrackingCsvService::commit()`, which writes a firm `0` for a vacated cell
  for the *opposite* reason — an import saying "this is genuinely empty" must not have its old
  figure re-offered. The tracking rule's three states are what let the two coexist: no row is
  *not tracked yet* and is what summons the ghost, a `0` is *nothing happened* and suppresses
  it. Clear means the first, so it deletes; a note goes with its row exactly as it does when a
  single cell's amount is cleared, and `TrackingClearImpact` counts notes separately because
  nothing else on the screen would say so. **Fill is the backfill hub's own
  `adoptLedger()` scoped to the ticked months**, not a second copy of the only-empty-cells rule:
  `MonthKeys::only()` is applied before `withoutOccupiedCells()` and on the same line in
  `ledgerImpact()`, so the preview and the write stay one computation — the property that pair
  has always had and the one most easily lost by teaching a second caller the same filter. It
  keeps that endpoint's `accounts-enabled` gate, and the button and its modal are rendered
  together or not at all; **Clear is not gated**, since removing your own figures has nothing to
  do with the ledger. **Single-month mode's whole difference is one absent attribute**:
  `data-month-select` is missing from the table, so the module binds nothing and the CSS draws
  no pointer cursor, and the strip is rendered live against that one month instead. A heading
  that could not mean anything is not offered as a control, and it cost an `@unless` rather
  than a branch. And **`sticky-head.js` now mirrors each source cell's `className` onto its
  clone** — the copy is built once from `cloneNode`, so without it a selected column loses its
  highlight the moment the real headings scroll under the navbar. The clone stays inert
  (`aria-hidden`, `pointer-events: none`) and the module binds its listener to the table
  *element* rather than delegating from `document`, so a click can never land on a copy of a
  heading; while the copy is showing, the strip naming the months is what carries the state.

- **Ledger → worksheet rule**: the worksheet is the source of truth. Transaction totals never
  write `tracking_entries` *on their own*; they render as ghost placeholders (with an accept ✓) in
  empty cells and as a variance hint (dashed border) when a stored cell differs, and any cell
  with a ledger figure carries a `.cell-ledger-btn` opening the transactions behind it
  (`GET /tracking/{year}/{category}/{month}/transactions`, behind `accounts-enabled`; see the
  ledger popover rule in `docs/frontend-rules.md`). That list comes from
  `TransactionSummaryService::cellBreakdown()`, built on the **same private query builders**
  `totalsForYear()` sums, so its `total` is the ghost's figure by construction rather than by a
  second copy of the split and sign rules. The one writer is an explicit act — **Fill from ledger** /
  `BackfillController::adoptLedger()`, which stores them as `source = Ledger` rows into empty
  cells only. Totals count **every transaction status**, exactly as `Account::currentBalance()`
  and every other balance reader do (only the ledger header's secondary "Cleared:" line, via
  `clearedBalance()`, filters); imports arrive `Cleared` and nothing writes `Pending` today, so
  whether a *pending* row should feed a ghost is a bank-sync question, recorded in ROADMAP.
  Totals are **signed by the category's cash flow and no longer clamped**: a month whose refunds
  outrun its charges comes back negative and offers a negative ghost, where the old `max(0, …)`
  produced `0`, was then dropped from the array by `if ($amount > 0)`, and so rendered
  *indistinguishable from a month with no ledger activity at all* — no ghost, no hint, an em dash in
  single-month mode's Transactions column. An **exact-zero net is still omitted**, deliberately: a
  ghost is a suggestion, "your ledger nets to precisely $0.00" is not one worth making, and
  `BackfillController::adoptLedger()` `create()`s rows straight from these strings, so fabricated
  `$0.00` rows would inflate `TrackingCoverage` on nothing. Note `_grid.blade.php` decides the
  variance hint by comparing the two producers **as strings**, which is why both now go through
  `App\Support\Money::plain()` — it folds `-0.0`, and `"-0.00"` against `"0.00"` would paint a
  dashed border over a cell holding nothing.
- **Provisional-figure rule** (the visual half of the ghost, and it spans three surfaces):
  *italic means a figure that is present but is **not counted***. The worksheet ghost is italic
  because no total on the page sums it until the ✓ writes a real cell — `readGrid()` in
  `tracking-totals.js` reads `input.value` only, never `placeholder` or `data-actual`, and the
  Blade sums only `$entry`. The tracking import preview says the same thing the same way: a
  `kept` cell is `fst-italic` precisely because that import does *not* write it — and the italic
  comes **off** the moment the user ticks a vacated cell, because from then on it will be. That is
  the rule holding rather than bending: the italic tracks *will this be written*, not *is this an
  old figure*, which is why the class sits on the `.zero-keep` span rather than on the cell. See
  the vacated-cell rule in `docs/csv-import-rules.md`. The **life
  insurance needs grid draws the identical shape and means the opposite** — its un-overridden
  years are the projector's own figures and *are* counted, so they are upright
  (`.currency-input.projected`, `app.scss`) and there is no ✓ to press, only an override to
  type. The two shared `has-ghost` and its one italic rule until they were split; do not
  re-merge them on the grounds that the markup matches, because the markup matching is the
  whole problem. The needs-grid half is pinned in `LifeInsurancePageTest`, this half in
  `TrackingGhostTest`. The ✓ itself carries the second signal and needs room to: it is
  absolutely positioned over a right-aligned monospace input, so `.tracking-table
  .currency-input.has-ghost` buys it a `padding-right` gutter — **scoped to `.tracking-table`
  on purpose**, since the bare `.currency-input.has-ghost` ties the `down(md)`/`down(sm)` rules
  that come later in the file and would lose the gutter on every phone.
- **Budget-variance rule**: a tracked cell tints when it deviates *unfavorably* from `annual
  budget ÷ 12` — `budget-warn` at 15%, `budget-alert` at 25% (`config('finuoso.budget_variance')`).
  "Unfavorable" is `CashFlow::unfavorableWhenOver()`, the same predicate the budget report uses.
  Only cells with a stored entry are evaluated (a blank month is "not tracked yet", not "spent
  nothing"), and a zero/absent budget yields no state. A **credit is excluded exactly as a missing
  cell is**: once actual and target sit on opposite sides of zero, `abs($delta) / $target` measures
  the crossing rather than any overrun, and the tell that it was never measuring the intended thing
  is that it *inverted by cash flow* — on Income and Transfer every credit was unfavorable and blew
  past `alert_pct`, painting red at a meaningless percentage, while on Expense it silently never
  tinted at all. The guard is in `levelFor()`, so `annualLevel()` and the planner's Previous Year
  column inherit it and `OverBudgetRule` stops firing on credits for free; `$ytd` still accumulates
  the credit, so a later month's hint quotes a running figure that can go *down*, which is the
  honest reading of a year with a refund in it. That exclusion is also what leaves the cell
  background free for `.credit` (see the credit rule). `upsertCell` returns the whole row's
  recomputed variance via `App\Support\TrackingPayload::make()` — an edit shifts the running YTD
  figure every later month's hint quotes — which keeps the math server-side only. The hint rides
  on the input's `data-budget-hint`; where the cell has a ledger button, the popover's header
  carries it (the ledger popover rule in `docs/frontend-rules.md`) and the cell has no `title`, and
  elsewhere the `title` is the hint alone (`refreshTitle` in the page's JS, `$title` in the grid).

## The worksheet page itself

`TrackingController` — cells tint by budget variance; a toolbar matching the budget planner's carries Export/Import and a **View** dropdown holding both `tracking.*` view preferences — the Full year / This month radio pair and the Group headings switch. One dropdown rather than a button group plus a loose switch, for the planner's reason: the toolbar already carries the zoom control and the CSV pair, and a new toggle should be another row in the menu rather than another control competing for width the grid wants. The mode stays a *radio pair* because "Full year" and "This month" name two views; a switch would have to be labeled for one and mean the other when off. The category column and the section headings are pinned (`.tracking-table .sticky-col`, and a sticky inline-block for a heading, since a `colspan` cell has nothing to slide within); compact density drops the month inputs' borders, keeping the two where the border *is* the signal (`:not(.variance):not(:focus)`). Optional **group headings** are a *rendered row* rather than a CSS toggle (unlike the planner's), because the per-section running totals are accumulated as the rows are emitted; `Category::ordered()` already sorts by `group_name` before `sort_order`, so the rows arrive clustered either way and only the heading is added. See the month-mode rule and the summary rule
