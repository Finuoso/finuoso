# Tracking worksheet rules

The reasoning behind the tracking worksheet and the history that feeds it (`/tracking`,
`/backfill`, `BudgetVarianceService`, `TransactionSummaryService`, `resources/js/tracking-totals.js`).
Read this before changing anything it covers.

## History

- **Backfill rule**: the app is built to compare years and a new account has none, which is the most
  likely reason a user decides it is not worth their time. `/backfill` (`BackfillController@index`,
  `resources/views/backfill/`) closes it with **three doors deliberately side by side**: estimate a year
  from memory, upload a worksheet CSV (straight to `tracking.import.create`, no new code), or adopt a
  year of ledger totals. Three rather than one because the wizard must not pose as the only way in; a
  future importer becomes a fourth and reshapes nothing.
  - **The horizon** is `config('finuoso.backfill.horizon')`, five years, because `budget-report.js`
    shades a past bar by `7 - yearsAgo` and clamps: a sixth year draws the same as the fifth, so
    offering it would be offering work that changes nothing. Every method **clamps** its year and none
    resolves it (the remembered-year rule, on a screen whose job is visiting 2019).
  - **The wizard's grain is per row**: *For the year* / *A typical month* / *Skip*, because someone
    approximating 2023 can answer one of those for any category and rarely the same one twice.
    `App\Services\BackfillEstimator` turns them into cells and holds the **seeds** that make it
    twenty-four figures to adjust rather than twenty-four blank boxes: stored figure → nearest tracked
    year with all twelve months tracked (ties to the later) → this year's budget → no seed, and a row with no seed defaults to Skip.
    The same full-year filter applies to comparisons on Review. A partial target year keeps its stored entries.
    **A seed is a yearly figure, so switching the row's grain converts it** (÷ 12 to a typical month, and
    back) while the box still holds it (`resources/js/backfill-estimate.js`). Left alone, a year's income
    read as a typical month came out twelve times too large. A figure the reader typed is never converted.
  - **Every figure is spread flat across twelve months**: an estimate carries no monthly shape, so that
    year's over/under chart reads level, a truthful picture of a guess. **December carries the rounding
    remainder**, since `$1,000 ÷ 12 × 12` is `$999.96` and the four cents would go missing from exactly
    the column (Totals by Year) the user checks it against.
  - **Commit is a merge** (the tracking CSV rule): a skipped row writes nothing, so the wizard can never
    wipe a year. It is the one write in the app that cannot re-derive from a file, so it validates the
    posted figures against `upsertCell`'s own bounds. The review's **Back** is a `formaction` on the same
    form (the tracking import preview's shape), not a link, or going back would re-seed the grid and
    discard what was typed.
  - **`App\Services\HistoryPlausibilityService` is deliberately unlike `BudgetVarianceService`**: it
    compares against the **median of the user's other tracked years** (so one freak year cannot move
    the baseline), falling back to this year's budget, and is **direction-agnostic**, because the
    question is whether a figure is *true*, not whether it is *good*. Every answer is advisory, and a
    null reference produces silence rather than a guess. `min_reference` exists because a $30 category
    clears 2.5× on a rounding difference. Both services are **database-free**, taking the two matrices
    the controller fetched once, which makes the judgment calls unit-testable.
  - **Adopting the ledger never touches a figure the user typed or imported**: the ghost's own
    semantics (the worksheet is the source of truth) applied to a whole year. It fills empty cells,
    **replaces `Estimate` cells** (bank data for a month beats a share of the budget or a copied
    month) and **refreshes its own `Ledger` cells** where the ledger now sums differently (a later
    posting, split or recategorization), keeping any note on the cell (`WorksheetFill::ledgerPlan()`).
    A `Ledger` cell whose transactions have all moved to another line is **cleared**, or the money sits
    on both lines, but only in a month the ledger still has some total for: a month with none is a
    ledger that was deleted, not a figure that moved. The confirm counts a cleared cell's note apart.
    **Not:** empty cells only, which left a report reading a guess or a stale sum beside the bank data
    that would have corrected it. Its confirm counts each kind apart, on demand behind a disabled
    button, `BudgetYearDeletionImpact`'s rule, and any one kind alone enables it.
  - **`App\Support\TrackingCoverage`** is the "6 of 24 categories" figure. `byYear()` **omits** an
    untracked year, so every consumer needs `none($total)` and must pass the real category count: a
    zero total reads as "no categories at all", a different and more alarming thing to say.
  - **`tracking_entries.source`** (`App\Enums\TrackingSource`) is written by **every** writer on
    every save, not only on create: typing over an estimated cell promotes it back to `Manual`, so an
    estimate decays into real data as the user works. The wizard and the worksheet's Fill from budget
    write `Estimate`; the coverage summary counts estimates, the planner flags a year that holds
    them, the Year-End Forecast and Where to Focus name the lines that hold them, and Plan Accuracy
    leaves them out of both halves of its comparison.
  - **`BackfillHistoryRule` is the guidance half, and its gates matter more than its copy**: silent until
    categories, a current-year budget and three tracked months exist, and stopping at two prior tracked
    years, where `BudgetReportService::topMovers()` stops returning an empty collection. Asking a
    two-day-old account for three years of history is how you lose it.

