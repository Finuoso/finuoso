# Life-insurance planner rules

The load-bearing reasoning behind the life-insurance screens (`/life-insurance/*`,
`InsuranceNeedsProjector`, `app/Http/Controllers/Insurance*`). Moved out of `docs/architecture.md` verbatim.
Read this before changing anything on those screens.

- **Insurance tabs rule**: the three life-insurance screens are one continuous surface, so they are
  **tabs**, not a page with two drill-downs hanging off it. All of them open with
  `insurance/partials/_scenario-header.blade.php` — page title, scenario switcher, and
  `_tabs.blade.php`, the one place the tab list is declared (the settings shell does the same).
  They are server-rendered links to three real routes, not Bootstrap's tab plugin: each tab is a
  full page with its own URL, which is what makes them bookmarkable and lets a form on one
  redirect back to itself. `.active` comes from `request()->routeIs()`. **Width is a property of the
  surface, not of a tab**: all three carry `@section('main-class', 'container-fluid container-cards')`
  or none do, and a fourth tab joins them. The strip is a left-aligned `<ul class="nav nav-tabs">`,
  so widening only the Needs tab — the one that actually wants the room for its forty year columns —
  would slide the strip, the page title and the scenario switcher sideways on every tab change. That
  is why the ceiling is the 1400px `.container-cards` rather than the grids' 1800px: it is set by
  the widest thing the *surface* holds, and the Overview's cards and the Plans tab's table are what
  it has to suit. `.insurance-chart` is capped at 1200px for the same reason.
  Nothing carries the roster here since `GridLayoutTest` was removed (2026-08-31); the retirement
  and health-insurance page tests each pin their own tabs. Needs Analysis is the one
  route requiring a scenario, so with none it renders **disabled** rather than vanishing.
  `_scenario-summary.blade.php` — the Outlook card and the coverage chart — is included by the
  **Overview alone**, straight under the header, because summarizing is that tab's whole job; the
  other two are for editing and you flip back to see what an edit did. There is therefore **no**
  `← Overview` back-link, no `Results ↓` jump, and no `#needs`/`#plans` anchors: the tab strip
  carries both trips, and a card that is the top of its own tab has nothing to scroll past.
  Dropping the fragment also improves saves — `modal-form.js` takes its bare-`reload()` path, which
  restores the scroll position instead of jumping to the card header, which on a 40-column grid is
  the difference between landing where you were editing and landing at the start of the row.
  `#outlook` keeps its id and `.scroll-anchor` as a deep-link target. The summary renders inside
  `@section('content')` and the layout emits `@stack('scripts')` after that, so `#coverageChart` is
  always in the DOM before `drawChart()` looks for it; the `@if ($projection)` guard lives inside
  the summary partial, since the Overview is reachable with no scenario at all.
  `Concerns\BuildsInsuranceContext` is the one place all three assemble that payload, and
  `projectionPools()` within it fetches the plan list and the three link-resolution pools once so
  the manage screen can project every scenario for the same four queries. Switching scenario keeps
  you on the tab you are reading — the switcher reads the current route name rather than taking one
  from each caller. The chart is handed only
  `years`/`insurance_needed`/`plans[name,slot,active,coverage]`, filtered to `slot !== null`, never
  the whole projection, which carries every line item, override source and cell note.
  `.insurance-chart` reserves `min-height` matching `HEIGHT` in `insurance-chart.js`, so the
  injected SVG does not shove the cards below it down.
