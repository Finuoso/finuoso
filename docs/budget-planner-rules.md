# Budget planner rules

The load-bearing reasoning behind the budget planner, the year model it shares with the worksheet
and report, the budget report's pages and the budget's guided flows (`/budget`, `/budget/manage`,
`<x-year-nav>`, `BudgetSummaryService`, `YearNavigationService`, `BudgetReportService`). Read this
before changing anything it covers.

## The year model

- **Year navigation rule**: `<x-year-nav>` serves the budget planner, the tracking worksheet and the
  budget report.
  - The prev/next buttons are **glyphs** (`«`/`»`, `.year-nav-arrow`, equal width) with the year
    they jump to in `title`/`aria-label`. Worded labels made three different widths in one centered
    row, which wrapped on a phone. Only the **year** is a dropdown toggle ("Budget year" is a label,
    not a choice), and its caret is hidden below `md`, where the bold weight is the affordance.
  - The list is `YearNavigationService::navigableYears()`: **every year holding data**, plus the year
    on screen and the current one, so the picker always contains where you are. "Holding data" is
    `yearsWithData()`, the union of budgeted and *tracked* years, and `previousYearWithData()` /
    `nextYearWithData()` read it too, because a picker offering a year the arrows skip is worse than
    not offering it. A tracked year with no budget is an ordinary state: a backfill produces one, and
    so does deleting a year on `/budget/manage`.
  - Two things stay budget-derived on purpose: `latestBudgetYear()` (both callers copy a *budget*
    forward) and `totalsByYear()`, which feeds `/budget/manage`. A screen about budgets lists budgets,
    and `/backfill` lists the rest.
  - The picker closes with a divider + **Manage Budgets**, the scenario switcher's shape: divider only
    when there is a list to divide, the link always, since it is the only way to a year the picker
    does not hold yet. The component has no per-page conditionals; do not start adding them.
  - Its **default slot**, under the title row, carries one figure or control that must stay on screen
    while a long page scrolls: the planner's Budget Remaining chip and the report's *Return to current
    year* button. Neither is full width. The worksheet leaves it empty.
  - The planner's Edit Categories mode swaps the title out and must restore it with `innerHTML`, not
    `textContent`, or the picker is gone for the rest of the visit.
- **Report-vantage rule**: on the budget report the selected year is the **vantage point every
  comparison is made from**, not a scope applied to one block. Selecting 2024 stops the table's past
  columns at 2023, makes the blue pair *2024 Budget / 2024 Actual*, points the next-budget column at
  the first budget after 2024, and compares 2024 with 2023 in Biggest Movers.
  - The exceptions are the two sections that **list** years rather than compare them, Totals by Year
    and Savings Rate by Year, which stay anchored to `now()->year`: there is nothing in them to
    re-point. `BudgetReportService::multiYear()` therefore holds **both** anchors: `$monthsElapsed`
    for the vantage year, `$calendarYear` for those two sections and for the
    `<= now()->year` clamp that keeps a stray future entry off every axis.
  - `BudgetSummaryService::monthsElapsed()` answers **12** for a past year and **0** for a future
    one, so a finished year's "YTD" is its whole year with no new proration, and a future year has an
    empty movers list for free.
  - The actuals column is labeled `YTD` **only** on the calendar year and `Actual` otherwise, and
    shows the muted em dash when `monthsElapsed` is 0: a year that has not happened must not claim
    `$0.00`.
  - From a *future* vantage the calendar year is a past column still in progress, so that column
    carries a `YTD` suffix.
  - The way back is a **solid `btn-primary` of normal width** in `<x-year-nav>`'s slot, primary
    because it leaves a view. It renders only when the report year differs from the calendar year,
    and **outside** the no-categories empty-state branch, or a user in an empty year has no way out.
    Not full width: the band is sticky, and a stretched button would widen the one row with no grid
    under it. It is a plain link, because an explicit `{year}` is what writes
    `YearParam::SESSION_KEY`, so the planner and worksheet come back to today too.
- **Remembered year rule**: the planner, worksheet and report are three views of *one* year, and the
  navbar links to them with year-less URLs, so their `{year?}` controllers resolve through
  `YearParam::resolve()` rather than `clamp()`: an explicit param is remembered in the session
  (`YearParam::SESSION_KEY`) and a missing one reads it back, else the current year.
  - Only an **explicit** param writes. Had the null path saved its fallback, the first bare visit
    would pin the session and a user who never touched the picker would stop following the calendar.
  - Every **write** endpoint keeps calling `clamp()` (aborting on an out-of-range year), so saving a
    cell can never move the year the pages open on.
  - So no link changes: the navbar, the landing redirect and the empty-state links stay year-less.
    The two dashboard budget widgets are the exception: they read `now()->year`, so their links carry
    that year rather than a memory their numbers do not share.
- **Manage Budgets rule**: creating and deleting a budget year live on `/budget/manage`
  (`BudgetYearController@manage`, `budget/manage.blade.php`) and nowhere else.
  - The **next-year wizard** is not an exception: it is the Add modal's fourth option made into a
    flow, lives under this page and takes only a year that does not exist yet, or one made only of
    the first-run setup's untouched placeholders (the placeholder rule). The **first-run
    setup** writes the current year's rows for the categories it creates (and from November next
    year's), which is no more than typing into the planner does (`BudgetEntryController` creates a row
    on the first figure).
  - There is **no Edit**: a year is not a record, only the key `budgets` rows are grouped under.
    Rewriting a year's figures is **Reset Budget**, on the planner, where the year is the one on
    screen.
  - One card per year, stats from `budget/partials/_year-stats.blade.php` (no charts), with
    Worksheet/Report links and Delete in the header. It is fed by `totalsByYear()` +
    `trackedCountsByYear()`, one grouped query each, rather than `totalsForYear()` per year. The join
    in the first is safe only because `scopeForUser` **qualifies its column** (`categories` has a
    `user_id` too).
  - **Two counts deliberately disagree.** "Categories budgeted" is `totalsByYear()`'s `entries`, a
    conditional `SUM` over **non-zero** amounts, so a year of `$0` placeholders (which still belongs
    in the list) reads *Nothing budgeted yet* rather than "9 categories budgeted" beside the em dash
    `BudgetRemaining::budgeted()` prints. The delete confirmation counts **rows**, because a `$0` row
    and its note are destroyed as surely as a funded one.
  - The second count is `trackedCountsByYear()`, worded **tracking worksheet entries**, never
    "tracked months": those are category-months and run into the hundreds. The same noun appears in
    both delete modals (`describeImpact()` here, the category-impact list on the planner).
  - The page is **fetch-driven**, not `data-modal-form`: Add posts to `BudgetYearController@store`,
    which is JSON and already answers 422 on a year that exists.
  - **Delete's scope is deliberate**: `purgeYear()` removes `budgets` rows and, by the cascade on
    `budget_items.budget_id`, their items. `tracking_entries` has no foreign key to either and
    **survives**, as with Reset Budget. The confirmation says so, from
    `App\Support\BudgetYearDeletionImpact` (counted on demand, `CategoryDeletionImpact`'s shape), and
    its button stays disabled until the counts land. The year-navigation union keeps such a year
    reachable.
  - The card also shows the year's **coverage** (the backfill rule): the entry count says how much is
    stored, coverage says how much of the year is *represented*.

## The planner

- **Budget Remaining rule**: the planner's headline figure, `in − out − transfers`. Transfers are
  subtracted because `CashFlow::unfavorableWhenOver()` is true for `Expense` alone, so a transfer is
  cash leaving the budget exactly as an expense is.
  - `App\Support\BudgetRemaining` owns the arithmetic and the tints: `text-danger` below zero,
    `text-warning-emphasis` within `config('finuoso.budget_remaining.warn_within')`, `text-success`
    above. A year with **nothing budgeted** reads as an em dash, not an amber `$0.00`.
    `-emphasis` on the middle one only, because plain `.text-warning` is `#ffc107` and unreadable as
    text on a light surface.
  - It renders **twice**: a Summary `<tbody>` at the foot of `#categoryTable`, which carries **no
    `data-cash-flow`** (or every insertion path would find it), and a chip in the sticky band through
    `<x-year-nav>`'s slot.
  - `recomputeBudgetRemaining()` in `budget/index.blade.php` repaints both after every autosave, at
    the six sites `recomputeCashFlowTotal` is called from. It is a **whole-table pass** and reads the
    threshold off `data-warn-within`, the same deliberate duplication `tracking-totals.js` carries;
    the two move together. The tint is decided on the **annual** figure and only the printing goes
    through `formatDisplay()`, so flipping **Amounts** never repaints a color.
  - Only the chip hides in Edit Categories mode. The Summary stays, since adding, moving and deleting
    categories all recompute it.
  - Two guidance rules read it for the calendar year's plan, never what was tracked.
    `budget-over-allocated` speaks below zero and **not in the amber band**, since a budget with a few
    dollars left has given every dollar a job, which many readers aim for. `income-not-budgeted`
    speaks when spending is budgeted and no income is, and the first steps aside there, because a
    budget with no income is short by every dollar and that is the wrong thing to tell someone who has
    not entered their paycheck yet.
- **Category-deletion rule**: `DELETE /categories/{category}` is reached only from **Delete** in the
  planner's Edit Category modal, opened from the mode or a row's **pencil**, which hands off to
  `#deleteCategoryModal` (the confirm-handoff rule).
  - The confirm quotes live counts from `GET /categories/{category}/deletion-impact`
    (`App\Support\CategoryDeletionImpact`) and stays disabled until they land. Counted on demand,
    never rendered onto every row: that is six counts on the hottest page for a rarely opened
    modal, and a baked-in count goes stale.
  - **Budgets, with their items, and the whole tracking history are destroyed.** There is no merge,
    because summing into another category silently restates *its* history. Transactions and split
    lines (`nullOnDelete`) may be handed to a replacement of the **same cash flow**, since
    `TransactionSummaryService` reads sign from the category. Aliases, bills and any Category Spotlight
    widget follow the replacement; with none, aliases cascade, a bill is left with no category and the
    widget shows its "no longer exists" card. A split's lines were once left behind, and dropped out of
    the worksheet as uncategorized.
  - In the planner's JS the delete **reloads when `categories_remaining` is 0** (the empty state, the
    setup modal and `hasCategories` are server-rendered; use the server's count, since a
    `.group-placeholder` row also carries `.category-row`). It calls `recomputeCashFlowTotal` as well
    as `recomputeGroupTotals`, since a delete moves a section total. It must **not** call
    `persistOrder`, which drops empty groups and would post an empty list when a section's last
    category goes.