## The grid

- **Tracking rule**: an explicit `0` is a stored amount; only clearing a cell deletes the row. On the
  worksheet a missing row means *not tracked yet* and is genuinely distinct from "spent nothing", which
  is why `BudgetVarianceService` and the Over/Under rows print an em dash for it.
  - **The planner differs because its states differ.** A cleared planner cell **stores `$0.00`**, a
    value and not a deletion: the `budgets` row survives with its note and sub-items, and Reset Budget is
    the only thing that removes rows. There a `$0` row and no row are the same figure everywhere money is
    added up (`totalsForYear()` and `ytdComparison()` are both `SUM(COALESCE(...))`).
  - **The blank-amount rule**: `_category-row.blade.php` renders zero as an **empty box over a `0.00`
    placeholder** whichever it is, so funding a category is typing rather than overwriting.
    `money-cell.js` runs on `blank: 'null'` with the planner mapping null to `0`, so blank round-trips.
    All three writers of that field (the server's render, the Amounts toggle and
    `applyBudgetResponse`) go through `amountFieldValue()` and `rebase()` its result, or money-cell's
    baseline drifts from the box and a clear costs a redundant save. No figure can move: every total sums
    the row's `data-amount` (`"0.00"`), never the field's text.
  - **Where it still bites is presence**: a `$0` planner row keeps the year in the picker, 422s `POST
    /budget/{year}`, prints `$0.00` in the Previous Year and next-budget columns, and is overwritable by
    copy-year. All deliberate, and listed against `totalsByYear()`'s docblock.
- **Credit rule**: a worksheet amount is **signed**. A negative is a *credit* (a refund, a chargeback, a
  corrected double charge), the honest record of a month that ran the other way. So a cell has three
  states: no row (*not tracked yet*), `0` (*nothing happened*), and a negative (*money came back*).
  - The bounds are **symmetric** (`min:-999999999`) at all three writers
    (`TrackingController::upsertCell`, `BackfillController::validatedRows`,
    `TrackingCsvService::parseMonths`), so the too-large guard works both ways. **Not:** a bare
    `numeric`, which lets `-9999999999` through.
  - `money-input.js`'s `cleanMoneyValue` must return a lone `-` rather than `''`: it runs on every
    `input` event, and erasing the minus as it was typed made a negative unreachable from the keyboard.
  - The tint is `.currency-input.credit` (`--bs-info-bg-subtle`), uncontested because the
    budget-variance rule declines to judge a credit.
  - **A budget stays a magnitude**: a plan for negative spending is meaningless and the figure is
    `levelFor()`'s divisor, so `BudgetEntryController` and `BudgetItemController` keep `min:0`.
- **Budget-variance rule**: a tracked cell tints when it deviates *unfavorably* from its month's budget
  (`BudgetByMonth`; the budget-by-month rule in `docs/budget-planner-rules.md`):
  `budget-warn` at 15%, `budget-alert` at 25% (`config('finuoso.budget_variance')`), "unfavorable" being
  `CashFlow::unfavorableWhenOver()`, the budget report's predicate. Only cells with a stored entry are
  evaluated, and a line with no budget yields no state.
  - **A credit is excluded exactly as a missing cell is.** Once actual and target sit on opposite sides
    of zero, `abs($delta) / $target` measures the crossing, not an overrun: on Income and Transfer every
    credit painted red at a meaningless percentage, while on Expense it never tinted. The guard is in
    `levelFor()`, so `annualLevel()`, the planner's Previous Year column and `OverBudgetRule` inherit
    it. `$ytd` still accumulates the credit, so a later month's hint can quote a running figure that goes
    *down*, the honest reading of a year with a refund in it.
  - `upsertCell` returns the whole row's recomputed variance (`App\Support\TrackingPayload::make()`),
    since an edit shifts the running YTD every later month's hint quotes; the math stays server-side.
    The hint rides on the input's `data-budget-hint`. Where the cell has a ledger button, the
    popover's header carries it beside the ledger's own figures and the cell has no `title`;
    elsewhere the `title` is the hint alone (`refreshTitle`, and `$title` in the grid).

