# Budget planner rules

The load-bearing reasoning behind the budget planner and the year model it shares with the
worksheet and report (`/budget`, `/budget/manage`, `<x-year-nav>`, `BudgetSummaryService`,
`YearNavigationService`, `BudgetReportService`). Moved out of `docs/architecture.md` verbatim.
Read this before changing anything it covers.

- **Year navigation rule**: `<x-year-nav>` serves the budget planner, the tracking worksheet and the
  budget report. The prev/next buttons are **glyphs** (`«`/`»`, `.year-nav-arrow`, equal width) with
  the year they jump to in `title`/`aria-label` — the old "« Previous (2024)" labels made three
  wildly different widths in one centered row, which wrapped on a phone and stacked the title
  between the two buttons. Only the **year** is a dropdown toggle, not the whole title ("Budget
  year" is a label, not a choice); its caret is hidden below `md`, because horizontal space on a
  phone is the problem the component exists to solve, and the bold weight is the affordance there.
  The list comes from `YearNavigationService::navigableYears()` — **every year holding data**, plus
  the year on screen and the current one, so the picker always contains where you are. "Holding
  data" is `yearsWithData()`, the union of budgeted and *tracked* years, and it is the one
  definition all three navigation answers read: `previousYearWithData()` and `nextYearWithData()`
  go through it too, because a picker offering a year the `«`/`»` arrows skip past is worse than
  not offering it. It was budget-derived until the backfill work, which made a tracked year with
  no budget an ordinary state rather than a curiosity — that is what a backfill produces, and what
  deleting a year from `/budget/manage` produces deliberately — and such a year was reachable only
  by typing its URL. Two things stay budget-derived and are not oversights:
  `latestBudgetYear()` (both callers copy a *budget* forward, and a tracking-only year has none to
  copy) and `totalsByYear()`, which feeds `/budget/manage` — a screen about budgets lists budgets,
  and `/backfill` is the screen that lists the rest.
  On the report the selected year is the **vantage point**, not a scope: see the report-vantage
  rule below. The picker closes with a divider +
  **Manage Budgets**, the scenario switcher's shape: divider only when there is a list to divide,
  manage link unconditional, since it is the only way to reach a year the picker does not hold
  yet. It renders on all three pages — the component has no per-page conditionals and this is not
  where to start adding them. The component also has a **default slot**, emitted under the title
  row, and **two** pages fill it: the planner with its Budget Remaining chip, the report with its
  *Return to current year* button. Both are the same kind of thing — one figure or one control that
  has to stay on screen while a long page scrolls under it — which is why they ride in the band
  rather than sitting loose above the content, and why neither is full width (see the
  report-vantage rule). The worksheet leaves the slot empty. Note the budget planner's Edit
  Categories mode swaps this title out and must restore it with `innerHTML`, not `textContent`, or
  the picker is gone for the rest of the visit.
- **Report-vantage rule**: on the budget report the selected year is the **vantage point every
  comparison is made from**, not a scope applied to one block. Selecting 2024 stops the table's
  past columns at 2023, makes the blue pair *2024 Budget / 2024 Actual*, points the next-budget
  column at the first budget after 2024, and compares 2024 with 2023 in Biggest Movers. The
  exceptions are the two sections that **list** years rather than compare them — Totals by Year and
  Savings Rate by Year — which stay anchored to `now()->year`: there is nothing in them to re-point,
  and re-scoping them would restate the whole multi-year history on every year move.
  `BudgetReportService::multiYear()` therefore takes the year and holds **both** anchors at once —
  `$monthsElapsed` for the vantage year, `$calendarYear`/`$calendarMonths` for those two sections and
  for the `<= now()->year` clamp on tracked years that keeps a stray future entry off every axis.
  Three consequences. `BudgetSummaryService::monthsElapsed()` already answers **12** for a past year
  and **0** for a future one, so a finished year's "YTD" figure is its whole year with no new
  proration anywhere, and a future year arrives with an empty movers list for free. The actuals
  column is labeled `YTD` **only** on the calendar year and `Actual` otherwise, and renders the
  muted em dash when `monthsElapsed` is 0 — the "not tracked yet" convention, since a year that has
  not happened must not claim `$0.00`. And from a *future* vantage the calendar year becomes a past
  column while still being in progress, so past figures scale with the same conditional `stacked()`
  uses (`< $calendarYear ? ÷12 : ÷ elapsed`) and that column carries a `YTD` suffix — invisible in
  Annual display, wrong by a factor of three in Monthly. The way back is a **solid `btn-primary` of
  normal width**, filling `<x-year-nav>`'s default slot (the Edit Categories *Done* treatment,
  primary because it leaves a view rather than finishing an edit), rendered only when the report
  year differs from the calendar year and deliberately **outside** the no-categories empty-state
  branch, or a user who wandered into an empty year would have no way out. It was `w-100` while it
  sat loose under the header; it lost the stretch when it moved **into** the slot, because the band
  is sticky and full width there would widen the one row that has no grid below it to match — the
  button is the exception to the surface's width, not an expression of it. It is a plain link, not
  a script: an explicit `{year}` param is what writes `YearParam::SESSION_KEY`, so the planner and
  worksheet come back to today with you.
- **Manage Budgets rule**: creating and deleting a budget year live on `/budget/manage`
  (`BudgetYearController@manage`, `budget/manage.blade.php`) and nowhere else. The one apparent
  exception is not one: the **next-year wizard** (`/budget/manage/plan/{year}`, below) is the Add
  modal's fourth option, *Plan it step by step*, made into a flow. It lives under this page and
  takes only a year that does not exist yet. The **first-run setup** writes the current year's rows
  for the categories it creates, which is no more than typing into the planner's own current year
  does (`BudgetEntryController` creates a row on the first figure): a new account's first year was
  never made on this page. There is **no
  Edit** — a year is not a record, only the key `budgets` rows are grouped under, so there is
  nothing to rename; rewriting a year's figures is **Reset Budget**, which stays on the planner
  where the year it acts on is the one on screen. One card per year, its stats from
  `budget/partials/_year-stats.blade.php` (stats only, no charts — the manage-scenarios rule's
  reasoning), with Worksheet/Report links and Delete in the header. Fed by
  `YearNavigationService::totalsByYear()` + `trackedCountsByYear()`, one grouped query each, which
  is why the screen does not call `BudgetSummaryService::totalsForYear()` per year; the join in the
  first is safe only because `scopeForUser` **qualifies its column** (`categories` carries a
  `user_id` too). The card carries **two counts that deliberately disagree**. "Categories budgeted"
  is `totalsByYear()`'s `entries`, a conditional `SUM` over **non-zero** amounts — counting rows
  let a card read "9 categories budgeted" beside the em dash `BudgetRemaining::budgeted()`
  correctly prints for a year holding nothing, and a year of nothing but `$0` placeholders still
  belongs in the list (it is in the picker), so it stays with `entries` at 0 and the view renders
  *Nothing budgeted yet* rather than a bare "0 categories". The delete confirmation's
  `budget_entries` counts **rows**, because a `$0` row and any note on it are destroyed as surely
  as a funded one, and the figure that speaks for a delete has to name what actually goes. The
  second count the card names is `trackedCountsByYear()`, and it is **tracking worksheet
  entries** — never "tracked months": those are category-months and the number runs into the
  hundreds, which against a twelve-month year reads as a bug. Same noun in both delete modals
  (`describeImpact()` here, the category-impact list on the planner), where the identical phrase
  carries opposite fates. The page is **fetch-driven**, not `data-modal-form` like Manage Scenarios: Add
  posts to the existing `BudgetYearController@store`, which is JSON and already answers 422 on a
  year that exists, and reusing it unchanged beats matching the other screen's plumbing.
  **Delete's scope is deliberate and load-bearing**: `purgeYear()` removes `budgets` rows and,
  by the DB cascade on `budget_items.budget_id`, their sub-items — `tracking_entries` has no
  foreign key to either and **survives**, the same scope Reset Budget has always had. That is not
  obvious from the button, so the confirmation quotes it out loud from
  `App\Support\BudgetYearDeletionImpact` (counted on demand, `CategoryDeletionImpact`'s shape and
  its reasons) and the confirm button stays disabled until the counts land. The consequence — a
  year whose tracking outlives its budget — used to make that year unreachable from the picker; the
  year-navigation rule's union closed it, so the confirmation's promise that the figures "remain and
  are still on the tracking worksheet" is now reachable as well as true. The card also carries the
  year's **coverage** (see the backfill rule), which is a different question from either count: the
  entry count says how much is stored, the coverage says how much of the year is *represented*.