- **Coverage-cliff rule**: `summary['status']` used to be computed from `$gap[$currentYear]` alone,
  which made it a statement about *this year* wearing the clothes of a statement about the horizon.
  A twenty-year term against a thirty-year mortgage reported as `covered` on every surface the app
  has — the Outlook card's green "Covered", the manage screen, the dashboard widget's badge — while
  the one place the fact was visible, the coverage table's "through 2031" column, is a
  `d-none d-sm-table-cell` cell four cards down the Overview. `status` therefore has a fourth
  value, `coverage_runs_out`, and the summary carries `first_gap_year`, `last_gap_year`,
  `peak_gap`/`peak_gap_year` and `end_year` to say what it means. Four things are load-bearing.
  **`first_gap_year` and `plans[]`'s `covers_through` are one fact stated from two sides**, and
  both are kept: `covers_through` goes null the moment the gap opens *today*, which is what lets
  the coverage table print "not today" rather than a year, while `first_gap_year` stays meaningful
  there (it is simply `current_year`) — which is what a rule and a tile need. `summary['covers_through']`
  has never existed. **A cliff after the self-insured year is not a cliff**, and that is arithmetic
  rather than a special case: the need is zero from there on, so the gap is too, and `covers_through`
  runs to `end_year` however early the cover stops. That is what makes the Outlook tile's fall-back
  safe — the two answers can never both be live, so they share a slot instead of competing for one.
  **The tile falls back, it does not replace.** With no cliff, "when can I stop paying premiums?" is
  the useful question and `self_insured_year` is its answer — a term that does not need renewing is
  a real decision, and a scenario whose need falls to zero at retirement gets it right. So the tile
  is gated on `status === 'coverage_runs_out'` (the projector's own verdict, not a re-derivation of
  it), and someone already short *today* keeps the self-insured tile, since the red gap beside it has
  already said they are underinsured and what they still need is when it stops. The demoted year goes
  into the sentence under the peak line, so nothing on the card is lost. And **the shortfall's shape
  is the advice**: `last_gap_year` earns its place because a gap from 2031 through 2035 is a
  five-year rider rather than a lifetime of cover, and `peak_gap` earns its place because today's gap
  is $0 in every case these keys exist for — the figure a reader shops with is the widest year, not
  the current one. `_scenario-stats.blade.php` takes the same fall-back (leaving it behind would make
  the manage screen the one screen still saying "Covered"), and the dashboard widget's badge gains a
  third state beside Gap/Covered. The three guidance rules over the same figures are
  `insurance-no-insured`, `insurance-coverage-runs-out` and `insurance-underinsured`; they are
  disjoint by construction — see `GuidanceRegistry::TYPES`.
- **Manage Scenarios rule**: creating, renaming and removing a scenario live on
  `/life-insurance/scenarios` (`InsuranceScenarioController@index`, `insurance/scenarios.blade.php`)
  and nowhere else — that is what keeps the three tabs about *the* scenario rather than about the
  list of them. Reached from a divider + **Manage Scenarios** at the foot of the scenario switcher,
  the ledger's Manage Accounts pattern; the switcher therefore renders **even with no scenario**
  ("No scenarios yet"), because it holds the only way to create the first one. One card per
  scenario, Edit/Remove in its header, `_scenario-stats.blade.php` in its body — **stats only, no
  charts**: the point is comparing scenarios at a glance, and a chart each is both slow and more
  page than that needs. `update()` and `destroy()` therefore redirect to the list, not into a
  scenario. `_scenario-stats` is `_outlook-stats` minus the `data-summary` hooks (nothing repaints
  here) and minus the explainer, which speaks about one scenario and links to its tabs.
  It opens with the **same `<x-page-header>` the three tabs do** — "Life Insurance Planner" and its
  lead — because it is part of the same surface: reached from the switcher, every card linking back
  into a tab. A page-specific header here restated the premise ("one person's death each") in the
  bluntest available terms every time the list was opened, which is a thing to say once, in the
  copy that explains a scenario, not on the screen a user passes through to switch between them.
- **Insured rule**: a scenario is *one person's death*, so `insurance_scenarios.insured_id` and
  `insurance_policies.insured_id` both point at an `insured_people` row and a scenario counts only
  the policies written on its insured — a policy on somebody else pays out on their death, not
  this one. That link is what lets one coverage plan hold a whole household's policies. A plan
  holding nothing for this insured is kept in `plans[]` with `covers_insured => false` and
  `slot => null`: **absent from the chart, present in the list**. It draws no line and takes no
  legend entry, but it still gets a row — because the scenario's *active* plan can be exactly such a
  plan, and its `Active` badge needs somewhere to sit. Surrendering the slot rather than the entry
  is what keeps every other plan's color where it was. Both columns are
  nullable in the DB but required in validation — see the migration's note. A scenario with no
  insured shows a prompt instead of coverage; the *need* still computes, because it is
  insured-agnostic. Both modals share `_insured-picker.blade.php` and
  `Concerns\ResolvesInsuredPerson`, which matches names case-insensitively (MySQL's collation
  already does, SQLite's does not, and "Bryan"/"bryan" as two people is how a scenario silently
  finds no coverage) and normalizes the picker's `__new` sentinel before the integer rule sees it.