- **Category-onboarding rule**: **sign-up seeds nothing**, so every account begins with zero
  categories and this is the first-run path, not a recovery path.
  - **The guided setup is never more than two clicks from anywhere.** A page without the modal goes
    **straight to the first-run setup**: the `set-up-categories` nudge (Next Steps) and the
    Summary report's empty state. **Not:** the nudge landing on the empty planner,
    which put the setup three clicks deep (planner, banner, modal).
  - The planner's and worksheet's empty states keep one **Set up categories** button that opens the
    modal (`resources/views/components/category-setup-modal.blade.php`), whose first card is the
    setup. Never the deprecated `/categories` page, never opened automatically. The worksheet's
    no-budget banner is held back while there are no categories, since a budget cannot come before
    them. Its ways in:
    **Set up step by step** (the first-run setup rule) at the top, marked **Recommended**; the sample
    set (`config('finuoso.sample_categories')`, `POST /categories/sample` → `CategorySetupController`,
    refused once any category exists, `back()` to whichever page opened it); and Edit Categories mode.
    Under its intro, a plain link to the `getting-started` help topic, which leaves the modal rather
    than stacking `<x-help-link>`'s own on it. Three honest cards: importing categories from a file is
    not built, and a "Planned" card saying
    "Not available yet" was a fourth option that was no option, so it is not shown (ROADMAP,
    "Categories from an imported file").
  - The planner's `#categoryTable` **always renders** all three cash-flow sections, empty or not:
    Edit Categories mode is how a first category is made, and every insertion path anchors on a
    section's `.cash-flow-total` row (`d-none` while empty, revealed by `setEditMode`). From tracking
    the mode is `/budget#edit-categories`, consumed by `enterEditModeFromHash`; on the planner the page
    intercepts `#setupFromScratch`.
  - `App\Services\CategorySetInstaller` writes the set and numbers `sort_order` per (cash flow,
    group), and is the *only* installer; the first-run setup goes through it with unticked lines left
    out.
  - The set's **groups are anchored to COICOP 2018**, the UN classification of household consumption
    by purpose, with the division per group in the config header. **Not:** naming rows after the
    seventeen merchant labels the CSV importer answers in, which are one synthetic dataset's
    vocabulary and would strand the pool if that data changed. The two are bound only by
    `tests/Unit/SampleCategoryCoverageTest.php`: every merchant label must have somewhere to land.
    See the merchant-category rule in `docs/csv-import-rules.md`.
- **Budget sub-items (auto-rollup) rule**: a budget entry with items has a *derived* amount
  (`Budget::syncAmountFromItems()` runs in the same transaction as every item mutation), and a direct
  amount edit is refused with 422 while itemized. Every budget-entry mutation (amount, item, note,
  remove-itemization) returns one shape, `App\Support\BudgetPayload::make()`, and the planner repaints
  a row from it in one place. `BudgetItemController::storeMany()` writes several items under one
  rollup, for the recurring-charge rule's remainder.

### The planner page itself

`BudgetController`, `BudgetEntryController`, `BudgetYearController`, `BudgetItemController`.

- Amounts are edited inline and autosave. Three hover icons per row open the **Edit Category** modal
  (the pencil: the modal Edit Categories mode opens, dropped below `md`), the *note* popup
  (`budgets.note`, reached through a popover once a note exists, the note popover rule) and the
  *itemize* popup.
- An itemized row's input is locked (padlock, `.derived`) and opens the itemize popup. Its blank
  draft row becomes an item once it has a name (amount defaults to 0), and *Remove itemization*
  (`DELETE /budget/{year}/categories/{category}/items`) drops every item, leaving the rollup as a
  plain amount.
- In Edit Categories mode, clicking a *group header* opens Edit Group: `PUT /categories/group`
  renames `group_name` within one cash-flow section (groups are a string column), refuses a name that
  section already uses, and is skipped for a still-empty group, which exists only in the browser.
- Every write the mode makes (reorder, Sort, regroup, rename, add, edit, delete) reports through the
  page's one autosave toast (`amountCells.indicator`). *Done* is an exit, not a save. Creating an empty
  group writes nothing and toasts nothing.
- **A category's name is on every control in its row** (the pencil, note, note preview, itemize and
  amount labels), so a rename goes through `nameRowControls()`, which repaints them all. A new control
  named after the category is added there and in `_category-row.blade.php`. A group rename rebuilds the
  whole header, and nothing on the rows names their group.
- **Income-wording rule**: the budget is a cash budget, so income is the money that lands in the
  account, which is also what bank sync and imports record; payroll deductions never touch it. One
  partial (`budget/partials/_income-hint.blade.php`) says so under the Cash In heading here and on the
  first-run setup's budget screen, with a line for a reader who pays their own income tax. It names the
  period the amounts are typed in, so the **Amounts** picker rewrites that word. **Not:** "take-home
  pay", which is wrong for a self-employed reader, whose draws arrive before income tax. **Not:** a
  fixed "each month", which would ask for a month's pay in a box holding a year's.
- **Reset Budget**, the **Amounts** unit and the **View** dropdown act on the displayed year or its
  layout, so `setEditMode` hides all three and *Done* takes the toolbar row.
- **View** carries the three `budget.*` view preferences:
  - *Group headings*: off (`:not(.show-groups)`) hides the headers and shows every row, leaving each
    group's collapse state untouched. Edit mode borrows groups back for its drag targets without
    touching the preference.
  - *Previous year* and *Notes* share **one** optional `.detail-col`, shown by CSS from `lg`: Previous
    Year wins the slot and the note falls back to its icon. The prior-year figure shrinks and
    right-aligns against the amount; the note takes the slack and left-aligns against the name.
  - `.budget-amount-cell` is `display: flex`, so a `width` on it shrink-wraps the flex box; the width
    rules exclude it and let the group-header and total rows size the column.
- Clicking a **cash-flow heading** expands or collapses every group in it ("any collapsed → expand
  all"), a no-op while editing or with groups hidden.
- The table closes with a **Summary** `<tbody>` (the section totals and Budget Remaining, the Budget
  Remaining rule). With zero categories the page still renders the table and hosts the setup modal.

## The budget report

### The report's card-select rule

The budget report has **one control per thing that has a unit, and it lives on that thing**. The
page's top-right row holds a **View** menu (`Category amounts are:`, a radio pair over
`report.amount_display`) and the **report selector**. Each card with a unit of its own carries a
select in its header: `Cash Out vs. Budget` (`App\Enums\ReportGaugeView`, `report.gauge_view`) and
`Net Cash Flow` (`App\Enums\ReportCashGaugeView`, `report.cash_gauge_view`).

That split is the rule. A page-wide "Per month" reaching into a card whose select said "Annual total"
would leave no way to tell which the needle obeyed, so each gauge **overrides**
`report.amount_display`, and the View menu governs only what is left: the per-year table, Totals by
Year, Category by Year and Biggest Movers, hence *category amounts*. `BudgetReportService::summary()`
takes no display unit at all; its signature is the enforcement.

Both gauges ship **every** view in the payload, so a select repaints its own card (`wireCardGauge` in
`budget-report.js`) with no `data-view-pref-reload`. The View radios reload because those figures are
scaled server-side. They need no `data-view-pref-value`, which exists for a radio group driving a
boolean key; this key is a string enum.