- **Budget Remaining rule**: the planner's headline figure, `in − out − transfers`. Transfers are
  subtracted for the reason `tracking/partials/_grid.blade.php` already states —
  `CashFlow::unfavorableWhenOver()` is true for `Expense` alone, so a transfer is cash leaving the
  budget exactly as an expense is. `App\Support\BudgetRemaining` owns the arithmetic and the three
  tints (`text-danger` below zero, `text-warning-emphasis` within
  `config('finuoso.budget_remaining.warn_within')` of it, `text-success` above), plus a fourth
  state: a year with **nothing budgeted** reads as an em dash, not a confident amber `$0.00` — the
  "not tracked yet" convention the worksheet's Over/Under rows already follow. `-emphasis` on the
  middle one only, because plain `.text-warning` is `#ffc107` and unreadable as text on a light
  surface; its neighbors stay on the plain tokens, matching `tracking-totals.js`. It renders
  **twice** — a Summary `<tbody>` at the foot of `#categoryTable` (which carries **no
  `data-cash-flow`**, or every insertion path in the page's script would find it) and a chip in the
  sticky band through `<x-year-nav>`'s slot, because the figure has to stay on screen while a long
  category list scrolls past. `recomputeBudgetRemaining()` in `budget/index.blade.php` repaints
  both after every autosave, at the six sites `recomputeCashFlowTotal` is already called from; it
  is a **whole-table pass** and reads the threshold off `data-warn-within`, so the server stays the
  one definition — the same deliberate duplication `tracking-totals.js` carries, and the two must
  move together. The tint is decided on the **annual** figure and only the printing goes through
  `formatDisplay()`, so flipping **Amounts** between per-year and per-month rescales both readouts
  without ever repainting a color. Only the chip hides in Edit Categories mode; the Summary stays,
  because adding, moving and deleting categories is what that mode is for and all three recompute.
- **Remembered year rule**: those same three pages are three views of *one* year and the navbar links
  to all of them with bare, year-less URLs, so their `{year?}` controllers resolve through
  `YearParam::resolve()` rather than `clamp()`: an explicit param is remembered in the session
  (`YearParam::SESSION_KEY`) and a missing one reads that memory back, falling through to the current
  year when there is none. Two halves are load-bearing. Only an **explicit** param writes — had the
  null path persisted its own fallback, the first bare visit of the year would pin the session there
  and a user who never touched the picker would stop following the calendar. And every **write**
  endpoint keeps calling `clamp()` (they abort on an out-of-range year instead of clamping), so
  saving a cell can never move the year the pages open on. The payoff is that no link changes:
  the navbar, the landing-page redirect and the empty-state links all stay year-less and land where
  the user was. The two dashboard budget widgets are the deliberate exception — they always read
  `now()->year`, so their links carry that year explicitly rather than following a memory their own
  numbers do not share.
- **Category-deletion rule**: `DELETE /categories/{category}` is reached only from the **Delete**
  button in the planner's Edit Category modal or the **pencil** on any planner row (the same modal
  either way), which hands off to `#deleteCategoryModal` per the confirm-handoff rule. A category
  carries more than the planner shows, so the confirm quotes live counts from
  `GET /categories/{category}/deletion-impact` (`App\Support\CategoryDeletionImpact`) and the confirm
  button stays disabled until they land. **Budgets — with their items, by a second-level cascade —
  and the entire tracking history are destroyed**; there is no merge, because summing a year or a
  month into another category silently restates *that* category's history. Transactions
  (`nullOnDelete`) may instead be handed to a replacement, restricted to the **same cash flow** for
  the same reason `cash_flow` is immutable on edit — `TransactionSummaryService` reads sign from the
  category. Aliases and any Category Spotlight widget follow that replacement; with none, aliases
  cascade and the widget keeps its "no longer exists" card. Counted on demand, never rendered onto
  every row: it would be four subqueries on the app's hottest page for a modal that rarely opens, and
  a count baked in at render goes stale during a long edit session. Three things in the planner's JS
  are load-bearing: the delete **reloads the page when `categories_remaining` is 0** (the empty
  state, the setup modal and `hasCategories` are all server-rendered — and the check must use the
  server's count, since a `.group-placeholder` row also carries `.category-row`); it calls
  `recomputeCashFlowTotal` as well as `recomputeGroupTotals`, because a delete is the one edit that
  moves a section total; and it must **not** call `persistOrder`, which drops empty groups from its
  payload and would post an empty list when a section's last category goes.
- **Category-onboarding rule**: **sign-up seeds nothing**, so every account begins with zero
  categories and this is the first-run path, not a recovery path. A user with none gets a
  **Set up categories** modal
  (`resources/views/components/category-setup-modal.blade.php`) from the budget planner's and
  tracking worksheet's empty states — never the deprecated `/categories` page, and never opened
  automatically. Three ways in: the richer `config('finuoso.sample_categories')` set
  (`POST /categories/sample` → `CategorySetupController`, refused once any category exists,
  `back()` so it returns to whichever page opened it); Edit Categories mode; and an inert
  "Planned" import placeholder. Consequences to keep: the planner's `#categoryTable` **always
  renders**, all three cash-flow sections, empty or not — Edit Categories mode is how a first
  category is created, and every insertion path anchors on a section's `.cash-flow-total` row
  (it is only `d-none` while empty, revealed by `setEditMode`). Reaching the mode from tracking
  is `/budget#edit-categories`, consumed by `enterEditModeFromHash`; on the planner itself the
  page intercepts `#setupFromScratch` and switches in place. `App\Services\CategorySetInstaller`
  writes the set and numbers `sort_order` per (cash flow, group) so the authored order survives.
  It is the *only* caller path — there is no sign-up seeding to keep in step with it; the
  first-run setup below installs through it too, with the reader's unticked lines left out. A
  fourth way in, **Set up step by step**, heads the modal (the first-run setup rule).
  The set's **groups are anchored to COICOP 2018**, the UN classification of household consumption
  by purpose, and its own config header carries the division per group. That anchor was chosen in
  2026-09 over the obvious alternative — naming rows after the seventeen merchant labels the CSV
  importer answers in — because those are one synthetic dataset's vocabulary rather than a
  published standard, so a pool named after them would be stranded the day that data changed. The
  two are bound only by `tests/Unit/SampleCategoryCoverageTest.php`, which asserts every merchant
  label has *somewhere* to land here; before the pool was rebuilt on that footing, ten of the
  seventeen had nowhere. See the merchant-category rule in `docs/csv-import-rules.md`.
- **Budget sub-items rule**: a budget entry with items has a *derived* amount
  (`Budget::syncAmountFromItems()` runs in the same transaction as every item mutation);
  direct amount edits are rejected with 422 while itemized. Every budget-entry mutation
  (inline amount, item change, note, remove-itemization) returns one shape,
  `App\Support\BudgetPayload::make()`, and the planner repaints a row from it in one place.
  `BudgetItemController::storeMany()` writes several items under one rollup; it exists for the
  recurring-charge rule's remainder and is otherwise the same write.

## The planner page itself

`BudgetController`, `BudgetEntryController`, `BudgetYearController`, `BudgetItemController` — amounts are edited inline in the row (autosaving, no Save button); three hover-revealed icon buttons per row open the **Edit Category** modal (pencil — the same modal Edit Categories mode opens, so renaming one category costs no mode switch and no scroll back to find it; dropped below `md`, where the mode is the path anyway), the *note* popup (`budgets.note`) and the *itemize* popup. The note icon reaches that popup **through a popover** once a note exists — see the note popover rule. An itemized row's input is locked (padlock, `.derived`) and clicking it opens the itemize popup, whose blank draft row becomes a real item as soon as it has a name (amount optional, defaults 0) and whose "Remove itemization" (`DELETE /budget/{year}/categories/{category}/items`) drops every item, leaving the rollup as a directly editable amount. In Edit Categories mode a click on a *group header* opens an Edit Group rename modal: `PUT /categories/group` mass-updates `group_name` for one cash-flow section only (groups are a string column, not a table), rejects a name that section already uses, and is skipped entirely for a still-empty group, which exists only in the browser. Every write the mode makes — reorder, Sort, regroup, rename, add, edit, delete — reports through the page's one autosave toast (`amountCells.indicator`, borrowed rather than a second indicator): *Done* is an exit, not a save, and without the toast it reads as the moment a draft is committed. Creating an empty group writes nothing and so toasts nothing; its banner already says it will not be kept. With zero categories the page still renders the table and hosts the setup modal — see the category-onboarding rule. The Edit Category modal is also the only route to deleting a category — see the category-deletion rule. **Reset Budget**, the **Amounts** unit and the **View** dropdown all act on the displayed year or its layout, so `setEditMode` hides all three alongside each other and Done takes the whole toolbar row. That **View** dropdown carries the three `budget.*` keys from the view-preference rule: *Group headings* (off = `:not(.show-groups)` hides the headers and reveals every row, leaving each group's collapse state untouched so turning it back on restores exactly what was open — edit mode *borrows* groups back for its drag targets and rename modal without touching the preference), *Previous year* and *Notes*. The latter two share **one** optional `.detail-col`, rendered always and shown by CSS at `lg` and up: Previous Year wins the slot and the note falls back to its hover icon, and a note only replaces that icon on a row that has one. The column's two occupants are sized oppositely on purpose — the prior-year figure shrinks and right-aligns against the amount it is compared with, the note takes the slack and left-aligns against the name it belongs to. Note that `.budget-amount-cell` is `display: flex`, so a `width` on it shrink-wraps the flex box instead of sizing the column; the width rules exclude it and let the group-header/total rows set that column. Clicking a **cash-flow heading** expands or collapses every group in that section ("any collapsed → expand all"), a no-op while editing or with groups hidden. The table closes with a **Summary** `<tbody>` — the three section totals restated and a color-coded **Budget Remaining**, mirrored by a chip in the sticky year band; see the Budget Remaining rule

## The report's card-select rule

The budget report has **one control per thing that has a unit, and it lives on that thing**. The
page's own top-right row holds a **View** menu (`Category amounts are:`, a radio pair over
`report.amount_display`) and a **report selector** naming which report you are reading (see the
report-selector rule below). Every card that has a unit of its own carries a select
in its own header instead: `Cash Out vs. Budget` (`App\Enums\ReportGaugeView`,
`report.gauge_view`) and `Net Cash Flow` (`App\Enums\ReportCashGaugeView`,
`report.cash_gauge_view`).

That split is the rule. A page-wide "Per month" that also reached into a card whose own select said
"Annual total" would leave the reader no way to tell which one the needle obeyed, so each gauge
**overrides** `report.amount_display` and the View menu's key now governs only what is left — the
per-year table, Totals by Year, Category by Year and Biggest Movers, which is why its heading names
*category amounts* rather than amounts. `BudgetReportService::summary()` does not take a display
unit at all; its signature is the enforcement.

Both gauges ship **every** view in the payload, so a select repaints its own card
(`wireCardGauge` in `budget-report.js`) and needs none of the `data-view-pref-reload` the View
menu's radios use — those figures are scaled server-side, so there is nothing for the page to
repaint. The radios also need no `data-view-pref-value`: that attribute exists so a radio *group*
can drive a boolean key, and this key is a string enum whose own `value` is what gets sent.

**The two gauges make different claims with their selects, which is why they have two enums rather
than one.** The spend gauge's views are two different readings. **Annual total** is a progress
dial: the year's actual so far against the **whole twelve-month budget**, deliberately not
prorated, so the needle a quarter of the way round in March means a quarter of the year's budget
spent. **Monthly average** is a pace dial: the actual over the months that carry data, against
`annual ÷ 12`. The cash gauge's two are one reading in two units — its net and the plan it is
measured against both divide by the same elapsed months, so the needle lands in exactly the same
place either way and only the figures change. Sharing one enum would put a label on one card that
lies about what its select does.

The second spend view exists because the first cannot be made honest by prorating it. A prorated
reference divides the budget by **calendar** months elapsed (`BudgetSummaryService::monthsElapsed()`,
which is what `expected_ytd` uses and what this gauge used to read), so a user who has tracked
through June while it is August is shown six months of spending against eight months of budget and
reads a surplus that is entirely the two missing months. `BudgetReportService::expenseTotalsByMonth()`
is the one measure both this gauge and the monthly over/under chart divide by: a month is tracked
when it has an expense entry, never because the calendar has passed it — the same distinction the
over/under chart already drew by leaving an untracked month `null`. That measure is also the
gauge's **gate**: an income-only tracked year renders the empty-state copy instead of pinning a
needle at zero against a budget, since no expense month tracked is not a month of zero spending.
The tracked-month count appears in the *monthly* caption only, because there it is the divisor;
the annual view divides by nothing and naming a count there invites the reading that its figures
cover only those months, when both sides already cover all twelve.

The readout inverts what a gauge leads with. `drawGauge`'s optional `readout` spec key takes the
big `.viz-gauge-value` slot, and as an object it splits into `amount` (the figure, at the slot's
own size) plus `tail` — the words giving it meaning, one step down and back to normal weight in
`.viz-gauge-value-tail`, still well above the caption. So the spend gauge leads with
`$8,700 left for 2026` / `+$150.00 mo. avg.` and demotes the actual-vs-budget pair to the caption:
the difference is the number the reader came for and was the one figure the card never printed.
The annual line names what is **left** because that is how a budget with months still to run is
read, flipping to `over budget for {year}` once there is an overspend; the monthly line is
**signed** instead — `+` is over, the same direction and the same bad as the over/under column
chart beside it — because "left" means nothing about an average. The SVG's `aria-label` still names
the measured value, so the accessible name did not change with the visual emphasis. The arc keeps
one reference tick; a second "pace" tick on the annual view was considered and dropped, because
Monthly average *is* the pace answer.

Both gauge keys are in the typed registry rather than `localStorage` alongside the report's
section select and its Category by Year cards: those record *where you were reading* (which
section, which categories) and survive
the year selector's reload, while these are how the page draws itself and are worth following
between browsers — the view-preference rule's own test, and their defaults being enum cases are
exactly the typed defaults that rule requires. The report selector is neither: it stores nothing,
and it is a select rather than a third menu item because it names the *page* you are on, not how
that page draws itself.

## The report-selector rule

Each budget report is **its own route and its own server render** — a case of
`App\Enums\BudgetReport`, a route named by its `routeName()`, and a view. The selector
(`reports/partials/report-select`) carries each report's address for the year being read and
navigates on `change`; it is not a section switch. Three reasons. Computing every report to show
one would spend each report's queries on every visit, and the Summary is already heavy. The
selector names the page, so the URL should too — a report can be linked from a nudge
(`OverBudgetRule` opens Category Detail for one line and Where to Focus for several) or
bookmarked. And the choice is deliberately **not remembered**: `/reports/budget` is always the
Summary, because a remembered report would make the navbar entry land somewhere different from
what it says.

Every report's route takes the **year as its only required parameter**, which is what lets
`<x-year-nav>` (`route(name, year)`) move between years without leaving the report; the year
arrows' inline script appends `BudgetReport::pathSuffix()` for the same reason. Category Detail is
the one report whose address names something besides the year, an optional `{category}` segment
after it (the Category Detail rule); `<x-year-nav>`'s `query` prop and the arrows' `$suffix` carry
it. An explicit year on any report
writes the remembered year. The selector renders in a report's **empty states too** — it is the
way back to the Summary — and resets itself on `pageshow`, since a page restored from the
back/forward cache otherwise shows the option chosen on the way out. The Export modal is one
partial (`reports/partials/export-modal`) fed a CSV address; a report's CSV is the one export
route with `?report=<case>`, an unknown name falling back to the Summary's file.

## The Where to Focus rule

`/reports/budget/{year}/focus`, `App\Services\BudgetFocusService`. Which few spending lines
account for the year's overage. Five decisions, each the opposite of a plausible default:

- **Ranked by dollars over, never percent.** A $40 line at 200% outranks a $300 overage on
  groceries under a percent sort, and that is the wrong thing to show someone short of money.
- **Budget-to-date is prorated by months that carry tracking**, counted across all spending for
  the year — the spend gauge's rule, not `ytdComparison()`'s elapsed months. A year tracked
  through June and read in August would otherwise hide every overage behind two empty months.
  The consequence to know: a line with nothing entered in a month other lines have entries for
  counts as zero spent that month.
- **No display unit.** The report ignores `report.amount_display` and has no View menu; an
  overage divided by twelve is not a figure anybody acts on.
- **A month is "over" above annual ÷ 12**, because a budget is one annual figure. A lumpy bill
  therefore reads as over in its paying months. The pattern column (most / some / one month, and
  *about the same each month* for a steady line) is what lets the reader tell that from a real
  problem, and no pattern is claimed from fewer than three tracked months. The Seasonality report
  on ROADMAP is the fuller answer.
- **Unbudgeted spending is listed apart and never ranked** — there is no budget to be over, and
  folding it in at "100% over" would put every forgotten line at the top.

Income and transfers are left out entirely. *Projected year end* is
`BudgetProjectionService`'s figure (the year-end projection rule below), never worked out here.
It and *To land on budget* appear only for the calendar year while months remain.

## The year-end projection rule

`App\Services\BudgetProjectionService::yearEnd()` is the **one place a category's year-end figure
is worked out**. Where to Focus and the Next-Year Planner both read it, and the Year-End Forecast
on ROADMAP will; a report computing its own would put two different year ends for one line on two
pages of the same report. Three methods, each wrong differently:

| Method | Figure | Wrong when |
|---|---|---|
| `pace` | tracked ÷ months tracked × 12 | the line's big month has already happened |
| `seasonal` | tracked + what the *same remaining months* held last year | this year is not like last year; needs last year to have tracked **every** remaining month |
| `budget` | tracked + remaining months at budget | the plan is not holding |

`expected` is `seasonal` where it exists, else `pace`; before anything is tracked, last year's
total, then the budget. A finished year needs no method — every figure is what was tracked. `low`
and `high` are the spread of the methods for that one line; the Forecast prints them per line and
builds its own headline range differently (the Year-End Forecast rule).

"Months tracked" here is counted across **every cash flow** for the year: a month is known once
anything is entered for it, and a category with no entry in a known month spent nothing in it.
The consequence to know: `seasonal` can put last year's November and December onto a line that
has gone quiet this year. That is correct for a once-a-year December bill and wrong for a
cancelled gym, and the two are indistinguishable from the data — which is why the Planner's
"budgeted, nothing tracked" flag reads the tracked figure and not the projection. Tracked totals
never will tell them apart; the recurring-charge rule below is what puts the difference in front
of the reader instead.

## The recurring-charge rule

`App\Services\RecurringChargeObserver` reads a budget line's **ledger** and lists what repeats in
it: the merchant, how often (`App\Enums\ChargeCadence`: monthly, every three months, once a
year), a typical amount, and the date it was last charged. Each is an `App\Support\RecurringCharge`,
never stored. It exists because a budget line is a lump sum, and a lump sum cannot say that $600
of it was a gym that stopped charging in August. Seven decisions:

- **A reading, never a verdict.** Nothing here calls a charge cancelled, changes a suggestion,
  raises a flag or feeds a projection. A charge with no occurrence for longer than its cadence's
  grace (two missed monthly charges, not one) reads *"last charged Aug 3, 2026, none since"* —
  **wording, not a judgement**. The same ledger looks identical for a cancellation, a changed
  card and an account that stopped syncing, and only the reader knows which. Detecting
  cancellations was considered and refused for that reason; so is the word "cancelled" in any
  copy, which both test files assert.
- **Cadence comes from the gaps, not the amounts.** The median gap between charge dates decides
  it, so one late or doubled charge leaves the reading alone, and a utility bill that moves
  every month is still monthly (its amount reads "about $310.00"). A merchant visited every few
  days has no cadence and is not reported: that is a habit, and an item cannot describe one.
- **Grouped by `MerchantNormalizer::key()` on the payee**, the grouping the import classifier's
  history tier already uses, so `PLANET FITNESS #1234` and `#0871` are one merchant. Grouped in
  PHP rather than SQL for `CardChargeObserver`'s reason (date arithmetic is dialect-specific).
  Unlike that observer the current partial month **counts**: this counts occurrences, it does
  not sum months.
- **It is an offer behind a button.** The itemize popup's **Suggest from ledger**
  (`GET /budget/{year}/categories/{category}/items/suggestions`, seeds only) lists each charge
  as a ready-made item at a year of its typical amount, with the source sentence beneath it and
  kept as the item's note. Charges still running arrive ticked; one with "none since", or one
  the line already lists by name, arrives unticked. Nothing is written until **Add selected**.
- **Accepting them never changes the line's total by itself.** The offer ends with an
  **Everything else** row holding what is left of the line's figure after what is already
  itemized and what arrives ticked. That is why the write is one request
  (`POST …/items/batch`, `BudgetItemController::storeMany()`): items saved one at a time
  re-derive the amount after the first, so the figure the remainder was measured against is
  gone by the second and a $1,500 line becomes the $900 its charges add up to. The remainder is
  fixed when the offer is fetched and does **not** follow the ticks — unticking a charge is how
  the reader takes it out of the budget, and a remainder that grew to compensate would undo it.
- **An item keeps no link to its merchant.** No column ties a `budget_items` row back to the
  ledger, so the app does not watch an item for going quiet; "already an item" is a name match
  and nothing more. A stored link is what a standing nudge would need, and it is on ROADMAP
  with the honesty test that nudge has to pass first.
- **The Next-Year Planner shows it only where a line is in question** — the "budgeted, nothing
  tracked" and "unusual year" flags, under the Why column: the items the line is already made
  of, then each repeating charge's sentence, then a link that opens that line's popup
  (`/budget/{year}?itemize={category}`). A line running to plan gains nothing from a list of its
  own bills. The report's CSV does not carry it yet.

**It is silent far more often than it speaks, and that is correct.** It needs about three months
of categorized transactions for a monthly charge and over a year for an annual one, the ledger is
optional, the worksheet is filled without it, and a new bank connection reaches back ninety days.
With Accounts off `Account::visible()` matches nothing, the button is not rendered, the seeds
endpoint 404s and the report prints nothing. Window and per-line cap are
`config('finuoso.recurring_charges')`; the gap bands are the enum's, since they are what each
cadence *is*.

## The Year-End Forecast rule

`/reports/budget/{year}/forecast`, `App\Services\BudgetForecastService`. Where the year lands,
and how much is left over when it does. Five decisions:

- **"Left over" is Budget Remaining on projected figures** — in − out − transfers, through
  `App\Support\BudgetRemaining::of()` rather than a second copy of the arithmetic. Transfers are
  subtracted because money already sent to savings is not spare, so a reader who moves *less* to
  savings than planned sees that as more left over; that is the definition working, not a bug.
  The planner's amber "nearly spent" band is not used here: the figure is green above zero and
  red below.
- **The range is the spread between whole-year methods, not a sum of per-line ranges.** Each of
  the projection's three methods is summed over *every* line (a line a method cannot speak for
  falls back to its expected figure, so no method is a partial sum), and low/high are the least
  and greatest of those totals. Summing each line's own low and high assumes every line misses
  in the same direction at once and prints a range nobody's year lands in. The per-line range is
  still shown in the detail table, where it is true of that line.