- **Active policy plan rule**: `insurance_scenarios.policy_plan_id` is the scenario's *active*
  plan — the one the user says they actually hold. The projector projects **every** plan the user
  owns (`plans[]`, one coverage/gap series each) so they can be compared, but `coverage`, `gap` and
  the whole `summary` speak for the active one, which is what keeps Outlook and the needs grid's
  footer describing reality rather than a quote. `summary.active_plan_name` is read off the
  scenario rather than off `plans[]`, which stays defensive for callers projecting against a
  partial plan list. `active_plan_covers_insured` is `$activePlan['covers_insured']`, **not**
  `$activePlan !== null` — since a policy-less plan stopped being dropped, the latter would be true
  for a plan holding nothing and Outlook would claim coverage over a $0 tile. Set deliberately from
  the plans tab's per-plan **Make active** button, never from a
  picker that silently repoints the numbers as you browse — that was the old dropdown and it is not
  coming back. That button posts to `insurance.scenarios.plan` as a **plain POST**, and the verb is
  load-bearing rather than incidental: it was a spoofed `PUT`, and a 405 was reported from a page
  whose markup is provably correct on every render and could not be reproduced in a driven browser.
  A method spoof is one hidden field standing between the click and the route; nothing about
  "put this plan in force" needs `PUT` — it is an action on a scenario, the shape
  `POST /debt-plans/{plan}/apply` already takes — so removing the spoof removed the whole class of
  failure rather than one instance of it. Do not restore the spoof to make the route look tidier. Plan/policy writes `redirect()->back()` so an edit made from a scenario's page
  returns to it. A plan's chart color slot (`slot`, 2…8, need owns 1) is assigned by the projector
  from the user's *full* plan list, so a plan keeps its color whichever scenario is on screen; a
  ninth plan gets no series but keeps its numbers.
- **Policy rule**: a policy is `term` (level coverage from start to end year) or `whole_life` (a
  null `end_year`, never expires). A whole-life policy's coverage is the carrier's annually
  locked-in amount, entered with its `coverage_as_of_year` and projected forward by
  `annual_increase_pct` (`InsurancePolicy::coverageForYear()`). A warning badge nudges re-entering
  the current amount when the as-of year is stale.
- **No-coverage baseline rule**: `policy_plan_id = null` is a **choice** — "I hold nothing" — not
  an unanswered question, and it already projects correctly (coverage all-zero, gap = the whole
  need). It renders as a real, selectable entry: the first row of the Overview's coverage table and
  the first card on the Coverage Plans tab, carrying the `Active` badge when nothing is active and a
  **Make active** button posting an empty `policy_plan_id` otherwise. It is deliberately **not**
  synthesized into `plans[]` — the baseline is the absence of a plan, so it is rendered from the
  projection's top-level figures, which keeps `plans[]` a list of real rows and the Make-active form
  free of null-id special cases. `selectPlan()` normalizes `'' → null` explicitly rather than
  leaning on `ConvertEmptyStringsToNull`, since this is now a user action. Two consequences:
  a user never needs a dummy plan named "No Coverage", and `InsurancePolicyPlanController@store`
  adopts a newly created plan as active only when it is the user's **first** (`scenario_id` rides in
  as a hidden field on `#planForm`; the write is one `whereNull()->update()`, a no-op otherwise).
  Gating on first-plan rather than on "the scenario has none" is what stops adding a quote to
  compare from silently un-parking a scenario from the baseline.

## The Needs Analysis tab itself

- **Needs formula**: `InsuranceNeedsProjector` treats every horizon year as a candidate death year,
  `needed[y] = max(0, costsAtDeath[y] + liabilities[y] + Σ ongoing[y..end] − assets[y] −
  Σ altIncome[y..end])`, beside each year's policy coverage and gap. A line item's value resolves
  override > series > base × growth, and its year window applies last, beating even an override.
  The series is a link (a debt's payoff schedule, a ledger account's balance carried flat, the
  retirement total or drawdown) or, for a standalone liability with `apr_pct`/`monthly_payment`, the
  item's own amortization. Growth compounds from the previous *resolved* value, so an override
  re-bases the years after it. **Growing and accumulating are independent**: `isCumulative()`
  decides whether a kind is suffix-summed from the death year, `growth_pct` how its yearly value
  moves, and every kind except a liability carries a growth rate. A cost at death needs both: it is
  charged once, in whichever year the death falls, and it still costs more in 2045 than in 2026.
  **Not:** hiding the growth field for that kind. The needs modal once did, which made the second
  half unreachable from the UI while the projector always honoured it.