**Two enums, because the two selects make different claims.** The spend gauge's views are two
readings. **Annual total** is a progress dial: the year's actual so far against the **whole** budget,
not prorated, so a needle a quarter round in March means a quarter of the budget spent. **That needs
every finished month to be tracked.** With one missing, "left for 2026" counted it as a month with
nothing spent (three tracked months in December read as $30,354 left), so the reference becomes the
tracked months' share of the budget, the readout says *"$120 over budget for 3 tracked months"*, the
caption keeps the full-year figure, and the CSV's label carries the count. The month in progress is
never missing. **Monthly
average** is a pace dial: the actual over the months that carry data, against the average budget of those months. The cash
gauge's two are one reading in two units: its net and its plan divide by the same months, so the
needle lands in the same place either way. One enum would put a label on one card that lies about
its select.

**The cash gauge measures over tracked months, before transfers, and says both.** Its plan is the
tracked months' share (`cashGauge.trackedViews`, from `trackedMonths()` and `overTrackedMonths()`, the
dashboard's pair). The card's caption, the page's intro and the CSV's labels name the count, and
`budget_summary` reads the CSV. **Not:** the plan for every elapsed month, which set three tracked
months of +$2,322 against a year's +$6,168. The label says *before transfers* because the Year-End
Forecast's left-over figure is after them.

**Per month, a year's actuals divide by the months that year tracked**, the same count, and budgets by
12. One divisor per year keeps subtotals and Net adding up. **Not:** ÷ 12 for a past year and ÷ elapsed
for the current one, which read three tracked months of $3,426 in December as $856.50 a month. **Not:**
each category's own months, where subtotals stop adding up and a once-a-year bill reads as monthly. A
year short of twelve names its count in the intro, the table headings and the CSV. The month in progress
counts as a full month from its first entry, as it does on the gauges, the dashboard and the Forecast,
so an average dips until it ends; the page says so rather than leave out money already entered.
**Biggest Movers compares only the months both years tracked**, in either unit, and says how many:
`month <= elapsed` alone set three tracked months against twelve and called it a drop.

**The second spend view exists because the first cannot be made honest by prorating.** Prorating by
**calendar** months elapsed (`monthsElapsed()`, which `expected_ytd` uses) shows someone tracked
through June in August six months of spending against eight of budget, a surplus that is entirely
the missing months. `BudgetReportService::expenseTotalsByMonth()` is the one measure this gauge and
the monthly over/under chart divide by: a month is tracked when it has an expense entry, never
because the calendar passed it. It is also the gauge's **gate**: an income-only tracked year shows
the empty-state copy rather than a needle at zero. The tracked-month count appears in the *monthly*
caption, where it is the divisor, and in the annual lines only when a finished month is missing.

**The readout leads with the difference.** `drawGauge`'s `readout` spec takes the big
`.viz-gauge-value` slot, and as an object splits into `amount` plus a smaller `tail`
(`.viz-gauge-value-tail`). So the spend gauge leads with `$8,700 left for 2026` / `+$150.00 mo. avg.`
and moves actual-vs-budget to the caption. The annual line names what is **left**, flipping to
`over budget for {year}` on an overspend; the monthly line is **signed** (`+` is over, as on the
over/under chart), since "left" means nothing about an average. The SVG's `aria-label` still names
the measured value. **Not:** a second "pace" tick on the annual arc; Monthly average is the pace
answer.

**The dashboard's Tracking to Budget and Category Spotlight widgets measure over tracked months too**,
counted as the Forecast and Plan Accuracy reports count them: a month of the current year, up to
the one in progress, that holds any entry (`BudgetSummaryService::trackedMonths()`), and each line's
budget-to-date is the budget of those months (`overMonths()`). The caption says
*for N tracked months*. **Not:** `ytdComparison()`'s calendar proration, which showed five tracked
months in December as "$15,345 of $37,332 … 41%", hid a line spending at twice its pace from *Most
over budget*, and showed a December newcomer "$0 of $33,216 budgeted through 12 months". The months
the calendar has passed with nothing in them are **named, not counted as $0**: a muted line under the
figures ("7 earlier months of 2026 are not tracked yet") opens the worksheet at the first of them. The
month in progress is never called missing. With nothing tracked the widget is its `_empty` state.
`/api/v1/glance` and `financial_snapshot` publish both readings: the calendar one under v1's
original names (the compatibility rule in `docs/api-rules.md`) and this one beside it as
`months_tracked`, `untracked_months` and the `…_tracked` figures. A month from before the account
was made is never named (the tracking-start rule in `docs/tracking-worksheet-rules.md`).

Both gauge keys are view preferences because they are how the page draws itself, worth following
between browsers, with enum defaults. The section select and Category by Year cards record *where you
were reading* and stay in `localStorage` (the view-preference rule in `docs/architecture.md`). The
report selector stores nothing.

### The budget-by-month rule

**`App\Services\BudgetByMonth` is the one answer to what a line's budget is in a given month**: its bills in
the months they fall due, and the rest of the year's figure spread evenly. The twelve months always come to
the figure on the planner. A line with no bills is a twelfth a month, exactly as before bills existed.

- **Everything that judges a month asks it**, or two reports disagree about one line: the worksheet's tint,
  Over/Under row, *vs Budget* and *Avg/mo*, `OverBudgetRule`, Fill from budget, the dashboard's two budget
  widgets, the projection, and every budget report. **A monthly *rate* still divides by twelve**: the
  worksheet's *Budget/mo* over a whole year, the *a month* display units, payment capacity, and the debt,
  goal and retirement reconcilers.
- **The pattern runs back past the anchor** (`BillSchedule::between()`). The anchor is only the date the
  reader gave, so a premium saved in November as next due in March was due last March as well. Without it,
  adding a monthly bill in December put a double share in December.
- **A year that was over before the bill was saved keeps its even months.** Nothing says the bill was being
  paid then, and a closed year's reports should not move because of a bill added today.
- **A bill with a date in every month leaves its line even.** So does a paused bill from the day it was
  paused, and a bill with no category. Weekly and two-weekly bills do vary, by how many dates a month has.
- **Bills that come to more than the budget share it.** The figure the reader wrote is the budget, and a bill
  is not.
- **A premium moved, or paid on another day, counts where it went**, so one paid in April is not over in
  April and under in March. Not for a bill that comes round monthly or oftener: rent for February paid on
  January 31 is February's.
- **A month can have no budget in it.** Spending there is over by all of it, and is shown as an amount, there
  being nothing to take a percentage of.
- **Only bills are read.** `BudgetMonths` takes dated amounts by category, so paychecks can join in
  `BudgetByMonth` later.
- **The client API keeps what its old fields mean**: even twelfths (the endpoint-shape rule in
  `docs/api-rules.md`).

### The paycheck rule

A budget starts from take-home pay, and most stay there. One that holds pay **before** deductions marks
the lines that come out of it: `categories.payroll_part` (`App\Enums\PayrollPart`), *Taken out of my
paycheck* in the planner's edit modal. *Tax* is for spending lines, *Another deduction* for spending
and transfers, and an income line takes neither. There is **no mode**: nothing is switched on, and a
budget with no mark reads exactly as it did (`PaycheckLinesTest`).

**The two parts differ in what happens when the pay stops.** Tax stops with it. A deduction may carry on
(health insurance usually does), so it counts toward take-home pay and changes nothing else.

| Reader | What a mark changes |
|---|---|
| Planner Summary | *Take-home pay* under Cash In (`App\Support\TakeHomePay`), a reading of the row above and no part of the sum. `recomputeBudgetRemaining()` is its browser half |
| Savings Rate card | a second basis, after tax (default) or before (`report.savings_rate_basis`), offered only once a tracked year holds marked tax. The CSV carries both |
| Where to Focus | marked tax is left out and named. The `over-budget` nudge and the dashboard's *Most over budget* leave it out too, or they would open a page that says nothing is over |
| Retirement | marked tax comes out of the spend worksheet whatever the plan's tax rate, and out of the axis's budget marker |
| Emergency fund | *leave income tax out* finds it, and starts ticked on a new goal |
| Life insurance setup | marked tax comes out of living expenses, and the row says so |
| Giving | a *Take-home pay* base; an existing plan keeps its own |

**A mark beats the name** (`RetirementSpendEstimator::incomeTax()`): a line the reader called another
deduction is not tax, whatever it is called. A line with no mark is still read by name where it always
was, and the readers that never read names (the axis, the insurance setup) read marks alone.
**Not:** guessing a mark from a name, which would move figures nobody asked to move.

**A deposit can be broken down by hand** (*Break down paycheck* in the split editor, the split editor rule in
`docs/frontend-rules.md`). The bank only ever records the deposit, so its split is gross pay, positive, and
each deduction, **negative**: 5,000 − 1,000 − 500 comes to the 3,500 that landed. The worksheet, the cell
popover and the payee list convert a split by its parent's sign, so gross reads as income and a deduction as
spending with nothing added to them. Three things hold it together:

- **Only a deposit holds a negative row.** The form refuses one on a payment, and
  `TransactionSplitWriter::refuseAmountBelowSplits()` refuses a plain edit, here or from the API, that
  would turn a broken-down deposit into one. So no reader of outflows ever meets one.
- **A deduction is typed and posted positive**, beside a `deduction` flag, and the server negates it.
  **Not:** a typed minus sign, which is easy to forget and stores a deduction as more pay.
- **Gross is worked out, never typed**, so the rows cannot disagree with the bank.

Keeping those lines for the next deposit is the paycheck rule in `docs/bills-rules.md`.

**The section check is `Rule::in()`.** `Rule::enum()->only([])` reads an empty list as no limit, and so
let an income line be marked.

### The report-selector rule

Each budget report is **its own route and its own server render**: a case of `App\Enums\BudgetReport`,
a route named by its `routeName()`, and a view. The selector (`reports/partials/report-select`)
carries each report's address for the year being read and navigates on `change`. Three reasons:
computing every report to show one would spend all their queries on every visit; a report can be
linked from a nudge (`OverBudgetRule` opens Category Detail for one line and Where to Focus for
several spending lines) or bookmarked; and the choice is **not remembered**, so `/reports/budget`
is always the Summary and the navbar entry lands where it says.

Every report's route takes the **year as its only required parameter**, so `<x-year-nav>`
(`route(name, year)`) moves between years without leaving the report; the arrows' inline script
appends `BudgetReport::pathSuffix()`. Category Detail alone adds an optional `{category}` segment,
carried by `<x-year-nav>`'s `query` prop and the arrows' `$suffix`. An explicit year writes the
remembered year. The selector renders in **empty states too** (it is the way back) and resets on
`pageshow`, since a back/forward-cache restore shows the option chosen on the way out. The Export
modal is one partial (`reports/partials/export-modal`) fed a CSV address; each report's CSV is the
export route with `?report=<case>`, an unknown name falling back to the Summary's.

### The Where to Focus rule

`/reports/budget/{year}/focus`, `App\Services\BudgetFocusService`. Which few spending lines account
for the year's overage. Five decisions, each the opposite of a plausible default:

- **Ranked by dollars over, never percent.** A $40 line at 200% would outrank a $300 grocery overage.
- **Budget-to-date is prorated by months that carry tracking**, counted across all spending for the
  year (the spend gauge's measure, not `ytdComparison()`'s elapsed months). A line with nothing
  entered in a month other lines have entries for counts as zero spent that month.
- **No display unit.** It ignores `report.amount_display`; an overage divided by twelve is not a
  figure anybody acts on.
- **A month is "over" above its own budget** (the budget-by-month rule). A lumpy payment nobody saved as a
  bill still reads as over in its paying months. The pattern column (most / some / one month, *about the same each
  month*) is how the reader tells that from a real problem, and no pattern is claimed from fewer than
  three tracked months. The Seasonality report is the fuller answer.
- **Unbudgeted spending is listed apart and never ranked**: at "100% over" every forgotten line would
  top the list.

Income and transfers are left out. So **`OverBudgetRule` calls only spending lines "over budget"**
and sends only those here: an income or transfer line coming in *short* still alerts (the variance
judgment, which counts it costly), but the nudge says it is *coming in under budget* and opens that
line's Category Detail, or the worksheet for several, adding one sentence about them when spending
is over too. **Not:** one count of every alerting line, which named a short Paycheck among "7
categories running over budget" and opened a Where to Focus that said nothing was, beside a Tracking
to Budget widget saying the same (`GuidanceTest::test_a_short_paycheck_is_under_budget_not_over`).

*Projected year end* is `BudgetProjectionService`'s figure; it and *To land on budget* appear only
for the calendar year while months remain.

### The year-end projection rule

`App\Services\BudgetProjectionService::yearEnd()` is the **one place a category's year-end figure is
worked out**. Where to Focus, the Year-End Forecast, the Next-Year Planner and Category Detail all
read it; a report computing its own would print two year ends for one line. Three methods, each wrong
differently:

| Method | Figure | Wrong when |
|---|---|---|
| `pace` | tracked ÷ months tracked × 12 | the line's big month has already happened |
| `seasonal` | tracked + what the *same remaining months* held last year | this year is not like last year; needs last year to have tracked **every** remaining month |
| `budget` | tracked + remaining months at budget | the plan is not holding |

`expected` is `seasonal` where it exists, else `pace`; before anything is tracked, last year's total,
then the budget. A finished year needs no method, and neither does one with all twelve months tracked
once the month under way is not among them. `low` and `high` are the spread of the methods for that
line.

**The month under way is not a month.** When the reader's current month holds entries it is still
filling, so each method takes it as **at least** what that method expects of it: the line's rate over
the finished months (`pace`), the month's own budget (`budget`), last year's same month (`seasonal`),
or what is already entered when that is more. `pace` is then `rate × 11 + max(entered, rate)`, and
`seasonal` needs last year to have tracked the month under way too. A line with nothing entered yet
this month is projected to reach its usual month, not $0, and `open.partial` says so in the wording.
A line **entered** as $0 this month stays at $0: an entry of $0 is an entry, and without this a card
paid off in August was projected to charge its usual month in December
(`BudgetPlannerReportTest::test_a_zero_budget_is_distinct_from_no_budget_after_a_payoff`).
**Not:** dividing it as a whole month, which read groceries entered through the 9th as a month of
groceries and pulled every pace down; **nor** prorating it by the day, which read rent paid on the 2nd
as a fifteenth of a month and pushed it up. With no finished month before it (January), `pace`
divides it as before. `BudgetProjectionServiceTest::test_the_month_under_way_comes_to_at_least_the_lines_usual_month`.

**An irregular line runs no `pace`** (`categories.irregular`, the planner's edit modal: *Paid a few
times a year*). Monthly totals cannot say that a line is an annual premium or a property tax bill, and
`pace` multiplies one payment by twelve over the months tracked: a $3,000 premium paid in March and
read in August came to a $5,143 year. Such a line's `budget` figure is the budget itself, or what is
paid when that is more, since its budget is a year of payments rather than a monthly rate, and its
`expected` is `seasonal`, then that, then what is tracked so far.

**An irregular line stops following last year once last year's total is paid.** `seasonal` adds last
year's remaining months to what is paid, so a $1,200 premium that moved from October to March read as
$2,400. When the line has reached nine tenths of a whole last year's total and `seasonal` still expects
more, it has no `seasonal`, and `expected` falls to the budget figure. Nine tenths, so a premium that
came down a little counts. Only over a last year tracked in all twelve months, since the total of part
of one is not a year of payments. A line with nothing left to come keeps `seasonal`, so one paid on time
is not raised to its budget. **Not fixed:** a premium that moved *later* reads $0 until it is paid, since
nothing says when it now comes, and one that moved and fell by more than a tenth is still counted twice.
**Not:** last year's total as the figure, which hides a price that rose; **nor** stopping at what is paid,
which said a travel line had nothing more to come. `BudgetProjectionServiceTest::movedPremiums()`.

The reader marks the line; nothing guesses
it, because the recurring-charge rule's ledger reading is optional and silent more often than not.
**Not:** reading a season off Seasonality's peak ratio, which needs six covered months and calls a
line seasonal that is merely lumpy.

**A line's bills win over all of that**, irregular or not, where they give some months more than others
(`basis` is `bills`). It runs no `pace` and no `seasonal`. `expected` is what is tracked, plus the dates still
to come, plus the line's usual month beside its bills (`besideBills()`: its finished months with nothing due,
or where every month has a date, what each ran past its bills by). A skipped date is not still to come.
The irregular mark, and the nine-tenths rule above, stay for a line with no bills or no fixed dates, such as
travel.

**A year is `complete` once it has ended on the reader's clock** (`UserClock`), never because twelve
months hold an entry. One entry in December makes twelve, and on December 27 the bills still to come
read as money saved in a year called finished. While the year is open, `open` carries what the figures
cover, and the Forecast and the Planner both print it (`reports/partials/open-year`, and the CSV): the
date they run through (the end of the latest tracked month, or today inside it) and the names of the
lines with no entry in that month. Only a line in use is named, one budgeted or tracked this year, and
an entry of $0 is an entry. For a finished month this is wording only: a blank in it still counts as
$0. For the month under way the projection expects a usual month instead (above), and the wording
says that rather than "counted as $0".

"Months tracked" counts **every cash flow**: a month is known once anything is entered for it, and a
category with no entry in a known month spent nothing. So `seasonal` can put last year's November and
December onto a line that has gone quiet: right for a once-a-year December bill, wrong for a
cancelled gym, and the data cannot tell them apart. That is why the Planner's "budgeted, nothing
tracked" flag reads the tracked figure, not the projection, and why the recurring-charge rule puts
the difference in front of the reader.