- **Earlier years are compared through the same *tracked* months**, not a calendar cut and not
  whole years — the question the Summary report's whole-prior-year columns cannot answer.
- **A finished year is how it ended.** No methods, no range, and the headings drop "projected".
  A year that has not started, or has nothing tracked, is an empty state rather than a forecast
  made of the budget alone.
- **"Where it could go" lists and never ranks.** Debts (count and total owed), retirement (a
  link) and unfunded savings goals (count and total still to save), alphabetical because any
  other order is a ranking. Which is *best* is the instruction the debt–savings contact rule in
  `docs/debt-rules.md` declines to issue. This card is a **co-location on a budget-layer page**,
  the `StaleFigureReview` shape, not a sixth contact: it reads each side by its own column and
  relates neither to the other, and no figure on it is computed from the projected surplus. Do
  not add "this would clear your Visa in N months" here — that is the debt advisor's payment
  axis, reached by the link. The card is absent when the year ends short, replaced by a pointer
  to Where to Focus.

## The Plan Accuracy rule

`/reports/budget/{year}/accuracy`, `App\Services\BudgetAccuracyService`. How well past budgets
predicted the years they were written for. Four decisions:

- **Each year is measured over the months it tracked**, against that many twelfths of its budget
  — Where to Focus's proration, applied per year. A year tracked through June is otherwise a
  budget that reads twice too large, and the year in progress needs no special case. The known
  cost is the one Where to Focus already carries: a bill paid a few times a year, in a part
  year, is weighed against a share of budget its calendar does not follow. Seasonality is the
  page that says which lines those are; do not "fix" it here with a seasonal proration, which
  would make this report disagree with Where to Focus about the same line.