- **Link matrix rule**: a link is a *value source with a shape*; a kind is *how a value is counted*.
  Which sources a kind may draw from is declared once, in `InsuranceLineItemLink::kinds()`, and
  everything else reads it: the controller's `Rule::enum()->only(forKind($kind))`, the picker's
  per-option `data-kinds`, and the projector's own guard. It replaced a single `$isLiability`
  boolean written twice — in `validated()` and again in `syncItemFields()` — which was too coarse
  and admitted four wrong pairings while forbidding a right one.

  | Link | Shape | Serves |
  |---|---|---|
  | `debt_account` — per-year payoff balance | balance | Liability |
  | `account` — ledger balance | balance | Liability (owed) **and** Asset (on hand) |
  | `retirement_total` — projected balance | balance | Asset |
  | `retirement_income` — derived drawdown | flow | Alternate income |

  The invariant underneath is that **a balance can never feed a cumulative kind**: `project()`
  suffix-sums those, so a balance would be counted once per remaining horizon year. That is not a
  hypothetical — an alternate income linked to `retirement_total` was reachable from the UI, and a
  $500k pot subtracted $10m from a twenty-year need. It is pinned by `InsuranceLineItemLinkTest`
  rather than folded into a derivation over `isCumulative()`/`isSubtracted()`, because that
  derivation admits `Cost at death → debt_account`; the table is genuinely a small hand-written map
  and the test is what stops it drifting from the rule it was written for.

  `account` is the one **two-sided** source, and the *kind* picks the direction —
  `InsuranceLineItem::accountValue()`, which both the projector and `AccountLinkReleaser` call so a
  frozen figure is by construction the one that was on screen. The picker offers only accounts whose
  type can sit on that side (`AccountType::canBeAsset()`/`canBeOwed()`, with `Other` answering yes to
  both, since a HELOC and a brokerage account are typed the same). Two consequences: the link cache
  key carries the **kind** as well as the target, or one account read both ways in one projection
  would answer its own other question; and `Rule::enum()->only([])` must never be used for a kind no
  source serves — `Rule\Enum::isDesirable()` guards its whitelist with `! empty($only)`, so an empty
  one allows *everything*. `prohibited` is the rule for that case.

  A pairing **outside** the matrix reads as a **broken link**: series null, fall back to
  `base_amount`, wear the badge the grid already draws. That is the whole treatment for rows saved
  before the matrix existed — no data migration rewrites anything, the wrong arithmetic stops on
  deploy, and the row asks to be re-pointed. The badge's copy names both causes, since they are
  indistinguishable to the reader and fall back identically.
- **Retirement is two different answers, never both**: a retirement pot is a *balance the family has
  at death* (`retirement_total`, an Asset) or *income they receive each year* (`retirement_income`,
  an Alternate income) — legitimate either way, double counting if both, which is why the modal warns
  rather than hiding one. The drawdown resolves to `Σ valueAt(account, monthsToRetirement)
  × withdrawal_pct` (blank = 4%), and is **$0 until the retirement year**, which is what makes it a
  flow a cumulative kind can honestly sum: a death before retirement funds only the years that
  actually pay. Both need a `RetirementPlan` — it is where the retirement year comes from — and
  `retirement_income` reads as broken without one rather than silently paying from year one;
  `retirement_total` keeps its older uncapped behavior there, having worked without a plan before.
  `RetirementProjector::monthsToRetirement()`/`retirementYear()` were extracted so the two projectors
  cannot derive different dates for one event. `valueAt($account, $months, $contributingMonths)` is
  the other half: contributions stop at retirement and the balance keeps compounding, because the old
  `futureValue()` per horizon year had the user paying into a 401(k) at 95. `futureValue()` now
  delegates to it, so the retirement page's own numbers are untouched. Withdrawals are deliberately
  **not** netted off the balance — that would count the same money in both directions, which is the
  double-count the copy warns about, expressed as arithmetic.
- **Year-window rule**: `start_year`/`end_year` confine a row to a range of years, which is what makes
  a cost that begins or ends partway through the horizon expressible at all — tuition for four years,
  childcare until a child leaves home, a survivor benefit that starts at 67. Three things are
  load-bearing. It is applied **last**, after the override/series/growth chain, so growth still runs
  from today and a cost charged in 2042 arrives inflated rather than starting fresh at `start_year`.
  It **beats an override**: outside its window the row does not exist, so a stale override must not
  resurrect it — which is why the grid draws no editor and no note button there, an em dash rather
  than `$0.00`, which would read as "counted, and zero". And a link that `ownsTiming()` — the drawdown
  — **ignores** the window rather than intersecting with it, so one question keeps one answer; the
  controller clears the columns on the way in, so the stored row says what it means, and the
  projector ignores them anyway for a row that predates that.