**Estimated lines are named beside the figures.** `App\Support\EstimatedLines` lists the lines with
an `Estimate` row in the months a report reads, and the Year-End Forecast and Where to Focus print it
(`reports/partials/estimated-lines`, and an "Includes estimated months" row in each CSV, which is what
the connector's tools return). The estimates are still added up, as everywhere outside Plan Accuracy,
since they are how a year is compared before it is known; what may not happen is a reader taking one
for measured spending. **Not:** a per-row badge on every report, which the planner's estimated-history
flag already is for the one report that suggests a figure from a past year.

### The recurring-charge rule

`App\Services\RecurringChargeObserver` reads a budget line's **ledger** and lists what repeats in it:
merchant, cadence (`App\Enums\ChargeCadence`, from weekly to once a year), typical
amount, and the date last charged, each an `App\Support\RecurringCharge`, never stored. A budget line
is a lump sum and cannot say that $600 of it was a gym that stopped charging in August.

- **A reading, never a verdict.** Nothing here calls a charge cancelled, changes a suggestion, raises
  a flag or feeds a projection. A charge quiet for longer than its cadence's grace (two missed monthly
  charges) reads *"last charged Aug 3, 2026, none since"*. A cancellation, a changed card and a
  stopped sync look identical in the ledger. The word "cancelled" appears in no copy, which both test
  files assert.
- **Cadence comes from the gaps first.** The median gap decides it, so one late or doubled charge
  changes nothing and a varying utility bill is still monthly ("about $310.00"). Anything more often
  than monthly, and twice a year, also needs the amount to hold: a merchant visited every few days is a
  habit. The same test decides what the bills page suggests (the bill-suggestion rule in
  `docs/bills-rules.md`).
- **Grouped by `MerchantNormalizer::key()` on the payee**, as the classifier's history tier groups, so
  `PLANET FITNESS #1234` and `#0871` are one merchant. Grouped in PHP for `CardChargeObserver`'s reason
  (date arithmetic is dialect-specific). The current partial month **counts**: this counts
  occurrences, it does not sum months.
- **An offer behind a button.** The itemize popup's **Suggest from ledger**
  (`GET /budget/{year}/categories/{category}/items/suggestions`, seeds only) lists each charge as an
  item at a year of its typical amount, the source sentence kept as the item's note. Running charges
  arrive ticked; "none since", or a charge the line already lists by name, arrives unticked. Nothing
  is written until **Add selected**.
- **Accepting never changes the line's total by itself.** The offer ends with an **Everything else**
  row holding what is left of the line after existing items and the ticked charges. The write is one
  request (`POST …/items/batch`, `storeMany()`), because items saved one at a time re-derive the
  amount after the first and a $1,500 line becomes the $900 its charges add up to. The remainder is
  fixed when fetched and does **not** follow the ticks: unticking is how the reader takes a charge out
  of the budget.
- **An item made from a charge keeps no link to its merchant.** "Already an item" is a name match. One
  made from a bill does (the bill-item rule in `docs/bills-rules.md`), and the popup lists those first.
- **The Next-Year Planner shows it only where a line is in question** (the "budgeted, nothing tracked"
  and "unusual year" flags), under the Why column: the line's items, each repeating charge's sentence,
  and a link that opens the line's popup (`/budget/{year}?itemize={category}`). The CSV does not carry
  it.

**It is silent far more often than it speaks, and that is correct**: a monthly charge needs about
three months of categorized transactions and an annual one over a year, and the ledger is optional.
With Accounts off `Account::visible()` matches nothing, the button is not rendered, the endpoint 404s
and the report prints nothing. Window and per-line cap are `config('finuoso.recurring_charges')`; the
gap bands are the enum's.

### The Year-End Forecast rule

`/reports/budget/{year}/forecast`, `App\Services\BudgetForecastService`. Where the year lands, and how
much is left over.

- **"Left over" is Budget Remaining on projected figures**, through `BudgetRemaining::of()`. Transfers
  are subtracted because money sent to savings is not spare, so moving *less* to savings than planned
  shows as more left over: the definition working. No amber band; green above zero, red below.
- **The range is the spread between whole-year methods, not a sum of per-line ranges.** Each method
  is summed over *every* line (a line a method cannot speak for falls back to its expected figure),
  and low/high are the least and greatest totals. Summing each line's low and high assumes every line
  misses the same way at once. The per-line range stays in the detail table.
- **Earlier years are compared through the same *tracked* months**, not a calendar cut or whole years,
  and only years that tracked **every** one of them are listed. The rest are named under the table as
  left out. **Not:** filtering an earlier year's rows to those months and listing whatever remains,
  which set a year begun in December, one month, beside twelve-month ones.
- **A finished year is how it ended**: no methods, no range, no "projected". Finished is the
  projection rule's `complete`; an open year with all twelve months tracked and none under way has no
  methods either, but is still "not over yet", with the date and the missing lines above it. While
  December is under way it still has methods, since they differ on how December ends. A year not started, or
  with nothing tracked, is an empty state.
- **"Where it could go" lists and never ranks.** Debts (count and total owed), retirement (a link)
  and unfunded savings goals (count and still to save), alphabetical. Which is *best* is the
  instruction the debt–savings contact rule in `docs/debt-rules.md` declines to issue. The card is a
  **co-location**, the `StaleFigureReview` shape, not a sixth contact: nothing on it is computed from
  the surplus. **Not:** "this would clear your Visa in N months", which is the payment axis behind the
  link. The card is absent when the year ends short, replaced by a pointer to Where to Focus.

### The Plan Accuracy rule

`/reports/budget/{year}/accuracy`, `App\Services\BudgetAccuracyService`. How well past budgets
predicted their years.

- **Each year is measured over the months it tracked**, against the budget of those months
  (the budget-by-month rule, as Where to Focus reads it). A lumpy payment nobody saved as a bill is weighed
  against a share its calendar does not follow; Seasonality says which lines those are. **Not:** a seasonal proration
  here, which would disagree with Where to Focus about the same line.
- **Two figures, never merged.** *Off by* is net and cancels; the *typical miss* is every budgeted
  spending line's distance from budget, either way, over those budgets. A year can land on its total
  with most lines wrong. **Not:** one "accuracy score", which must pick one and hide the other.
- **Unbudgeted spending is not a miss.** It is in the flow totals and group cells, and outside the
  line counts and the typical miss.
- **An estimate is left out of both halves.** Fill from budget writes a month at its share of the
  budget, so measuring it grades the plan against itself and reads as on plan by construction. A
  line's `Estimate` months come off its actual and off its months of budget, a month holding only
  estimates is not a tracked month, and a year of nothing but estimates is not compared. The year
  reads "estimated months left out". **Not:** counting them and marking the year "partly estimated",
  which still printed the softened verdicts
  (`BudgetAccuracyServiceTest::test_estimated_months_are_left_out_of_both_halves`).
- **A record needs two budgeted years**, and "over every year" means every *budgeted* year in the
  window. Those lists point at the Next-Year Planner rather than suggesting a figure. A transfer
  carries no color: moving more or less to savings is a choice, not a miss.

### The Seasonality rule

`/reports/budget/{year}/seasonality`, `App\Services\BudgetSeasonalityService`. Which months each line
lands in: a premium paid twice a year is "over" twice and "under" ten times with nothing wrong.

- **A month is averaged over the years that tracked that month.** A year tracked through June is left
  out of July's average, not counted as zero; within a tracked month a line with no entry is a zero. A
  month no year tracked is absent, never zero.
- **A season is a line measured against itself**: heaviest month ≥ 2× its own average, with at least
  six covered months and an average worth calling. Shading is per row against its own peak, so it
  shows shape, not size.
- **History from the window, budget from the vantage year.** The average month of budget and "over in N"
  are `{year}`'s, and each month is counted against its own budget, as the worksheet tints it.

### The Month in Review rule

`/reports/budget/{year}/month?month=`, `App\Services\BudgetMonthReviewService`. One month beside three
yardsticks.

- **Three yardsticks and no grade.** The month's budget is wrong for a lumpy line with no bill; the
  recent average knows the line's level and not the calendar; the same month last year knows the
  calendar and not what changed. The page shows all three and tints only the difference from budget.
- **The recent average is over tracked months**: the three before this one, skipping untracked ones,
  never more than twelve months back. "Same month last year" is blank when that month was never
  tracked.
- **A line with no entry is not a zero.** The totals count it as $0, there being nothing else to
  count, so the report, the walk-through and the CSV name it, its row reads *Not entered* with no
  difference, and it is never "unusual": a blank utility bill had read as a $209 saving. An entered
  zero is a figure. A line whose bills put nothing in the month, or one with no bills that is marked *Paid a few
  times a year*, is not named and its blank is a dash, or
  a March premium warns in every other month. The month under way says "No entry yet" as plain text;
  only a month that is over raises the alert.
- **"Unlike recent months" needs both** a distance from the recent average (25% and $25) *and* a
  figure outside those months' span; distance alone marked the three months after a July holiday as
  unusual.
- The month rides in the query string so the route's one parameter stays the year; the year arrows
  drop it and land on that year's latest tracked month.