- **Two figures, and they must not be merged.** *Off by* is net and cancels; the *typical miss*
  is the sum of every budgeted spending line's distance from its budget, either way, over the
  sum of those budgets, and does not. A year can land on its total with most lines wrong, and
  only the second says so. A single "accuracy score" was the obvious headline and is the thing
  not to build: it has to pick one of the two and hides the other.
- **Unbudgeted spending is not a miss of any size.** It is in the flow totals and the group
  cells (a group is judged whole) and outside the line counts and the typical miss.
- **A record needs two budgeted years**, and "over every year" means every *budgeted* year in
  the window. Those lists point at the Next-Year Planner rather than suggesting a figure — one
  suggestion engine, not two. A transfer carries no color either way: moving more or less to
  savings than planned is a choice, not a miss.

## The Seasonality rule

`/reports/budget/{year}/seasonality`, `App\Services\BudgetSeasonalityService`. Which months each
line lands in. It exists because a budget is one annual amount and every month is measured
against a twelfth of it, so a premium paid twice a year is "over" twice and "under" ten times
with nothing wrong. Three decisions:

- **A month is averaged over the years that tracked that month**, not over every year in the
  window. A year tracked through June says nothing about July and is left out of July's average
  rather than counted as a zero; *within* a tracked month, a line with no entry spent nothing and
  is one. A month no year has tracked is absent from the grid, never drawn as zero.
