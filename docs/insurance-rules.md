# Life-insurance planner rules

The reasoning behind the life-insurance screens (`/life-insurance/*`, `InsuranceNeedsProjector`,
`app/Http/Controllers/Insurance*`). Read this before changing anything on those screens. The guided
needs setup is in `docs/help-rules.md`.

## The surface

- **Insurance tabs rule**: the three screens are one continuous surface, so they are **tabs**, not a page
  with two drill-downs. All open with `insurance/partials/_scenario-header.blade.php` (page title,
  scenario switcher, and `_tabs.blade.php`, the one place the tab list is declared, as the settings shell
  does).
  - **Server-rendered links to three real routes**, not Bootstrap's tab plugin: each tab is a full page
    with its own URL, bookmarkable, and a form on one redirects back to itself. `.active` comes from
    `request()->routeIs()`. Switching scenario keeps you on the tab you are reading (the switcher reads
    the current route name).
  - **Width is a property of the surface, not of a tab**: all three carry `container-fluid
    container-cards` or none do, and a fourth tab joins them. The strip is a left-aligned `nav-tabs`, so
    widening only the Needs tab would slide the strip, title and switcher sideways on every tab change.
    The ceiling is the 1400px `.container-cards`, not the grids' 1800px, set by the widest thing the
    surface holds (the Overview's cards and the Plans table); `.insurance-chart` is capped at 1200px for
    the same reason.
  - Needs Analysis is the one route requiring a scenario, so with none it renders **disabled** rather
    than vanishing. No test pins the tab roster here; the retirement and health page tests pin their own.
  - **`_scenario-summary.blade.php`** (the Outlook card and the coverage chart) is included by the
    **Overview alone**, since summarizing is its whole job; the other two are for editing. So there is
    **no** back-link, no `Results ↓` jump and no `#needs`/`#plans` anchors: the tab strip carries both
    trips. Without a fragment, `modal-form.js` takes its bare-`reload()` path and restores the scroll
    position, which on a 40-column grid is landing where you were editing. `#outlook` keeps its id and
    `.scroll-anchor` as a deep-link target.
  - The summary renders inside `@section('content')` and `@stack('scripts')` comes after it, so
    `#coverageChart` exists before `drawChart()` looks; the `@if ($projection)` guard is inside the
    partial, since the Overview is reachable with no scenario.
  - **`Concerns\BuildsInsuranceContext`** assembles all three payloads; `projectionPools()` fetches the
    plan list and the three link-resolution pools once, so the manage screen projects every scenario
    for the same four queries.
  - **The chart gets only `years`/`insurance_needed`/`plans[name,slot,active,coverage]`**, filtered to
    `slot !== null`, never the whole projection (which carries every line item, override source and cell
    note). `.insurance-chart` reserves a `min-height` matching `HEIGHT` in `insurance-chart.js`, so the
    injected SVG does not shove the cards down.
- **Manage Scenarios rule**: creating, renaming and removing a scenario live on
  `/life-insurance/scenarios` (`InsuranceScenarioController@index`) and nowhere else, which keeps the tabs
  about *the* scenario rather than the list.
  - Reached from **Manage Scenarios** at the foot of the switcher (the ledger's Manage Accounts pattern),
    so the switcher renders **even with no scenario** ("No scenarios yet"): it holds the only way to
    create the first.
  - One card per scenario, Edit/Remove in its header, `_scenario-stats.blade.php` in its body: **stats
    only, no charts**, since the point is comparing at a glance. `update()` and `destroy()` redirect to the
    list. `_scenario-stats` is `_outlook-stats` minus the `data-summary` hooks (nothing repaints here) and
    the explainer.
  - It opens with the **same `<x-page-header>` the tabs do**, being part of the same surface. **Not:** a
    page-specific header restating the premise ("one person's death each") every time the list opens;
    that belongs once, in the copy that explains a scenario.

## Who is insured, and what they hold

- **Insured rule**: a scenario is *one person's death*, so `insurance_scenarios.insured_id` and
  `insurance_policies.insured_id` both point at an `insured_people` row, and a scenario counts only the
  policies written on its insured (a policy on somebody else pays out on their death). That is what lets
  one coverage plan hold a whole household's policies.
  - A plan holding nothing for this insured stays in `plans[]` with `covers_insured => false` and `slot
    => null`: **absent from the chart, present in the list**. It still needs a row, because the active
    plan can be exactly such a plan and its `Active` badge needs somewhere to sit; surrendering the slot
    rather than the entry keeps every other plan's color.
  - Both columns are nullable in the DB but required in validation (the migration's note). With no
    insured the scenario shows a prompt instead of coverage; the *need* still computes, being
    insured-agnostic.
  - Both modals share `_insured-picker.blade.php` and `Concerns\ResolvesInsuredPerson`, which matches
    names **case-insensitively** (MySQL's collation does, SQLite's does not, and "Sam"/"sam" as two people
    is how a scenario silently finds no coverage) and normalizes the picker's `__new` sentinel before the
    integer rule sees it.
  - The picker also offers the people Your Situation knows of (you, a partner, each child), until their
    name is on the list. Each is `__new` with a `data-name`: it opens the name box filled in, to be
    changed or kept. **Not:** creating the `insured_people` rows from the situation, which would name
    people the reader never chose to insure, and would store "Partner" as somebody's name.
- **Active policy plan rule**: `insurance_scenarios.policy_plan_id` is the plan the user says they
  actually hold. The projector projects **every** plan (`plans[]`, one coverage/gap series each) so they
  can be compared, but `coverage`, `gap` and the whole `summary` speak for the active one, which keeps
  Outlook and the needs grid's footer describing reality rather than a quote.
  - `summary.active_plan_name` is read off the scenario, not `plans[]`. `active_plan_covers_insured` is
    `$activePlan['covers_insured']`, **not** `$activePlan !== null`, which is true for a plan holding
    nothing and would have Outlook claim coverage over a $0 tile.
  - Set deliberately from the Plans tab's per-plan **Make active** button. **Not:** a picker that
    silently repoints the numbers as you browse.
  - That button is a **plain POST** to `insurance.scenarios.plan`, an action on a scenario in the shape of
    `POST /debt-plans/{plan}/apply`. **Do not restore the `PUT` method spoof**: it produced a 405 that a
    correct page could not reproduce, and removing the hidden field removed the whole class of failure.
  - Plan and policy writes `redirect()->back()`, so an edit returns to the scenario's page.
  - A plan's chart color `slot` (2…8; the need owns 1) is assigned from the user's *full* plan list, so a
    plan keeps its color whichever scenario is on screen; a ninth plan gets no series but keeps its
    numbers.
- **Policy rule**: a policy is `term` (level coverage from start to end year) or `whole_life` (a null
  `end_year`). A term policy's end year may be **blank** too: group life through an employer has no
  natural end, so it counts for every year from its start (`coversYear()` reads null as never
  expiring). **Not:** a required end year, which refused the most common policy people hold; the
  modal's hint asks for the retirement year when the cover stops there, so the coverage cliff still
  shows. A whole-life policy's coverage is the carrier's annually locked-in amount, entered with its
  `coverage_as_of_year` and projected forward by `annual_increase_pct` (`InsurancePolicy::coverageForYear()`).
  A warning badge asks for the current amount when the as-of year is stale.
- **No-coverage baseline rule**: `policy_plan_id = null` is a **choice** ("I hold nothing"), not an
  unanswered question, and it already projects correctly (coverage zero, gap = the whole need).
  - It renders as a real, selectable entry: the first row of the Overview's coverage table and the first
    card on the Plans tab, with the `Active` badge when nothing is active and otherwise a **Make active**
    posting an empty `policy_plan_id`.
  - It is **not** synthesized into `plans[]`: the baseline is the absence of a plan, rendered from the
    projection's top-level figures, so `plans[]` stays real rows and Make-active has no null-id cases.
    `selectPlan()` normalizes `'' → null` explicitly rather than leaning on `ConvertEmptyStringsToNull`.
  - So no user needs a dummy "No Coverage" plan, and `InsurancePolicyPlanController@store` adopts a new
    plan as active only when it is the user's **first** (`scenario_id` rides on `#planForm`; one
    `whereNull()->update()`). Gating on first-plan rather than "the scenario has none" stops adding a
    quote to compare from silently un-parking a scenario from the baseline.

## The coverage-cliff rule

`summary['status']` speaks for the **horizon**, not this year. A twenty-year term against a thirty-year
mortgage is not `covered`. **Not:** status from `$gap[$currentYear]` alone, which reported that case as
Covered on every surface while the fact sat in a phone-hidden table column four cards down.

- `status` has a fourth value, `coverage_runs_out`, and the summary carries `first_gap_year`,
  `last_gap_year`, `peak_gap`/`peak_gap_year` and `end_year` to say what it means.
- **`first_gap_year` and `plans[]`'s `covers_through` are one fact from two sides**, and both are kept:
  `covers_through` goes null when the gap opens *today* (so the coverage table prints "not today"), while
  `first_gap_year` stays meaningful there (it is `current_year`), which a rule and a tile need.
  `summary['covers_through']` has never existed.
- **A cliff after the self-insured year is not a cliff**, by arithmetic: the need is zero from there on,
  so `covers_through` runs to `end_year` however early the cover stops. The two answers can never both be
  live, which is why they share one Outlook slot.
- **The tile falls back, it does not replace.** With no cliff, "when can I stop paying premiums?" is the
  useful question and `self_insured_year` answers it. The tile is gated on `status ===
  'coverage_runs_out'` (the projector's verdict, not a re-derivation); someone already short *today* keeps
  the self-insured tile, since the red gap beside it has said so. The demoted year goes into the sentence
  under the peak line.
- **The shortfall's shape is the advice**: `last_gap_year` because a gap from 2031 through 2035 is a
  five-year rider, not a lifetime of cover; `peak_gap` because today's gap is $0 in every case these keys
  exist for, and the figure a reader shops with is the widest year.
- `_scenario-stats.blade.php` takes the same fall-back, and the dashboard widget's badge has a third
  state beside Gap/Covered. The guidance rules over these figures (`insurance-no-insured`,
  `insurance-coverage-runs-out`, `insurance-underinsured`) are disjoint by construction; see
  `GuidanceRegistry::TYPES`.

## The Needs Analysis tab

`LifeInsuranceController@needs` and `InsuranceLineItemController`: the year-by-year grid and every
line-item edit. Line-item writes redirect back here, never to the Overview.

- **Needs formula**: `InsuranceNeedsProjector` treats every horizon year as a candidate death year:
  `needed[y] = max(0, costsAtDeath[y] + liabilities[y] + Σ ongoing[t]/(1+r)^(t−y) − assets[y] −
  Σ altIncome[t]/(1+r)^(t−y))`, `t = y..end`, beside each year's coverage and gap.
- **Discounting rule**: `r` is the scenario's **return on the payout**
  (`insurance_scenarios.payout_return_pct`, 4% unless the user sets it in the scenario modal). The
  death benefit is paid once, at the death, and earns while the family draws on it, so a dollar
  needed `t − y` years later costs `1/(1+r)^(t−y)` at the death: a recurring row's year `t` counts
  `cost × (1+growth)^t ÷ (1+r)^(t−y)`. **Not:** the plain suffix sum, which asked for $30,000 to
  fund $10,000 a year for three years and so overstated every recurring need by the payout's own
  earnings.
  - **Only the cumulative kinds are discounted, on both sides.** Ongoing costs are what the payout
    funds year after year; alternate income is discounted too, because a survivor's income arriving
    in 2040 is worth less at the death as surely as a 2040 bill costs less, and discounting one side
    alone would shrink the need by the wrong amount. A cost at death (final expenses, a college
    target), a liability (the mortgage payoff) and an asset are each **one amount in the death
    year** and are never discounted.
  - **Today's value leads; the future-dollar total sits beside it.** `insurance_needed` (and the
    summary's `current_need`) is the discounted figure, the only one coverage can be compared with,
    so the gap, the status, the chart and the guidance all read it. `insurance_needed_future` and
    `current_need_future` keep the undiscounted sum, shown under the Outlook's need tile and as the
    grid's *… in future dollars* row, so a reader adding the years up by hand sees where the
    difference went. A row's `cumulative` is the discounted sum, which is what keeps the receipt
    (`InsuranceNeedExplainer`) adding up to the headline.
  - **The growth defaults**: a row added in the needs grid opens at **3%/yr**
    (`InsuranceLineItem::DEFAULT_GROWTH_PCT`), the guided setup's rate for an ordinary cost, and the
    starters keep their own: 3% (living expenses, childcare, final expenses, estate settlement), 5%
    (health insurance) and 2% (a surviving partner's income, survivor benefits). It is the form's
    opening value only: a cleared box still stores 0, which is an answer, and a liability is forced
    to 0 (switching back before saving restores 3%). **Not:** the 0% it opened at before, which
    disagreed with the guided setup and, against the 4% return, discounted a new cost faster than
    any starter row. With the 4% return a 3% row nets to about −1% a year; growth equal to the
    return cancels it exactly.
  - A value resolves **override > series > base × growth**, and its year window applies last. The series
    is a link (a debt's payoff schedule, a ledger balance carried flat, the retirement total or drawdown)
    or, for a standalone liability with `apr_pct`/`monthly_payment`, its own amortization. Growth
    compounds from the previous *resolved* value, so an override re-bases the years after it.
  - **Growing and accumulating are independent**: `isCumulative()` decides whether a kind is suffix-summed
    from the death year, `growth_pct` how its yearly value moves, and every kind but a liability carries a
    growth rate. A cost at death needs both: charged once, in the death year, and still costing more in
    2045 than in 2026. **Not:** hiding the growth field for that kind, which made half the projector
    unreachable from the UI.
- **Link matrix rule**: a link is a *value source with a shape*; a kind is *how a value is counted*. Which
  sources a kind may draw from is declared once, in `InsuranceLineItemLink::kinds()`, and everything reads
  it: the controller's `Rule::enum()->only(forKind($kind))`, the picker's per-option `data-kinds`, and the
  projector's guard. **Not:** an `$isLiability` boolean written twice, which admitted four wrong pairings
  and forbade a right one.

  | Link | Shape | Serves |
  |---|---|---|
  | `debt_account`: per-year payoff balance | balance | Liability |
  | `account`: ledger balance | balance | Liability (owed) **and** Asset (on hand) |
  | `retirement_total`: projected balance | balance | Asset |
  | `retirement_income`: derived drawdown | flow | Alternate income |

  - **A balance can never feed a cumulative kind**: `project()` suffix-sums those, so a balance would be
    counted once per remaining year (a $500k pot linked as alternate income subtracted $10m). It is pinned
    by `InsuranceLineItemLinkTest`, not derived from `isCumulative()`/`isSubtracted()`, because that
    derivation admits `Cost at death → debt_account`; the table is a small hand-written map and the test
    stops it drifting.
  - **`account` is the one two-sided source**, and the *kind* picks the direction
    (`InsuranceLineItem::accountValue()`, called by both the projector and `AccountLinkReleaser`, so a
    frozen figure is the one that was on screen). The picker offers only accounts whose type can sit on
    that side (`AccountType::canBeAsset()`/`canBeOwed()`, `Other` answering yes to both). The link cache
    key carries the **kind** as well as the target, or one account read both ways would answer its own
    other question.
  - **The guided setup counts a linked card once.** `InsuranceNeedsStarter::liabilities()` leaves out a
    ledger that an open debt is linked to, since the debt's own row already holds the balance and follows
    its payoff schedule. A closed debt has no row, so its ledger is offered again. **Not:** both rows
    ticked, which counted the card twice and overstated the need by its whole balance.
  - **Never `Rule::enum()->only([])`** for a kind no source serves: `Rule\Enum::isDesirable()` guards its
    whitelist with `! empty($only)`, so an empty one allows *everything*. `prohibited` is the rule there.
  - A pairing **outside** the matrix reads as a **broken link**: series null, fall back to `base_amount`,
    wear the grid's badge, whose copy names both causes. That is the whole treatment for rows saved before
    the matrix: no data migration, and the row asks to be re-pointed.
- **Retirement is two different answers, never both**: a pot is a *balance the family has at death*
  (`retirement_total`, an Asset) or *income they receive each year* (`retirement_income`, Alternate
  income), legitimate either way and double counting if both, which is why the modal warns rather than
  hiding one.
  - The drawdown is `Σ valueAt(account, monthsToRetirement) × spendableShare × withdrawal_pct` (blank = 4%)
    and **$0 until the retirement year**, which makes it a flow a cumulative kind can honestly sum.
  - **Both count a pre-tax account after the retirement tax** (`RetirementAccount::spendableShare()`, the
    factor `ProjectionState` applies at the merge), so the grid's asset in the retirement year is the
    retirement page's pot. **Not:** `valueAt()` gross, which is what both links read until the retirement
    tax landed. The need then came out short by the tax on every pre-tax dollar, with nothing on either
    page to show it. `LifeInsurancePageTest` compares the two pages.
  - Both need a `RetirementPlan` for the retirement year: `retirement_income` reads as broken without one,
    while `retirement_total` keeps its older uncapped behavior and taxes at the rate a new plan starts at
    (`RetirementPlan`'s default, 15%), so the figure does not jump the day the plan is created.
  - `RetirementProjector::monthsToRetirement()`/`retirementYear()` are shared so the two projectors cannot
    derive different dates for one event. `valueAt($account, $months, $contributingMonths)` stops
    contributions at retirement and keeps compounding (no 401(k) contributions at 95); `futureValue()`
    delegates to it, so the retirement page's numbers are untouched.
  - Withdrawals are **not** netted off the balance: that counts the same money in both directions, the
    double count the copy warns about.
- **Year-window rule**: `start_year`/`end_year` confine a row to a range (tuition for four years, childcare
  until a child leaves home, a survivor benefit from 67).
  - Applied **last**, after override/series/growth, so growth runs from today and a cost charged in 2042
    arrives inflated.
  - It **beats an override**: outside its window the row does not exist, so the grid draws no editor or
    note button there, and an em dash rather than `$0.00` ("counted, and zero").
  - A link that `ownsTiming()` (the drawdown) **ignores** the window rather than intersecting with it, so
    one question keeps one answer; the controller clears the columns on the way in, and the projector
    ignores them for older rows.
- **Row-order rule**: a row's place is set by **dragging its handle**, within its kind's section, never
  typed (every other ordered list in the app is dragged, and a number cannot say "above that row").
  - `sort_order` is a position **within a kind**, because the projector sorts by kind first. The grid
    renders one `<tbody data-kind>` per section, each its own Sortable, so a drag cannot leave its section.
  - `PUT /insurance-scenarios/{scenario}/line-items/order` takes `{kind, ids}` and refuses anything but
    exactly that section's rows (`SavesListOrder`, the list order rule in `docs/frontend-rules.md`).
  - Both writers append (`InsuranceScenario::nextLineItemPosition()`); an edit leaves the position alone,
    and one that **changes the kind** moves the row to the end of its new section. So
    `InsuranceLineItemInput::normalize()` sets no `sort_order` default, which would send every edited row
    to the top.
  - On touch the drag waits for a 200ms press, since a swipe starting on a handle is usually the reader
    scrolling the grid sideways.
- **The line-item modal.** `syncItemFields()` reshapes it per kind.
  - A linked row's amount is a **readonly** readout of the linked record's first-year value
    (`data-linked-value`), readonly not disabled, because `base_amount` is required and is the fallback if
    the link breaks.
  - **A liability is the only growthless kind** (a balance plus payoff terms or a link, so its series is
    amortization). Every other kind shows Growth %/yr *unless the row is linked*, since a link owns its
    series and `growth_pct` is ignored; hiding the field says so. `growth_pct` is `nullable` + `??= 0`:
    blank means no growth, and the NOT NULL column never sees a null.
  - Link options filter themselves by each `<option>`'s `data-kinds`, so a new source is an enum change
    and nothing in the script. An `<optgroup>` emptied hides too, a selection that no longer serves the
    kind is reset, and options are hidden **and** disabled (a hidden one is still keyboard-selectable in
    some browsers).
  - The help under **Kind** comes from `InsuranceLineItemKind::description()` plus `effect()`, carried as
    `data-description`/`data-effect` on each option (the dashboard add-widget picker's shape). `effect()`
    is **derived from `isCumulative()`/`isSubtracted()`**, so the copy cannot claim what the projector does
    not do; `InsuranceLineItemKindTest` pins it. The kind a new item opens on is `$defaultItemKind`, read
    by both the server-rendered help and the script.
- **The grid** takes the sticky-header treatment (forty year columns scrolled past the heading row are
  forty unlabelled figures), and cell and line-item notes open a popover before their editor (the note
  popover rule in `docs/frontend-rules.md`).
- **Projected-year rule**: a year the user has not overridden renders the projector's figure as the
  input's `placeholder` over an empty `value`, classed `projected`; an overridden one puts it in `value`,
  classed `override` (bold and a `--bs-primary` left rail).
  - The placeholder is **upright and near-solid** (`--bs-body-color`, not Bootstrap's placeholder grey),
    because it *is* the value in force: every total, suffix sum and chart is computed from it. There is
    nothing to accept; the only way to change it is to type over it. It must never look like the
    worksheet's not-counted ghost (the provisional-figure rule in `docs/tracking-worksheet-rules.md`).
  - The class is deliberately neither `computed` (already a `sources[$year]` value naming only the
    base × growth case) nor `derived` (the modal's readonly linked field). `linked` and `computed` look
    the same in the grid on purpose: the row's 🔗 badge says where a series comes from.
  - `LifeInsurancePageTest` pins this side and `TrackingGhostTest` the other.