- Every line, in both cards and the table, opens its own Category Detail, as Where to Focus's do.

### The Next-Year Planner rule

`/reports/budget/{year}/planner`, `App\Services\BudgetPlannerReportService`. Read from `{year}` it
plans `{year}+1`, so the report-vantage rule holds: selecting 2025 plans 2026 from what 2025 knew.

- **A suggestion is a level, not a forecast.** It is the most recent full picture of the line and
  never extrapolates: a line up 12% is *shown* rising (the Change column) and suggested where it now
  stands. Compounding a trend into next year's budget is a guess the reader should make on purpose.
  **Not:** an "apply last year's growth" option.
- **Every suggestion carries the sentence saying which figure it is**: *2026 projected year end*,
  *2025 actual, the latest full year tracked*, *2026 was unusually high, so the 2024–2025 average*,
  *carried from the 2026 budget*. A bare number under "Suggested" would be the app inventing a figure.
- **A thin year is skipped.** Under `MIN_MONTHS` (3) tracked months the latest full year stands in.
- **The partial-year rule: an ended year with months never entered is set aside, never scaled.**
  `BudgetProjectionService` calls a year complete by the calendar, and a complete year's figure is
  what was tracked, so 90 days from a new bank connection read on January 10 as "2026 actual" at a
  quarter of the year. When `{year}` has ended with fewer than `HISTORY_MONTHS` tracked, the report
  carries `missingMonths`, the year is not usable, and a line falls back to an earlier full year or
  its budget with the sentence *Only 3 of 2026's 12 months are tracked, so carried from the 2026
  budget* (no budget: no suggestion). The planner, the wizard's intro and the review walk-through name
  the missing months and link the year's worksheet and Add Past Years
  (`reports/partials/missing-months.blade.php`), and the wizard calls the figure *tracked in 3
  months*, not *actual*. **Not:** projecting it at pace, which for October to December would annualize
  holiday spending; the reader is asked for the months instead. An open year is unchanged: it is
  projected, and says so.
- **An earlier year counts only when all twelve months are tracked** (`HISTORY_MONTHS`), in the
  average, the outlier test, the run flags, Last year and Change alike; the ones left out are named
  above the table. This year is projected out to twelve months and an earlier one is only added up, so
  a short one reads as a cheap one: a December-only 2024 averaged with 2025 made an ordinary 2026
  "unusually high" and suggested half the rent. **Not:** `MIN_MONTHS` for both, since three months of a
  flat bill beside one whole year still trips the outlier test.
- **An unusual year gives way to the others' average**: past 1.5× (or under two-thirds of) the mean
  of at least two other years, and at least $100 apart. It is flagged either way; the low side may be
  a line genuinely cut, which the reader can overrule.
- **Columns appear only when they have something in them.** Last year and Change need last year
  tracked in full, Average needs two earlier full years, and next year's budget column appears once
  any `{year}+1` row exists (a line it has not reached reads `$0.00`, not a dash).
- **Read-only.** While `{year}+1` has no budget, the toolbar's *Plan {year+1} step by step* opens the
  next-year wizard, which is where suggestions are taken. A questioned line also names what it is made
  of (the recurring-charge rule).

Flags: a run of two or more years over (or under) budget counted back from the latest, no budget this
year, budgeted but nothing tracked, an unusual year, and **estimated history** (a year used in the
suggestion holds `TrackingSource::Estimate` rows), shown per line only where an estimate fed the
figure and not counted among the lines worth a second look. Amounts are annual with the monthly
figure under each suggestion; no display unit. While `{year}` is in progress its projected figure
carries the projection's low–high spread underneath (and Low and High columns in the CSV), on the
Year-End Forecast's terms: only where the methods differ by a dollar or more.

### The Category Detail rule

`/reports/budget/{year}/category/{category?}`, `App\Services\BudgetCategoryReportService`. One line
read in full: month by month against its share, its year history, what it is made of, and its top
payees. It is the over-budget nudge's destination when the nudge names one category, and Where to
Focus links each row here.

- **The category is a path segment, and a bad one is not a 404.** It names the page, as `{scenario}`
  and `{comparison}` do, and a **static copy** can tell paths apart but not queries. An old
  `?category=N` link is still read when the segment is absent. The segment is optional because the
  selector links by year alone. An id that is not the reader's lands on the busiest spending line
  (`resolveCategory()`), the Summary's measure for its first card. **The category is carried across
  year moves** (`<x-year-nav>`'s `query` prop and the arrows' `$suffix`). **Every picker option
  carries its own page's address** (`x-category-options`' `optionUrl`), so choosing one is a plain
  navigation.
- **The months are one strip, not a table.** Twelve cells (two rows of six below `md`) each carry the
  month's actual in whole dollars, **shaded by weight** (share of the line's heaviest month, the
  Seasonality shading on one row). The share is said **once** above the strip, or in words
  where bills make the months differ; each
  month's difference and running total are in its **tip** on hover *or focus*, CSS only
  (`.category-month-tip`), so a tap opens it on a phone and the server render holds it. Edge cells
  anchor the tip inward. The strip prints its backgrounds (`print-color-adjust: exact`). **Not:** a
  twelve-row table, four times the height with one budget figure repeated twelve times.
- **Nothing it shares with another surface is worked out twice.** Which months were over is
  `BudgetVarianceService::cellStates()`, the judgment behind the worksheet tint and `OverBudgetRule`,
  drawn as a warn/alert **underline**, a channel apart from the shading. The year end is
  `BudgetProjectionService`'s. The history is built as `multiYear()` builds each `categoryChart` entry
  and drawn by the same `buildSlots()`; `BudgetCategoryReportServiceTest` pins that they agree.
- **The month arithmetic is Where to Focus's.** Budget-to-date is the share times the months carrying
  tracking **in the line's own cash-flow section**, and a test pins overage, months over, *to land*
  and projection against Focus. A tracked month with no entry is zero; an untracked month is blank.
- **Which side is costly is `CashFlow::unfavorableWhenOver()`**, so income and transfers are costly
  when *short*, as on the worksheet. *To land on budget* stays a spending idea.
- **Top payees are the worksheet's ledger figure, itemised** (`App\Services\CategoryPayeeSummary`):
  counted exactly as `TransactionSummaryService::totalsForYear()` counts the line (split rows on their
  own category, a transfer's outflow leg included, signs flipped by direction so a refund nets against
  its merchant), grouped by `MerchantNormalizer::key()` and named by the bank's most-used spelling.
  **Omitted, not emptied, while Accounts is off** (`Account::visible()`, null rather than `[]`).
  A payee **opens its ledger** filtered to it, the line and the year, only when every row sits in
  one account and one search finds them all: its one spelling, or the merchant key when every
  spelling contains it (`ledgerSearch()`). **Not:** a link to the busiest account, or a search for
  the most-used spelling, both of which open a ledger showing part of the total as if it were all.

*What it is made of* is `App\Services\CategoryMakeup`, shared with the Next-Year Planner and drawn by
one partial (`reports/partials/category-makeup`). No display unit. Its CSV is the export route with
`?report=category&category=`.

### The report export rule

The report's top-right row carries an **Export** button with two formats: **PDF**, the browser's own
print, and **CSV**, a download from `GET /reports/budget/{year}/export` (`reports.budget.export`).

**PDF is print, and there is no server-side renderer anywhere in this app.** Every chart on the page
is *drawn in the browser* (`report-charts.js`, wired by `budget-report.js`); the Blade file holds no
`<svg>`, and only the per-year table and Biggest Movers are server-rendered. **Not:** dompdf or mPDF,
which install cleanly and print blank boxes because no pure-PHP renderer runs JavaScript, and porting
the renderers to PHP buys a worse result. A headless browser (Browsershot, a Gotenberg sidecar) does
render them and is worth revisiting **only if the host is resized**: on a 2 GB / 1 vCPU host a
Chromium render at 200–400 MB RSS would be the largest process on the box, and it adds ~400 MB to an
image kept per tag. The browser already holds the finished page, in vector, with live text.

The print stylesheet is the two `@media print` blocks at the foot of `app.scss` (one shared, one
report-specific) plus `resources/js/report-print.js`. Load-bearing:

- **`print-color-adjust: exact` on `body`.** Browsers drop backgrounds in print, which here is every
  chart fill, every `.table-secondary` subtotal and both gauge arcs. Color is data on these grids.
- **The theme flip is JS, not CSS**: a media query cannot change an attribute and the dark palette
  hangs off `[data-bs-theme='dark']`. `report-print.js` swaps it on `beforeprint` and restores it on
  `afterprint`, so Ctrl-P gets the same treatment as the button. Chart fills are `var(--viz-…)`, so
  drawn SVG recolors with no redraw. **Not:** a copy of the `--viz-*` palette in a print block.
- **Every chart SVG carries a `viewBox`.** They are drawn at the measured screen width, and without a
  viewBox `.viz-chart svg { max-width: 100% }` *clips* rather than scales. On screen it is 1:1.
  `insurance-chart.js` carries one for the same reason.