- **A season is a line measured against itself**: heaviest month ≥ 2× its own average month,
  with at least six covered months and an average worth calling. The shading follows the same
  rule — each row against its own peak — so it shows shape and says nothing about size. Shading
  the whole grid on one scale turns it into a picture of which lines are large.
- **It reads the window's history and the vantage year's budget.** Budget ÷ 12 and "over in N"
  are `{year}`'s, because that is the yardstick the worksheet will tint against this year.

## The Month in Review rule

`/reports/budget/{year}/month?month=`, `App\Services\BudgetMonthReviewService`. One month beside
three yardsticks. Four decisions:

- **Three yardsticks and no grade.** A twelfth of the budget is wrong for anything not monthly;
  the recent average knows the line's level and nothing about the calendar; the same month last
  year knows the calendar and nothing about what changed. Each is one of the others' blind
  spots, so the page shows all three and tints only the difference from budget.
- **The recent average is over tracked months**, the three before this one, skipping untracked
  months and reaching into last year but never further back than twelve months. "Same month last
  year" is blank when that month was never tracked — untracked is not zero.
- **"Unlike recent months" needs two things**: well away from the recent average (25% and $25)
  *and* outside the span of those months. The second half was added after the first alone made
  one July holiday mark August, September and October "unusual" for not containing a holiday.
- The month rides in the query string so the route's one parameter stays the year; the year
  arrows therefore drop it and land on that year's latest tracked month.

## The first-run setup rule

`/budget/setup` (+ `/step`, `/save`), `App\BudgetPlanning\StarterSetup` and
`StarterSetupController`, on the wizard engine. Categories, accounts and a first budget for an
account with **no categories yet**, in one sitting, with one transactional write at Create.
Reached from the Set up categories modal's first option and the `welcome` sign-in prompt, whose
link points here while the account is empty. Six decisions:

- **It is the modal's sample set, asked about rather than installed blind.** Every sample
  category starts ticked and the reader unticks what does not apply. Nothing exists until
  Create, so the category-onboarding rule holds: an account starts with nothing, and installs
  go through `CategorySetInstaller`. The categories are addressed by their position in
  `finuoso.sample_categories`, since there are no rows to point at yet. Building from scratch
  stays the planner's Edit Categories mode, linked from the intro.
- **Refused once any category exists**, at start, every step and Create. From then on the
  planner changes categories and budgets, and a second pass could only duplicate them. Losing
  that race to a second tab is a redirect with a sentence, not an error.
- **A typical month, written as twelve times it.** People think in months when nothing is
  tracked yet; the planner's figure is annual. Blank is $0 and every category gets a row, as a
  blank year writes it. The review shows Budget Remaining per month, tinted on the year.
- **Accounts are optional and off with Accounts.** Up to three rows of name, type and balance
  today; an unnamed row is not created. A card's figure is what is owed, entered positive and
  stored negative-means-owed, as the Accounts page's modal does it. A name the user already has
  (or an earlier row took) is skipped and the review says so, rather than failing at Create:
  intermediate screens are tolerant, and this is the one thing the review can show in advance.
  The Accounts step is out of the sequence while Accounts is off, and Create ignores posted rows.