- **Row-order rule**: a row's place is set by **dragging its handle**, within its own kind's section,
  and never typed. The modal used to carry a "Sort order" number box, the only one in the app; every
  other ordered list (the planner's categories, payee rules, dashboard widgets) is dragged, and a
  number cannot say "above that row" without the reader working out what that row's number is.
  `sort_order` means a position **within a kind** because the projector sorts by kind first, so the
  grid renders one `<tbody data-kind>` per section and gives each its own Sortable — which is what
  stops a drag leaving its section, rather than a check after the drop. `PUT
  /insurance-scenarios/{scenario}/line-items/order` takes `{kind, ids}` and refuses anything but
  exactly that section's rows, the `category-rules.order` shape. Both writers append: a new row,
  from the modal or the guided setup, goes to the end of its section
  (`InsuranceScenario::nextLineItemPosition()`), an edit leaves the position alone, and an edit
  that **changes the kind** moves the row to the end of its new section, since its old position
  belonged to another. That is also why `InsuranceLineItemInput::normalize()` sets no
  `sort_order` default — with the field gone from the form, a default would put every edited row
  back at the top. On a touch screen the drag waits for a 200ms press, because a swipe that starts
  on a handle is far more often the reader scrolling the grid sideways.

`LifeInsuranceController@needs`, `InsuranceLineItemController` — the year-by-year grid and every line-item edit; line-item writes redirect back here, never to the Overview. A linked row's amount field is a readonly readout of the linked record's first-year value (`data-linked-value`) — readonly not disabled, because `base_amount` is required and is the fallback if the link breaks. `syncItemFields()` reshapes the modal per kind, and **a liability is the only growthless kind**: it is a balance today plus payoff terms (or a link), so its series comes from amortization rather than a rate. Every other kind, costs at death included, shows Growth %/yr — *unless the row is linked*, since a link owns its series and `growth_pct` has always been ignored for one. Hiding the field there says so, rather than leaving a box that takes a number and quietly discards it. The link options filter themselves from each `<option>`'s `data-kinds` (see the link matrix rule), so a fifth source is an enum change and nothing in this script; an `<optgroup>` whose every option went away hides too, and a selection that no longer serves the chosen kind is reset. Options are hidden **and** disabled, since a hidden one is still keyboard-selectable in some browsers. It also swaps the help text under the **Kind** picker to describe the selected kind, from `InsuranceLineItemKind::description()` (what belongs in it) plus `effect()` (how it is counted) — carried to the browser as `data-description`/`data-effect` on each `<option>`, the dashboard add-widget picker's shape, so no Blade or JS holds a copy. `effect()` is **derived from `isCumulative()`/`isSubtracted()`** rather than written per case, which is what stops the copy claiming something the projector does not do; `InsuranceLineItemKindTest` pins that agreement. The kind a new item opens on is declared once, as `$defaultItemKind`, and both the server-rendered help text and the script's selection read it. The flexible fields carry the `(optional)` marker, and `growth_pct` was relaxed to `nullable` + `??= 0` to earn its own — blank means no growth, which is what 0 stores, so the NOT NULL column never sees a null. The grid takes the sticky-header treatment — forty year columns mean a row scrolled past the heading row is forty unlabelled figures. A cell note and a line-item note both open a popover before their editor — see the note popover rule. See the tabs rule

**Projected-year rule.** A year the user has not overridden renders as the projector's figure in the input's `placeholder` over an empty `value`, classed `projected`; an overridden one puts the figure in `value` and is classed `override` (bold + a `--bs-primary` left rail). The placeholder is drawn **upright and near-solid**, in `--bs-body-color` rather than Bootstrap's `--bs-secondary-color` placeholder default, because it *is* the value in force — every total, suffix sum and chart on the page is computed from it. It is not a suggestion and there is nothing to accept; the only way to change it is to type over it. That matters because the **tracking worksheet draws the identical shape to mean the opposite**: a ledger ghost there is an offer standing *outside* the sheet, counted by nothing until its accept ✓ writes a real cell. The two literally shared the `has-ghost` class and its one faint-italic stylesheet rule, so the needs grid's authoritative figures wore the worksheet's "not counted yet" costume — hence two classes now, and italic reserved app-wide for the not-counted case (the provisional-figure rule in `docs/tracking-worksheet-rules.md`). The class name is deliberately neither `computed` nor `derived`: `computed` is already a `sources[$year]` value naming only the base×growth case when the class also covers `linked`, and `.derived` is taken by the modal's readonly linked base-amount field. `linked` and `computed` are otherwise indistinguishable in the grid on purpose — the row's 🔗 badge says where a series comes from, and a cell has no room to repeat it. `LifeInsurancePageTest` pins the split from this side and `TrackingGhostTest` from the other