- **`#yearDetail` is forced open** and `.zoomable-grid` reset to `zoom: 1`: a silently omitted section
  reads as missing data, and a 60% grid would print at 60%.
- **The card selects lose their chrome rather than being hidden.** Each is the only thing naming what
  its card shows, so they print as captions. The Category by Year add/remove buttons
  (`.category-chart-control`) and the page-level controls (View, the selector, Export, the year
  arrows, the collapse toggle) *are* hidden. The caret rule must be written
  `.year-picker .dropdown-toggle::after` to match the `media-breakpoint-up(md)` rule that turns it on;
  a bare `.dropdown-toggle::after` loses on **specificity**.

**The modal is not a `data-modal-form`** and must never join `ModalFormTest`'s roster: that contract
expects a redirect, and a download is neither a redirect nor JSON while the PDF branch is not a
request at all. `BudgetReportExportTest` pins the absence. Both branches close the modal first (an
open backdrop prints as a gray wash; a download leaves the page in place), releasing the scroll lock.

**The CSV is blocks, not a grid**, so it streams through `CsvWriter::downloadRows()`: the Summary is
six datasets and a single leading header would describe nothing. `BudgetReportCsvService` calls the
same two `BudgetReportService` methods the controller calls, with the same arguments, so the file
cannot drift from the page. **Not:** recomputing the scaling rule (budgets ÷ 12, actuals ÷ tracked
months, ratios never) in a second place. Amounts arrive scaled to `report.amount_display`, so the file
names its unit in row two. The monthly over/under block stays per-month and savings rates stay
ratios; both gauges and the savings rate export **every** view (the card-select and paycheck rules). Blank means untracked, never `0.00`.
Category by Year is absent: the year-by-year block already carries every category × year.

### The category-cards rule