- **It writes the current year**, which the Manage Budgets rule allows for the reason it gives.
- **The optional tools are offered last, every box unticked** (added 2026-12-07). A new account
  starts with the core only (`docs/module-rules.md`), and nothing told it the tools existed until
  it found Settings → Tools; this step is where it hears. It does not reverse that default: a tool
  is on only because the reader ticked it and pressed Create, a missing box reads as *off* (the
  opposite of a category's default), and the write is `ModuleController`'s own `firstOrCreate`,
  with the guidance snapshot dropped after it. It lists what the instance offers less what the
  account already has on, and is out of the sequence when that leaves nothing. A posted tool the
  step does not offer is dropped silently rather than refused, the tolerant-middle rule. It comes
  after the budget because the money questions are the setup's point and these are extras.

## The budget review walk-through rule

`/reports/budget/{year}/walkthrough?month=&step=`, `App\BudgetPlanning\BudgetWalkthrough` and
`BudgetWalkthroughController`, on the wizard engine (`docs/wizard-rules.md`). One tracked month
read through Month in Review, Where to Focus and the Next-Year Planner, a screen each, then a
wrap-up naming one thing to do about each. Reached from Month in Review's toolbar and the
`month-review` sign-in prompt. Four decisions:

- **It condenses the reports and never computes.** Each screen is the report's own array with
  most of it left out (the first few lines of each list, the headline figure), and each links to
  its report in full. It is an order to read three reports in, not a fourth report, so it is not
  in `BudgetReport` and not in the report selector. The planner screen lists the lines carrying
  `BudgetPlannerReportService::ATTENTION_FLAGS`, the same set the report counts as "worth a
  second look".
- **A GET flow, unlike the other two.** It writes nothing, so its state is the month and the
  step, and each screen is an address the browser's Back also understands. The engine's partials
  work unchanged under GET (the hidden default button first, Back's own `step` last).
- **Its steps are derived.** Where to Focus is a stop only when the year has a budget, since
  without one there is nothing to be over. A year with nothing tracked has no walk-through at all
  and goes to Month in Review, which says what to do. Only the screen on view computes its
  report; the wrap-up computes each stop's once.
- **Its one onward write belongs to another flow.** The wrap-up offers *Plan {year+1} step by
  step* while that year has no budget, which opens the next-year wizard behind its own review.

## The Next-Year Planner rule

`/reports/budget/{year}/planner`, `App\Services\BudgetPlannerReportService`. Read from `{year}`
it plans `{year}+1`, so the report-vantage rule holds here unchanged: selecting 2025 plans 2026
from what 2025 knew. Six decisions:

- **A suggestion is a level, not a forecast.** It is the most recent full picture of the line and
  never extrapolates growth: a line up 12% is *shown* as rising (the Change column) and suggested
  at where it now stands. Compounding a trend into next year's budget is a guess the reader
  should make on purpose. An "apply last year's growth" option was considered and left out for
  that reason.
- **Every suggestion carries the sentence saying which figure it is** — *2026 projected year
  end*, *2025 actual, the latest year tracked*, *2026 was unusually high, so the 2024–2025
  average*, *carried from the 2026 budget*. A bare number in a column headed "Suggested" would be
  the app inventing a figure; the sentence is what makes it the reader's own data.
- **A thin year is skipped.** Under `MIN_MONTHS` (3) tracked months, this year's projection is not
  used as a basis and the latest tracked year stands in.
- **An unusual year gives way to the others' average** — past 1.5× (or under two-thirds of) the
  mean of at least two other years, and at least $100 apart, so a $5 line doubling is not news.
  It is flagged either way; the low side will sometimes be a line genuinely cut, which the reader
  can see and overrule.
- **Columns appear only when they have something in them** — last year and Change need last year
  tracked, Average needs two earlier years, and next year's budget column appears once any
  `{year}+1` budget row exists (a line that budget has not reached reads `$0.00`, not a dash:
  the budget exists and says nothing for it).
- **Read-only.** Nothing here writes a budget. While `{year}+1` has no budget, the toolbar's
  *Plan {year+1} step by step* opens the next-year wizard (below), which is where its
  suggestions can be taken. That wizard is the answer to the old "Use this figure" follow-up,
  including its itemized-line question.
  A questioned line also names what it is made of — its items and its ledger's repeating
  charges — which informs and changes nothing; see the recurring-charge rule.

Flags: a run of two or more years over (or under) budget counted back from the latest, no budget
this year, budgeted but nothing tracked, an unusual year, and **estimated history** — a year used
in the suggestion holds `TrackingSource::Estimate` rows. That last one is the answer to the
long-open "report caveating an estimated year" question, for this report: per line, only where an
estimate actually fed the figure, and not counted among the lines worth a second look. Amounts are
annual with the monthly figure printed under each suggestion; the report takes no display unit.

## The next-year wizard rule

`/budget/manage/plan/{year}`, `BudgetPlanWizardController` over `App\BudgetPlanning\NextYearPlan`,
on the shared wizard engine (`docs/wizard-rules.md`). It plans `{year}` from `{year}−1` one
cash-flow section per screen. Each line shows its budget, its projected or actual year, and the
Next-Year Planner's suggestion with its sentence. The reader keeps the budget, takes the
suggestion or types a figure, and one transaction writes the year. Built 2026-11-29. Six decisions:

- **It creates a year and never rewrites one.** It is Manage Budgets' Add made into a flow (the
  Manage Budgets rule), so a year that already has a budget is refused with a pointer to Reset
  Budget, at the start and again inside the save transaction, since a second tab may have made
  the year meanwhile. Revising an existing year is the planner's job, line by line.
- **It reads the Next-Year Planner and never re-derives it.** Every suggestion and its sentence
  come from `BudgetPlannerReportService::report({year}−1)`, so the wizard and the report cannot
  disagree about what a line's history suggests. Every figure on offer is the user's own budget,
  their own history with its reason, or one they typed (seed-never-invent, `docs/help-rules.md`).
- **Every line starts on its budget, even at $0.** So pressing Next all the way through writes
  exactly what a copy from Manage Budgets would, and nothing the reader did not look at. Starting
  unbudgeted lines on their suggestion was considered and rejected: it breaks that sentence, and
  the planner rule already calls taking a suggestion "a guess the reader should make on purpose".
- **An itemized line is carried with its items and offers no choice** (`PlanChoice::Items`). A
  line with items has a derived amount (the auto-rollup rule), so a typed figure would either be
  undone by the next item edit or have to delete the items to stick. A posted choice on such a
  line is ignored. The planner is where a line built from items is changed.
- **It writes a row for every category**, as a blank year does, with each line's note carried as
  a copy carries it. The year therefore lists the same lines a blank or copied year would, and a
  line with no budget arrives as `$0.00` rather than missing.
- **Three ways in, each offered only where the wizard takes the year.** These are the Add
  modal's fourth option, the planner report's toolbar while `{year}+1` has no budget, and
  `plan-next-year`'s CTA (that rule only speaks while the year has no budget). There is
  deliberately no seasonal *prompt* as well. "Next year has no budget" is a condition that can be
  read back from the data, so it is guidance (`docs/prompt-rules.md`'s test), and a prompt would
  say the same thing twice.

Typing into a line's own-figure box ticks its own-figure radio (`resources/js/budget-plan.js`),
so the number just typed is the one written. Without JavaScript the reader ticks it, and nothing
else changes.

Each section also offers **Use every suggestion** and **Keep every {year}−1 budget**, which tick
that radio on every line that has one and write nothing. They are shortcuts over the defaults
rule rather than an exception to it: the reader still chooses on purpose, once per section
instead of once per line, and can change any line afterwards. A line with no suggestion keeps its
choice, and an itemized line has no radios to tick. The pair renders `hidden` and the script
shows it, so a page without JavaScript never offers a button that does nothing.

## The Category Detail rule

`/reports/budget/{year}/category/{category?}`, `App\Services\BudgetCategoryReportService`. One
line read in full: month by month against its share, its Category by Year history, what it is
made of, and its top payees. It is where a *named* line is read — every other report reads the
whole budget and names lines — so it is the over-budget nudge's destination when the nudge names
one category, and Where to Focus links each of its rows here. Five decisions:

- **The category is a path segment, and a bad one is not a 404.** It names the page, the way
  `{scenario}` and `{comparison}` do on the insurance pages, unlike Month in Review's `?month=`,
  which is a view of a year. It is also the only form a **static copy** of the page can tell apart:
  a static host serves a path whatever query is asked of it. It shipped as `?category=N` for a
  day, and that is still read when the segment is absent, so a bookmark or a nudge URL cached
  before the move still lands. The segment is optional because the report selector links here by
  year alone. An id that is not the reader's own (a deleted line, another account's bookmark)
  lands on the busiest spending line, the Summary's own measure for its first Category by Year
  card (`resolveCategory()`), because a stale link should still open a report. **The category is
  carried across year moves**: `<x-year-nav>`'s `query` prop, which `route()` writes into the
  path, and the year-arrows partial's `$suffix`. Category ids do not change with the year, and
  Month in Review's arrows dropping `?month=` is a ROADMAP gap this report does not repeat.
  **Every picker option carries its own page's address** (`x-category-options`' `optionUrl`), so
  choosing one is a plain navigation, the report selector's shape, and every line's page is
  reachable from a link rather than only from a script.