## The totals

- **Worksheet summary rule**: the worksheet closes with a **Summary** section, the three section totals
  side by side and a bolded, color-coded **Cash Remaining**: `in − out − transfers`.
  `CashFlow::unfavorableWhenOver()` is true for `Expense` alone (moving *less* into savings is the bad
  direction), so a transfer is cash leaving the month exactly as an expense is. The figures are the
  **same accumulators** the section footers print, carried down rather than recomputed, so the two never
  disagree. An untracked month reads as an em dash, not `$0.00`, and row labels come from
  `totalLabel()`, in the user's cash-flow vocabulary.
- **Live totals rule**: every aggregate (each section's Total and Over/Under, the Summary rows, Cash
  Remaining, single-month mode's *vs Budget* column, the Avg/mo column) and the `.credit` tint are
  server-rendered by `_grid.blade.php`, then **recomputed in the browser** after every autosave by
  `tracking-totals.js`, from the page's one `onResult` hook beside `applyVariance`/`updateProgress`.
  - **The module is the JS half of `_grid.blade.php`** and duplicates its conventions by construction
    (the em dash for not tracked, the U+2212 sign, muted/danger/success, "an explicit `0` is a row"),
    the `theme.js`/`theme-boot.blade.php` kind of duplication: the two must move together.
  - **A whole-grid pass on purpose.** The save endpoint returns only the edited row's variance, a full
    year is 288 inputs, and one pass costs less than the `updateProgress()` sweep beside it. **Not:**
    scoping to the edited month, which saves ~90% of ~1ms and adds a second code path that can disagree.
    Repainting from the DOM is self-healing: an out-of-order save, the ghost-accept ✓ and anything added
    later all land correctly with no state to maintain.
  - **The credit tint is in `paintCreditCells()`**, the one state derived from a cell's own value. **Not**
    `applyVariance()`, which is row-scoped and driven by the save payload, whose `variance[month]` is null
    for a category with no budget, exactly a cell that can hold a credit.
  - **Policy reaches it as data attributes** (`data-flow`, `data-month`, `data-monthly-budget`,
    `data-unfavorable-when-over`, `<x-tracking-delta>`'s `data-target`), never restated in JS. Where bills
    make the months differ, the row also carries `data-budget-months`, twelve figures. Avg/mo then averages
    the ones for the months tracked, so its target moves as months are filled in.
    `tracking-totals.test.js` covers the month status alone, so `TrackingTest` pins the rest of that
    contract, and `class` must stay the **last attribute** on the Over/Under cells because the muted-dash
    assertion anchors on `class="…">`.
  - **The diff is rounded to cents on both sides**: the target is a sum of twelfths, so a section
    tracked exactly to budget lands a whisker off zero and printed a red `+$0.00`, and rounding only the
    JS half would let a reload flip a tint the user just watched settle.
  - **Never reach the grid with a bare `.tracking-table`**: `sticky-head.js` clones the table *with its
    className* and inserts the copy before it, so the first match holds no rows and every loop does
    nothing. It surfaces as a *failed save*, since `money-cell.js` runs `onResult` inside the save's
    try/catch.
- **Avg/mo rule**: the last column is the year's tracked entries over the months **actually tracked**
  (not a fixed twelfth like Budget/mo: three months into the year there are three months of pace), and
  section and Summary rows divide by the months in which *any* category in the section has an entry.
  - Nothing tracked prints an **untinted** em dash: a row with no entries has nothing to say. The tint is
    Over/Under's judgment applied to a pace; no budget prints untinted. `<x-tracking-avg>` is the cell
    (`data-target` empty for both no-target cases) everywhere but Cash Remaining's, tinted by its own sign
    with the class on the `<td>`, so the server and `paintCashRemainingAvg()` write the same element.
  - **`data-off-months`** on each category row carries the other eleven months' stored amounts in
    single-month mode (`Money::plain`, a month with no entry **absent** rather than zero, which is the
    denominator), and `readGrid()` folds them in. In full-year mode the attribute is not emitted. Only a
    rendered month is editable, so nothing stales it mid-session. **Not:** averages in the save payload
    (a section-wide query per keystroke and a second mechanism), nor a server-only column.

## Modes and month actions

- **Tracking-start rule**: a month from before the account was made is **never called untracked**
  (`App\Support\TrackingStart`). **Why:** a December newcomer was told to track November, and the
  dashboard named eleven earlier months as "not tracked yet" for someone who had not been here for any
  of them. Only the two places that *name* a missing month read it: `TrackLastMonthRule` and the
  Tracking to Budget widget's gap line, with `untracked_months` in `/api/v1/glance` and
  `financial_snapshot` following the widget. **Not:** a setting, a column or a reach into the reports.
  Months tracked from before the start still count everywhere, since the reader chose to fill them in
  (the first-run setup's "last month" step usually), and the reports' tracked-month counts are
  untouched. The start is the account's creation month, and a clock reading earlier than the
  creation sets **no** start, since there it would hide every month asked about. No reader meets
  that, but a restored backup and a test travelling back to a fixed date do.

- **Month-status rule**: the worksheet shows which months the reports count, by the reports' own rule: a
  month counts once it has begun and holds any entry, an explicit `0` included
  (`BudgetSummaryService::trackedMonths()`; `App\Support\TrackingMonthStatus` applies it to the figures the
  page already loaded, and a test holds the two together). A ledger ghost is not an entry.
  - **A gap between tracked months is left out**, like any empty month. **Not:** counting everything before
    the latest tracked month, which reads a month nobody entered as one where nothing was spent and pulls
    every average down. Somebody whose month really was empty enters a `0`, and the heading's title says so.
  - A month left out is shaded down its column and says *not counted* under its name, so the shade is never
    the only signal; its title says why (nothing entered, or not started). The month in progress says *in
    progress* once it holds an entry, because it then counts as a full month. Single-month mode
    has no other column for a shade to stand out from, so it says the same words by the month's name.
  - **The columns are shaded from one attribute**, `data-uncounted` on the table, which
    `paintMonthStatus()` rewrites after a save. **Not:** a class on every cell: `class` on the aggregate
    cells belongs to their own tints. The headings carry a class as well, because `sticky-head.js` mirrors
    `className` onto its copy and never text, which is why both notes are always in the markup.
  - The shade says what the *year-wide* count does. The spending gauge, Where to Focus and Category Detail
    count months with an entry in their own section, so an income-only month is counted here and not there.
- **Month-mode rule**: single-month tracking is a **mode on the worksheet**, not a second page: one route,
  controller, blade and set of variance/ghost/CSV/zoom wiring. Every query already loads the whole year,
  so the mode is a **render-time narrowing**: `$months` is `[$month]` instead of `range(1, 12)`.
  - `upsertCell` and `TrackingPayload` still return all twelve variance states, and `applyVariance`
    finds no cell for the eleven not rendered, so the mode needed no server change. CSV export and import
    stay **whole-year**: the file is an interchange format, not a view.
  - The room it frees earns two columns: the ledger's own figure and `<x-tracking-delta>` against the
    month's budget.
  - `App\Support\MonthParam` is `YearParam` for one page: an explicit `?month=` is remembered for the
    session, a bare visit reads it back, **only an explicit param writes**, and the write endpoint keeps
    calling `clamp()` so saving a cell cannot move the month the page opens on. Deliberately not shared:
    only the worksheet has months.
  - The progress meter ("18 of 24 entered") counts **categories touched**, so an explicit `0` counts, and
    the browser recounts it from the DOM after each save the way the server counts it.
- **Month-actions rule**: a month column heading is a **selector**, and a selection takes **Clear
  entries**, **Fill from ledger**, **Fill from budget** or **Copy a month**. The first two are the
  halves of one round trip: a stored cell suppresses its ghost, so clearing is the only way back to
  *what does my ledger say*, and filling accepts the answer. The third stands in for months nobody can
  reconstruct, and the fourth for months that look like one already tracked.
  - The controls sit in **their own strip between the toolbar and the grid**, never in `.grid-toolbar`
    (the ledger bulk-edit rule's reasoning). **Not sticky**, unlike the ledger's bulk bar: a month is
    picked from its column heading, at the top of the grid where the strip already is. The selection is a
    `Set` in `tracking-months.js` and a class on the cells, **not** a `ViewPreference` key: a selection
    from a session that ended has no business greeting the reader next week.
  - **Clear deletes rather than writing zeros.** No row is *not tracked yet* and summons the ghost; a `0`
    is *nothing happened* and suppresses it, and Clear means the first. A note goes with its row, and
    `TrackingClearImpact` counts notes separately because nothing else on screen would say so. The
    contrast is `TrackingCsvService::commit()`, which writes a firm `0` for a vacated cell for the
    opposite reason: an import saying "this is empty" must not have its old figure re-offered.
  - **Fill is the backfill hub's `adoptLedger()` scoped to the ticked months**, not a second copy of
    its rule: `MonthKeys::only()` is applied before `WorksheetFill::ledgerPlan()` and on the same line
    in `ledgerImpact()`, so the preview and the write stay one computation. It keeps the
    `accounts-enabled` gate, with the button and modal rendered together or not at all; **Clear is not
    gated**, since removing your own figures has nothing to do with the ledger.
  - **Fill from budget is the same rule with the budget as its source** (`App\Support\WorksheetFill`,
    `TrackingController::budgetImpact()`/`fillFromBudget()`): each ticked month's **empty** cells get
    that month's share of the year's budget, as `BudgetByMonth` lays it out (the last month with anything in
    it carries the rounding remainder, so twelve filled months sum to the budget). The backfill wizard spreads
    flat instead, since a guess at a past year has no months to claim, and the confirm shows
    `WorksheetFill::impact()`, the ledger fill's shape. A line with no budget, or a share that rounds
    to nothing, offers no cell, for the exact-zero rule's reason. Rows are stored as **`Estimate`**, so
    typing over one promotes it to `Manual` and the reports that flag estimated years flag these.
    **Not gated** on Accounts: it reads only the budget. **Not:** a `TrackingSource` case of its own,
    which nothing would read differently from `Estimate`. A filled month reads as on budget, which is
    the point of the act and why it is an explicit, confirmed one rather than a default.
  - **Copy a month is the one action that overwrites** (`TrackingController::copyImpact()`/
    `copyMonth()`, `WorksheetFill::copyCells()` and `partition()`). It is meant for a partly tracked
    year whose months look alike; an empty year is the backfill wizard's. Every stored entry in the
    source month, an explicit `0` included, is laid onto each ticked month. A line with nothing in the
    source month is left alone, so a copy never clears a cell. Because it can replace a figure, its
    confirm names **filled** and **replaced** apart, and a cell already equal to the source is neither
    and is left untouched, source and all. Every cell it writes is `Estimate`, as Fill from budget's
    are, and a replaced cell keeps its note: the copy owns the amount, not the cell. The source month
    is a `<select>` inside the confirm, defaulting to the latest filled month before the first target,
    and changing it re-counts, so the confirm never quotes another month's copy. The source is never
    its own target (the server drops it from the selection and refuses a selection of only it). The
    button appears once any month holds a figure, since before then there is nothing to copy.
  - **Single-month mode's whole difference is one absent attribute**: without `data-month-select` the
    module binds nothing and the CSS draws no pointer, and the strip acts on the one month.
  - **`sticky-head.js` mirrors each source cell's `className` onto its clone**, or a selected column
    loses its highlight once the real headings scroll under the navbar. The clone stays inert
    (`aria-hidden`, `pointer-events: none`) and the module binds to the table *element* rather than
    delegating from `document`, so a click never lands on a copy.

## The ledger and the worksheet

- **Ledger → worksheet rule**: the worksheet is the source of truth. Transaction totals never write
  `tracking_entries` on their own; they render as ghost placeholders (with an accept ✓) in empty cells
  and as a variance hint (dashed border) when a stored cell differs, and any cell with a ledger figure
  carries a `.cell-ledger-btn` opening the transactions behind it (`GET
  /tracking/{year}/{category}/{month}/transactions`, behind `accounts-enabled`; the ledger popover rule
  in `docs/frontend-rules.md`).
  - That list comes from `TransactionSummaryService::cellBreakdown()`, built on the **same private query
    builders** `totalsForYear()` sums, so its total is the ghost's figure by construction.
  - The one writer is an explicit act, Fill from ledger / `BackfillController::adoptLedger()`, storing
    `source = Ledger` rows into empty cells and over `Estimate` and stale `Ledger` rows, and clearing a
    `Ledger` row whose total has moved to another line, never touching `Manual` or `Import`. Nothing yet refreshes a `Ledger` cell when a transaction changes on its own;
    the dashed variance hint shows the drift and Fill from ledger corrects it.
  - Totals count **every transaction status**, as every balance reader does (only the ledger header's
    "Cleared:" line filters). Whether a *pending* row should feed a ghost is a bank-sync question,
    recorded in ROADMAP.
  - Totals are **signed by the category's cash flow and unclamped**: a month whose refunds outrun its
    charges offers a negative ghost. **Not:** `max(0, …)`, which rendered that month indistinguishable
    from one with no ledger activity. An **exact-zero net is still omitted**: "your ledger nets to
    $0.00" is no suggestion, and `adoptLedger()` creates rows straight from these strings, so `$0.00`
    rows would inflate `TrackingCoverage` on nothing.
  - `_grid.blade.php` decides the variance hint by comparing the two producers **as strings**, so both go
    through `Money::plain()`, which folds `-0.0`; `"-0.00"` against `"0.00"` would paint a dashed border
    over a cell holding nothing.
- **Provisional-figure rule**: *italic means a figure that is present but is not counted*. It spans three
  surfaces.
  - **The worksheet ghost is italic** because no total sums it until the ✓ writes a real cell:
    `readGrid()` reads `input.value` only, never `placeholder` or `data-actual`, and the Blade sums only
    `$entry`.
  - **The tracking import preview** says the same: a `kept` cell is `fst-italic` because that import does
    not write it, and the italic comes **off** when the user ticks a vacated cell, because then it will
    be. The italic tracks *will this be written*, not *is this an old figure*, which is why the class sits
    on the `.zero-keep` span (the vacated-cell rule in `docs/csv-import-rules.md`).
  - **The life-insurance needs grid draws the identical shape and means the opposite**: its
    un-overridden years are the projector's figures and *are* counted, so they are upright
    (`.currency-input.projected`; the projected-year rule in `docs/insurance-rules.md`). **Do not
    re-merge the two classes because the markup matches**: the markup matching is the whole problem.
    `TrackingGhostTest` pins this half, `LifeInsurancePageTest` the other.
  - The ✓ is absolutely positioned over a right-aligned monospace input, so `.tracking-table
    .currency-input.has-ghost` buys it a `padding-right` gutter, **scoped to `.tracking-table` on
    purpose**: the bare selector ties the later `down(md)`/`down(sm)` rules and would lose the gutter on
    every phone.

## The worksheet page itself

`TrackingController`.

- **The toolbar matches the budget planner's**: Export/Import and a **View** dropdown holding both
  `tracking.*` view preferences, the Full year / This month radio pair and the Group headings switch.
  One dropdown rather than a button group plus a loose switch, for the planner's reason: the toolbar
  already carries the zoom control and the CSV pair. The mode stays a **radio pair** because both
  options name a view; a switch would be labeled for one and mean the other when off.
- **Pinned**: the category column and the section headings (`.tracking-table .sticky-col`, and a sticky
  inline-block for a heading, since a `colspan` cell has nothing to slide within). Compact density drops
  the month inputs' borders, keeping them where the border *is* the signal (`:not(.variance):not(:focus)`).
- **The worksheet's banners speak in one voice and never stack.** A year with no budget gets a grey
  `alert-secondary` note in either case. With figures it names the missing comparison; without, it says
  "{year} has no budget yet. You can track figures here anyway; add a {year} budget to compare against
  it.", linking the planner, or **Add past years** (`/backfill`) for a year before the current one,
  since that page is for filling in a year gone by. **Not:** the yellow "Please create a budget …
  first", which contradicted the worksheet working without a budget. While there are no categories
  only the categories banner shows (the category-onboarding rule).
  - **A budgeted year with nothing tracked gets the start hint** (`#trackingStartHint`): type a month,
    *import from another app or a spreadsheet* (the `bringing-data-in` help topic, which routes to the
    right importer, never the toolbar's Import…, which takes only the worksheet CSV) or *connect a bank*
    (Accounts, only while `CurrentUser::canConnectBank()`; otherwise the clause goes). It clears itself
    with the first stored figure, an explicit `0` included, so no dismissal is stored.
  - **One banner per page.** Categories, then the no-budget note, then the start hint: each condition
    excludes the ones after it (no categories; no budget; budget and no figures), so two never stack.
    **Not:** a general banner component, which ROADMAP holds for later.
- **Group headings are a rendered row**, not a CSS toggle as on the planner, because the section running
  totals accumulate as rows are emitted. `Category::ordered()` already sorts by `group_name` before
  `sort_order`, so the rows arrive clustered either way and only the heading is added.