**Category by Year** is 1 + n cards, and each card is 1 + n categories: a list of lists of category
ids, so "another chart" and "another category in this chart" are one model at two depths. **Add
chart** appends a card, a card's **+** appends a category, and **×** removes either (a card's only
while there is more than one card, a category's only while its card holds more than one). Both
additions open on the busiest expense category not already on the page (`rankedIds`, ranked by the
measure that picks the first card's default). Picking a category a card already shows merges them.

**What color means changes with the count, deliberately.** One category: color is the *year* (past
years on the `--viz-past-*` gray ramp, the vantage year `s1`, next year's budget `s2`). Two or more:
color is the *category* (`s1`–`s4` in picker order), each year is a slot of side-by-side bars, and
each picker gets a swatch so the pickers are the legend. Hatching means budget in both modes. A
category with no budget next year gets no mark rather than a $0 stub. **Not:** year colors with
categories told apart by position, which could not be read without the tooltip.

Limits are **6 cards and 4 categories per card**, enforced on restore as well as by the disabled
buttons. `row-cols-*` follows the count: one card full width, two from `md`, three from `xl` and never
at `lg`, where a third of `.container-cards` is about 300px. All client-side: `categoryChart` already
carries every category's figures.

**A link may ask for one category**: `/reports/budget/{year}?category=N` (Category Detail's *Compare
on the Summary*) draws the server's first card on it, and `mergeRequested()` folds it into the
restored cards: left alone if a card shows it, else a new first card, the last card giving way past
the limit. `#category-by-year` is then scrolled to *after* the charts are drawn and under the measured
sticky band; a fragment scroll lands before the cards have height. An id the page does not offer is
ignored. The id is read from the payload and, failing that, from the page's address, since a static
copy serves itself for any query. Each card's **Details** link opens its first category on Category
Detail (`{data-detail-url}/{id}`).

The arrangement is kept in `localStorage` under `finuoso-report-category-cards` (it records where you
were reading, and category ids have no typed default). `restoreCards()` checks every stored id against
the rendered options, and reads the retired key `finuoso-report-category` once as a fallback. The
server renders the first card so the section does not jump; the script clones two `<template>`s
(`reports/partials/category-chart-card` and `-picker`) rather than rebuilding the option list in JS.
`resources/js/budget-report.test.js` covers the manager and `report-charts.test.js` covers
`renderGroupedYearBars()`, of which `renderYearBars()` is the one-series form.

### The budget report page itself

`ReportController`, the Summary report, read from the selected year's vantage point.

- **Summary block**: the two arc-dial gauges and a Jan–Dec over/under column chart. The over/under
  chart never rescales and each gauge takes its unit from its own select (the card-select rule).
  Each of its columns links to that month in Month in Review. A month with no bar has no link,
  because Month in Review answers an untracked month with the latest tracked one.
- **Totals by Year**: a horizontal stacked bar of group totals per tracked year, calendar-anchored
  (one of the report-vantage exceptions). Slots are assigned server-side by descending total and the
  9th+ groups fold into "Other". Legend buttons filter groups live.
  - A real group can be **expanded** into its categories by a chevron (◂/▸) in its legend entry,
    swapping its segment for theirs in place. `BudgetReportService::stacked()` sends every group's
    breakdown eagerly, scaled by the same `$scale` closure as the group total, so the categories sum
    exactly to it and expanding never moves the axis or the printed total. A group's categories fold
    past `CATEGORY_MAX_SLOTS` (7: top 6 + "Other"), and a category is tinted off its group's color
    (`color-mix()` against white), so it reads as "shades of Housing".
  - The synthetic top-level "Other" is **not expandable**: it has no `categories` key and no chevron.
  - Expanded categories join the legend's own wrapping flow right after their group. Each is
    click-to-hide (`.viz-off`), and hiding one **shrinks its group's effective total** for the axis
    and the collapsed bar, so the drawn total never exceeds what is stacked. Hiding a group
    **force-closes** it and drops its chevron; showing it again brings the chevron back collapsed.
  - Expand and hide state are not persisted: chart interaction, not a view preference.
- **The per-year table** (one column per tracked year below the selected one, then its Budget +
  YTD/Actual pair, then next year's Budget when one exists) is **collapsed behind a Show/Hide
  year-by-year detail toggle**, the debt advisor's payment-detail pattern. The trigger sits *outside*
  the Totals by Year card, whose empty-state branch would otherwise hide it. The label switches in CSS
  on Bootstrap's `.collapsed` (`.collapse-toggle` in `app.scss`), so the markup must ship `.collapsed`
  with `aria-expanded="false"`. `grid-zoom.js` and `sticky-head.js` measure a hidden grid as 0×0 and
  re-measure from their `ResizeObserver`s when it opens; re-check that if the wrapper moves.
- Then **Category by Year** (the category-cards rule), **Biggest Movers** (the selected year against
  the one before) and a **savings-rate trend** (the other calendar-anchored exception).
- Category figures are pre-scaled by `BudgetReportService` to `report.amount_display`, the **View**
  menu's radio pair (`data-view-pref-reload`), beside the report selector.
- Charts render through `resources/js/report-charts.js` primitives wired by `budget-report.js`
  (`window.initBudgetReport`), sharing `viz.js` helpers and the `.viz-chart` CSS scope with the
  insurance chart.

## Guided flows

The three flows below run on the shared wizard engine (`docs/wizard-rules.md`).

### The first-run setup rule

`/budget/setup` (+ `/step`, `/save`), `App\BudgetPlanning\StarterSetup` and `StarterSetupController`.
Categories, accounts and a first budget for an account with **no categories yet**, in one sitting,
with one transactional write at Create. A new account is **sent here once**, straight from
accepting its invitation or claiming `/setup` (the landing page rule in `docs/architecture.md`).
After that it is reached from the `set-up-categories` nudge, the Summary report's empty state and
the Set up categories modal's first option (the category-onboarding rule).

- **Its intro is the app's welcome**, titled "Welcome to Finuoso", and no sign-in card is drawn on any
  of its screens. Create answers the `welcome` prompt, so the arrival banner is not followed by it at
  the next sign-in (`docs/prompt-rules.md`).
- **It is the modal's sample set, asked about rather than installed blind.** Every sample category
  starts ticked. Nothing exists until Create, so the category-onboarding rule holds, and installs go
  through `CategorySetInstaller`. Categories are addressed by position in
  `finuoso.sample_categories`, since there are no rows yet. Building from scratch stays the planner's
  Edit Categories mode, linked from the intro.
- **Refused once any category exists**, at start, every step and Create; a second pass could only
  duplicate. Losing that race to a second tab is a redirect with a sentence, not an error.
- **A typical month, written as twelve times it.** People think in months before anything is
  tracked; the planner's figure is annual. Blank is $0 and every category gets a row, as a blank year
  writes it. The review shows Budget Remaining per month, tinted on the year.
- **Accounts are optional and off with Accounts.** Up to three rows of name, type and balance; an
  unnamed row is not created. Each row's placeholder and starting type are one entry in
  `StarterSetup::ACCOUNT_ROWS` (Checking, Credit Card, Savings), and a row posted with no type takes its
  own. **Not:** placeholders in the view and every type falling back to Checking, which made "Visa" in
  the *Credit card* row a checking account with its balance read backwards. While
  `CurrentUser::canConnectBank()`, one line under the rows names bank sync, the first mention before
  Accounts, and says a bank "can make its own ledgers". **Not:** "it can fill these ledgers": a
  feed's first link pre-picks only a same-named ledger. (A first feed into one of these ledgers does
  agree with the bank, by the opening-balance rule in `docs/bank-sync-rules.md`.) A card's figure is what is owed, entered positive and stored negative,
  as the Accounts page does it. A name already taken is skipped and the review says so, rather than
  failing at Create. The step is out of the sequence while Accounts is off, and Create ignores posted
  rows.
- **It writes the current year, and from November next year too**, which the Manage Budgets rule
  allows. From `StarterSetup::NEXT_YEAR_FROM_MONTH` on, `years()` holds both, each written with the
  same typical month twelve times over, and nobody is asked which. **Why:** the launch wave joins in
  December and January. **Not:** the current year alone, which strands a December newcomer on January
  1 in a year with no budget. **Not:** next year alone, which leaves December's tracking with no budget
  to compare against. **Not:** a year picker, a question the newcomer cannot yet answer well. The cutoff
  is `PlanNextYearRule`'s month, so that nudge never asks a new account to plan a year the setup could
  have written.
- **From December it names and lands on next year** (`StarterSetup::PLAN_NEXT_YEAR_FROM_MONTH`,
  `$planYear`, `planYearOn()`). A December newcomer is planning the year about to start, so the budget
  step asks for "a first budget for 2027", says the rest of 2026 gets the same figures, and Create
  lands on the 2027 planner with a flash naming 2027 first. In November the year still has two months
  to run, so the screens name both ("for the rest of 2026 and for 2027") and Create lands on this year,
  saying next year is ready. From January the setup writes and lands on the current year, which is the
  year being planned. Landing on 2027 remembers it as the session's year (the year-memory rule), so a
  link that means December's worksheet names 2026 itself.
- **Every row it writes is a placeholder** (`budgets.placeholder`), so the next-year wizard can still
  plan the year from real history once there is some (the placeholder rule).
- **The arrival: expanded, per month, a banner that stays.** Create redirects with a one-time flash
  (`StarterSetupController::ARRIVAL`, B1's "You're set up…" sentence as its value) rather than the
  toast. On that one render the planner draws every category row `show`, so the categories just
  chosen are visible, and a dismissible `#setupArrival` banner says what was made and offers **Bring
  in your {year} spending**, the year before the one planned, and, while
  `CurrentUser::canConnectBank()`, **Connect a bank**. That year's history is what the next-year
  wizard plans from, so it is the next move rather than one month: Add Past Years when that year is
  over, or its worksheet when it is this year (a December setup), since Add Past Years lists only
  earlier years. **Not:** *Record what you spent last month*, which put one month in and left the
  typed guess standing as the plan. `write()` also saves `budget.amount_display =
  Monthly` through `ViewPreference::put()`, since every figure was typed per month; the Amounts
  picker switches it back. It no longer turns the worksheet's single-month mode on: that was for the
  old banner's `?month=` link, and a year of history comes in on the full grid. **Not:** a stored "just set up" state, or making expanded groups a
  preference: groups load collapsed as the page's default, and a later visit is an ordinary one.
  **Not:** the toast, which vanished while the reader was still looking for what it described, over
  collapsed groups and annual figures the review had shown per month.
- **The optional tools are offered last, every box unticked.** A new account starts with the core
  only (`docs/module-rules.md`), and this step is where it hears the tools exist. A tool is on only if
  ticked at Create (a missing box reads as *off*), written through `ModuleController`'s own
  `firstOrCreate` with the guidance snapshot dropped after. It lists what the instance offers less what
  the account already has, and is out of the sequence when that is nothing. A posted tool it does not
  offer is dropped silently (the tolerant-middle rule). It comes after the budget because the money
  questions are the point.

### The budget review walk-through rule

`/reports/budget/{year}/walkthrough?month=&step=`, `App\BudgetPlanning\BudgetWalkthrough` and
`BudgetWalkthroughController`. One tracked month read through Month in Review, Where to Focus and the
Next-Year Planner, a screen each, then a wrap-up naming one thing to do about each. Reached from Month
in Review's toolbar and the `month-review` sign-in prompt.

- **It condenses the reports and never computes.** Each screen is the report's own array, mostly left
  out, linking to the report in full. It is an order to read three reports in, not a fourth, so it is
  not in `BudgetReport` or the selector. The planner screen lists lines carrying
  `BudgetPlannerReportService::ATTENTION_FLAGS`, the report's "worth a second look" set.
- **A GET flow.** It writes nothing, so its state is the month and the step, and each screen is an
  address Back understands. The engine's partials work unchanged under GET.
- **Its steps are derived.** Where to Focus is a stop only when the year has a budget. A year with
  nothing tracked has no walk-through and goes to Month in Review. Only the screen on view computes its
  report; the wrap-up computes each stop's once.
- **Its one onward write belongs to another flow**: the wrap-up offers *Plan {year+1} step by step*
  while that year has no budget.

### The next-year wizard rule

`/budget/manage/plan/{year}`, `BudgetPlanWizardController` over `App\BudgetPlanning\NextYearPlan`. It
plans `{year}` from `{year}−1`, one cash-flow section per screen. Each line shows its budget, its
projected or actual year, and the Next-Year Planner's suggestion with its sentence; the reader keeps
the budget, takes the suggestion or types a figure, and one transaction writes the year.

- **It creates a year and never rewrites one**, with one exception below. It is Manage Budgets' Add
  made into a flow, so a year that already has a budget is refused with a pointer to Reset Budget, at
  the start and again inside the save transaction (a second tab may have made it). Revising a year is
  the planner's job.
- **The placeholder rule.** A year made only of the first-run setup's untouched figures
  (`Budget::isPlaceholderYear()`: at least one row, every row `placeholder`, none itemized) is planned
  as if it had no budget (`Budget::canBePlanned()`), and the save replaces those rows in the same
  transaction. **Why:** setup always writes the year a newcomer would plan (2027 in December and in
  January), so before this the wizard was never offered to a new account, and its typed guesses
  stood in for the history it had just brought in. While replacing (`NextYearPlan::$replacing`) each
  line starts on its placeholder, not the basis year's budget, and the screens call it the *starting
  budget*: a January newcomer's basis year has no budget, and starting on it would write $0
  everywhere. The basis year's items are not carried, since the placeholder is the figure kept.
  - **A row stops being a placeholder the moment its amount changes, by any writer** (`Budget::saving`):
    the planner, an item, a copy, giving. A note does not count, since it says nothing about whether
    the figure is still a guess. One changed row makes the year an ordinary budget again, refused as
    before, so a figure the reader typed is never overwritten. The save keeps a note added to a
    placeholder; a line without one carries the basis year's, as a copy does. **Not:** comparing
    `created_at` with `updated_at`, which a note edit moves and a same-figure save does not.
  - The doors follow: the Next-Year Planner's toolbar and the walk-through's wrap-up read the report's
    `canPlanNext`. `PlanNextYearRule` is unchanged: a placeholder year is a budget to it, so it never
    asks a new account to plan a year the setup wrote.
- **It reads the Next-Year Planner and never re-derives it.** Suggestions and sentences come from
  `BudgetPlannerReportService::report({year}−1)`, so the two cannot disagree. Every figure on offer is
  the user's budget, their own history with its reason, or one they typed (seed-never-invent,
  `docs/help-rules.md`).
- **Every line starts on its budget, even at $0**, so Next all the way through writes exactly what a
  copy from Manage Budgets would. **Not:** starting unbudgeted lines on their suggestion, which the
  planner rule calls "a guess the reader should make on purpose".
- **An itemized line is carried with its items and offers no choice** (`PlanChoice::Items`). Its
  amount is derived (the auto-rollup rule), so a typed figure would be undone by the next item edit or
  would have to delete the items. A posted choice on such a line is ignored.
- **It writes a row for every category**, as a blank year does, each note carried as a copy carries
  it; an unbudgeted line arrives as `$0.00`, not missing.
- **Three ways in, each offered only where the wizard takes the year**: the Add modal's fourth option,
  the planner report's toolbar while `{year}+1` has no budget, and `plan-next-year`'s CTA. **Not:** a
  seasonal *prompt* as well: "next year has no budget" can be read from the data, so it is guidance
  (`docs/prompt-rules.md`'s test).

Typing into a line's own-figure box ticks its radio (`resources/js/budget-plan.js`); without
JavaScript the reader ticks it. Each section also offers **Use every suggestion** and **Keep every
{year}−1 budget**, which tick that radio on every line that has one and write nothing: still a choice
made on purpose, once per section. A line with no suggestion keeps its choice and an itemized line has
no radios. The pair renders `hidden` and the script shows it, so a page without JavaScript never offers
a button that does nothing.