- **The months are one strip, not a table.** Twelve cells (two rows of six below `md`) each
  carrying only the month's actual in whole dollars, **shaded by weight** — its share of the
  line's heaviest month, the Seasonality shading applied to one row — so the months that carried
  the line stand out. The share (annual ÷ 12) is said **once**, in the sentence above the strip,
  and each month's difference and running total live in its **tip**, shown on hover *or focus*.
  The tip is CSS only (`.category-month-tip`), which is what lets a tap open it on a phone and
  what keeps it in the server render the tests read; its edge cells anchor it to the near side so
  it stays inside the card. A twelve-row table said the same thing at four times the height, and
  the budget ÷ 12 column repeated one figure twelve times. The strip prints its backgrounds
  (`print-color-adjust: exact`), since there the shading is the content.
- **Nothing it shows with another surface is worked out twice.** Which months were over is
  `BudgetVarianceService::cellStates()` — the same judgment that shades the worksheet cell and
  raises `OverBudgetRule` — drawn as a warn/alert **underline** on the cell, a channel apart from
  the weight shading so neither has to share a color with the other. The year end is
  `BudgetProjectionService`'s. The history is built the way `BudgetReportService::multiYear()`
  builds each `categoryChart` entry in the Annual unit and drawn by the same `buildSlots()`;
  `BudgetCategoryReportServiceTest` pins that the two agree.
- **The month arithmetic is the Where to Focus rule's.** A month's share is annual ÷ 12, and the
  budget-to-date is that share times the months carrying tracking **in the line's own cash-flow
  section** (for spending, exactly Focus's count), so a line reads the same on both pages — a
  test pins the overage, months over, *to land* and projection against Focus. A tracked month
  with no entry for this line spent nothing; a month nobody tracked is blank, never `0.00`.
- **Which side is costly is `CashFlow::unfavorableWhenOver()`**, so income and transfers are
  costly when *short*, as on the worksheet — not Month in Review's neutral transfer tone, which
  would leave a page shading a transfer red in a column it calls neither good nor bad. *To land
  on budget* stays a spending idea.
- **Top payees are the worksheet's ledger figure, itemised** (`App\Services\CategoryPayeeSummary`):
  counted exactly as `TransactionSummaryService::totalsForYear()` counts the line — split rows on
  their own category and never under the parent's dormant `category_id`, a transfer's outflow leg
  included, signs flipped by the category's direction so a refund nets against its merchant —
  and grouped by `MerchantNormalizer::key()`, named by the spelling the bank used most. **Omitted,
  not emptied, while Accounts is off** (`Account::visible()`, null rather than `[]`), the Where to
  Focus follow-up's own wording.

*What it is made of* is `App\Services\CategoryMakeup`, extracted from the Next-Year Planner so the
two describe a line the same way, and drawn by one partial (`reports/partials/category-makeup`).
The page takes no display unit, like Focus. Its CSV is the export route with
`?report=category&category=`.

## The report export rule

The report's top-right row carries an **Export** button opening a two-format picker: **PDF**, which
is the browser's own print pipeline, and **CSV**, which is a real download from
`GET /reports/budget/{year}/export` (`reports.budget.export`).

**PDF is print, and there is no server-side renderer anywhere in this app.** That is the rule, and
it rests on one fact about this page: all five charts — both gauges, the monthly over/under,
Totals by Year, Category by Year and the savings-rate trend — are *drawn in the browser*
(`report-charts.js`, wired by `budget-report.js`). The Blade file contains no `<svg>` at all; only
the per-year table and Biggest Movers are server-rendered. So a PDF rendered on the server would
carry five blank boxes, because no pure-PHP renderer runs JavaScript. dompdf and mPDF both install
cleanly here and both fail for that reason; porting all five renderers to PHP SVG to feed them is
the actual cost, and it buys a *worse* result than the browser already has. The headless-browser
answer (Browsershot, or a Gotenberg sidecar) does render them, and is what to revisit **only if the
deploy host is resized**: the hosting operator's runbook sizes production at 2 GB / 1 vCPU with ~900 MB of
headroom and no `mem_limit` on any compose service, so a Chromium render peaking at 200–400 MB RSS
is precisely the largest-resident-process the OOM note there warns about, and it adds ~400 MB to an
image kept per tag for rollback. Meanwhile the browser is already holding the finished page, in
vector, with live text. Printing it is both the cheapest and the highest-fidelity export available.

The print stylesheet is the two `@media print` blocks at the foot of `app.scss` — one shared, one
report-specific — plus `resources/js/report-print.js`. Five things there are load-bearing:

- **`print-color-adjust: exact` on `body`.** Browsers drop background colors from print by
  default, which here is every chart fill, every `.table-secondary` subtotal row and both gauge
  arcs. Without it the page prints as a line drawing and reads as broken. Color is data on these
  grids, so it is opted in.
- **The theme flip is JS, not CSS**, because a media query cannot change an attribute and the dark
  palette hangs off `[data-bs-theme='dark']`. `report-print.js` swaps the attribute on
  `beforeprint` and restores it on `afterprint` — bound to the *events*, so Ctrl-P and File > Print
  get the same treatment as the modal's button. Duplicating the `--viz-*` palette inside a print
  block instead would be a second copy of it to drift. Chart fills are written as `var(--viz-…)`,
  so already-drawn SVG recolors at paint with no redraw.
- **The four SVGs carry a `viewBox`.** They are drawn at the literal pixel width of the screen they
  were measured against, and `.viz-chart svg { max-width: 100% }` was the existing safety net —
  but without a viewBox that cap *clips* rather than scales, since CSS resizes the element box
  while the drawing keeps its coordinates. On screen the viewBox is 1:1 and changes nothing; paper
  is the case that needed it. `insurance-chart.js` had the same latent bug until 2026-12-06 and carries one too.
- **`#yearDetail` is forced open** and `.zoomable-grid` is reset to `zoom: 1`. A document that
  silently omits a section reads as missing data rather than as a respected preference, and a grid
  read at 60% would otherwise print at 60% on paper that has its own scaling.
- **The card selects are stripped of their chrome rather than hidden.** Each is the only thing
  on its card naming what the card shows — which unit the gauge is in, which section is stacked,
  which categories the bars are for — so hiding them prints an unlabelled chart. The Category by
  Year cards' add/remove buttons (`.category-chart-control`) *are* hidden, with the page-level
  controls. Borderless, they
  read as the plain caption they should have been on paper all along. The page-level controls
  (View, the report selector, Export, the year arrows, the collapse toggle) *are* hidden, since
  they caption nothing. Note the caret rule must be written as
  `.year-picker .dropdown-toggle::after` to match the `media-breakpoint-up(md)` rule that turns it
  on: a bare `.dropdown-toggle::after` loses on **specificity**, not order, which looks exactly
  like the rule not working.

**The modal is deliberately not a `data-modal-form`** and must never join `ModalFormTest`'s roster.
That contract posts with `Accept: application/json` and expects a redirect, which `RedirectAsJson`
rewrites to `{redirect: url}`; a file download is neither a redirect nor JSON, and the PDF branch
is not a request at all. `BudgetReportExportTest` pins the absence so the exception reads as
deliberate. Both branches close the modal first — the PDF one because an open backdrop prints as a
gray wash over the page, the CSV one because the download leaves the page in place — and closing
means releasing the scroll lock either way.

**The CSV is blocks, not a grid**, which is why it streams through `CsvWriter::downloadRows()`
rather than `::download()`: the report is six datasets and a single leading header would have
nothing to describe. `BudgetReportCsvService` calls the same two public `BudgetReportService`
methods the controller calls, with the same arguments, so the file cannot drift from the page —
recomputing the scaling rule (full years ÷ 12, YTD ÷ elapsed months, ratios never) in a second
place is how that would happen quietly. Amounts therefore arrive already scaled to the reader's
`report.amount_display`, which is why the file names its unit in row two: the same category
legitimately reads 24000.00 or 2000.00 depending on a preference that appears nowhere else in it.
The page's two exceptions survive — the monthly over/under block is per-month whatever the unit
says, and savings rates are ratios — and both gauges export **every** view they carry rather than
the selected one, for the same reason the cards ship them all (the card-select rule). Blank means
untracked and stays blank, never `0.00`. `Category by Year` is deliberately absent: it is one
category's actuals by year, and the year-by-year block already carries every category × year.

## The category-cards rule

**Category by Year** is 1 + n cards, and each card is 1 + n categories: the page's state is a list
of lists of category ids, so "another chart" and "another category in this chart" are one model at
two depths rather than two features. **Add chart** appends a card, a card's **+** appends a
category to it, and an **×** removes either — a card's own × only while there is more than one
card, a category's only while its card holds more than one. Both kinds of addition open on the
busiest expense category not already on the page (`rankedIds` in the payload, ranked by the same
activity measure that picks the first card's default) rather than on a repeat. Picking a category
a card already shows merges the two rather than drawing one category twice.

**What color means changes with the count, and that is deliberate.** One category keeps the chart
it always was: color is the *year* — past years in the `--viz-past-*` gray ramp, the vantage year
in `s1`, next year's budget in `s2`. Two or more flip it: color is the *category* (`s1`–`s4` in
picker order), each year becomes a slot of side-by-side bars, and each picker grows a swatch in its
series color so the pickers are the legend. Hatching means budget in both modes. A category with no
budget next year gets no mark in that slot rather than a $0 stub claiming one. The alternative —
keeping year colors and telling categories apart by position alone — was the version that could not
be read without the tooltip.

Limits are **6 cards and 4 categories per card**, enforced on restore as well as by the disabled
buttons: past four, a slot of nine year groups is unreadable in a third-width card. The row's
`row-cols-*` is set from the count — one card full width, two from `md`, three from `xl` and never
at `lg`, where `.container-cards` gives a third about 300px. Everything is client-side, because
`categoryChart` already carries every category's figures: no endpoint, no round trip.

**A link may ask for one category**: `/reports/budget/{year}?category=N` — Category Detail's
*Compare on the Summary* — draws the server's first card on it and `mergeRequested()` folds it
into the reader's restored cards: left alone if a card already shows it, otherwise opened as a new
first card, the last card giving way past the limit (the reader asked for this one; the restored
set is only where they were). Then `#category-by-year` is scrolled to *after* the charts are drawn
and under the measured sticky band — a fragment scroll lands before the cards have height, and
`.scroll-anchor`'s fixed margin clears only the navbar. An id the page does not offer is ignored,
the `restoreCards()` rule. The id is read from the server's payload and, failing that, from the
page's own address: a static copy of the Summary was rendered without one and serves itself for
any query, so the browser has to do the asking. Each card's **Details** link opens its first
category on Category Detail (`{data-detail-url}/{id}`), rewritten on every render from
`#categoryCharts`' `data-detail-url`.

The arrangement is remembered in `localStorage` under `finuoso-report-category-cards`, for the
reasons the section select is (the card-select rule above): it records where you were reading, and
category ids cannot be typed by a `ViewPreference` default. `restoreCards()` checks every stored id
against the options the page actually renders, and reads the retired single-category key
`finuoso-report-category` once as a fallback. The server still renders the first card itself, so
the section does not jump when the script takes over; the script clones two `<template>`s
(`reports/partials/category-chart-card` and `-picker`) rather than rebuilding the grouped option
list in JS. `resources/js/budget-report.test.js` covers the manager, and `report-charts.test.js`
covers the slot-based `renderGroupedYearBars()`, which `renderYearBars()` is now the one-series
form of.

## The budget report page itself

`ReportController` — the evaluation surface, read from the selected year's vantage point (see the report-vantage rule, and the **Return to current year** button that rule describes): a **Summary** block (two arc-dial SVG gauges + a Jan–Dec over/under column chart), then a horizontal stacked bar chart of group totals per tracked year — calendar-anchored, one of the two exceptions (legend buttons filter groups in realtime; slots assigned server-side by descending total, 9th+ groups fold into "Other") — where a real group can also be **expanded** into its own categories via a small arrow in its legend row, swapping its one segment for its categories' segments in place. `BudgetReportService::stacked()` sends every group's category breakdown eagerly (no round trip on expand), scaled through the exact same `$scale` closure as the group total, so a group's categories always sum to exactly its own value — expanding therefore never moves the year's axis or its printed total, only the drawn segment list. A group's own categories fold the same way the top-level groups do, past `CATEGORY_MAX_SLOTS` (7: top 6 + the group's own "Other"), and an expanded category segment is tinted off its parent group's own color (`color-mix()` against white) rather than drawing from a second palette, so a reader scans it as "shades of Housing" rather than an unrelated set of colors. The synthetic top-level "Other" bucket (the 9th+ fold above) stays **un-expandable** — it carries no `categories` key and gets no arrow, since it is not a real group and "expanding" it would mean something different (which of the folded groups made it up) than expanding a real group into its categories. An expanded group's categories are appended straight into the legend's own wrapping flow, right after the group, rather than opening a row underneath it — no separate wrapper, no forced line break; a category is just another item the legend wraps like any other. The expand toggle is a left/right chevron (◂/▸), not up/down. Each category is itself click-to-hide, the same button/`.viz-off` mechanism as a group, and hiding one **shrinks its parent group's effective total** — both the axis and the group's own collapsed bar read through it, not just the paint loop, so hiding a category can never leave the drawn total higher than what's actually stacked (the same reasoning that already governs credits and hidden groups). Hiding a group **force-closes** it and drops its arrow entirely — a hidden group draws nothing, so there is nothing left to expand and no open category row is left disagreeing with the chart; showing it again brings the arrow back collapsed, and the reader re-expands it themselves rather than it reopening on its own. Expand and hidden-category state are not persisted, matching the legend's existing hide/show state — all of it resets on reload, since this is chart interaction rather than the view-preference registry's "how a page draws itself" — and a per-year table (one column per tracked year below the selected one, then its Budget + YTD/Actual pair, next-year Budget only when a budget exists after it) **collapsed behind a Show/Hide year-by-year detail toggle** — the chart above is the summary and the table is its hundred-row detail, the debt advisor's payment-detail pattern. Its trigger sits *outside* the Totals by Year card, since inside that card's empty-state branch a user with no tracked years could never open the table; the Show/Hide label is a CSS switch on Bootstrap's own `.collapsed` class (`.collapse-toggle` in `app.scss`) rather than a listener pair holding a second copy of the state, which is why the markup must ship `.collapsed` alongside `aria-expanded="false"`. Both `grid-zoom.js` and `sticky-head.js` measure a `display: none` grid as 0×0 and so correctly hide the zoom control and the cloned header while it is shut, then re-measure off their `ResizeObserver`s when it opens — no change was needed in either, but that is the thing to re-check if the wrapper moves. Then Category by Year — one or more per-category year-bars cards, each comparing one or more categories (see the category-cards rule) — Biggest Movers (the selected year against the one before it) and a savings-rate trend — the other calendar-anchored exception. Category figures pre-scaled by `App\Services\BudgetReportService` to the `report.amount_display` view preference — the **View** menu's radio pair, `data-view-pref-reload`, beside a report selector holding one option so far. The whole summary block is outside it: the monthly over/under chart never rescales, and each gauge takes its unit from a select in its own card header — see the report's card-select rule. Charts render through `resources/js/report-charts.js` primitives wired by `budget-report.js` (`window.initBudgetReport`), sharing `viz.js` helpers and the `.viz-chart` CSS scope with the insurance chart
