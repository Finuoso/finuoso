# Health-insurance planner rules

The load-bearing reasoning behind the health-insurance screens (`/health-insurance/*`,
`App\Services\HealthPlanCostCalculator`, `app/Http/Controllers/Health*`). The tool replaced a
household spreadsheet, and several rules record what that sheet got wrong, because the wrong version
is the simpler-looking one. Read this before changing any `/health-insurance` screen or the
calculator.

## The model

- **Comparison rule**: the container is a **comparison**, one open-enrollment decision ("2027 Open
  Enrollment", `health_comparisons`), holding its plans, the people covered and the care expected.
  People are **per comparison, not per user**: a household changes between enrollments, and last
  year's comparison must still say who it was for. So the year-to-year **copy**
  (`HealthComparisonCopier`) is the ordinary way to start, carrying settings, plans with their
  benefits, people, needs and per-plan prices in one transaction and **remapping member and plan
  ids** (a price override points at both, so a verbatim row copy would point into the old
  comparison). A care need reaches its comparison **through its member** and has no `comparison_id`
  of its own. The word "scenario" is not used: the spreadsheet called its usage levels scenarios and
  life insurance means something else again, so a mix of plans is a **coverage option**.
- **Coverage-option rule**: what the results rank is a **coverage choice**
  (`App\Support\HealthCoverageChoice`), not a plan. Every plan is one (everyone on it, derived and
  **never stored**), and each `health_coverage_options` row is another: a mix such as "Alex on Acme,
  Sam and the kids on Beta", one `health_coverage_assignments` row per person. It is the two-earner
  question.
  - **One comparison, not two linked ones.** **Not:** comparing two comparisons for one plan year,
    where the care is typed twice and drifts, the settings can disagree, and two simulations draw
    different years. Inside one comparison every choice reads the same needs, settings and simulated
    per-person draws.
  - **A mix is the sum of its enrollments** (`HealthEnrollment`: a plan and the people on it), honest
    because separate plans adjudicate separately. `HealthPlanCostCalculator::prepareChoice()` /
    `runChoice()` run each enrollment through the ordinary `prepare()`/`run()` over *its* people at
    *its* headcount, and `HealthPlanEstimate::combine()` adds the parts, keeping them for the breakdown
    card; `net()` is still the sum of `receiptRows()`. The one figure crossing enrollments is the
    shared family HSA limit (the accounts rule). A whole-household choice costs **to the cent** what
    the plan always did, which `HealthCoverageChoiceTest` pins.
  - **Ids stay ints**: a plan's choice takes the plan id and a stored option's its id **negated** (the
    what-if needs' precedent), so the int-keyed grids, curves, simulation and the explainer's `plan`
    parameter carry a mix without a second key type.
  - **One plan per person** per option (unique `(option_id, member_id)`). Dual coverage and
    coordination of benefits are not modelled; their rules live in each plan document and would have
    to be invented.
  - **What makes a mix impossible** is stated once, `HealthCoverageChoice::problems()`, and asked
    twice: `HealthCoverageOptionController` refuses to save one, and the results catch one a later
    edit broke. Someone on no plan (a person added since); an employer plan covering others without its
    **sponsor** (`health_plans.sponsor_member_id`, the person whose employer offers it; null for a plan
    anyone may join); a **healthcare FSA beside the other enrollment's HSA** (a general FSA pays a
    spouse's costs, so it disqualifies the family's HSA whichever plan it is on). A broken option is
    listed, costed and explained with its problem, and **never ranked**:
    `HealthComparisonResult::valid()` is what the verdict, `cheapest()`, the curve, the what-ifs, the
    outlay and the simulation read.
  - Everyone on one plan is refused as an option (it is already the plan). Options appear on the Plans
    tab only with two plans and two people.
- **Tier rule**: a plan charges one premium per **coverage tier** (`App\Enums\HealthCoverageTier`:
  self only, self + spouse, self + children, family), and the tier is **read from who is on the plan,
  never chosen** (the adjudication rule's "coverage tier is a count, not a setting"). A person is an `adult` or a `child`
  (`health_members.role`); the subscriber is the plan's sponsor where it names one, else its first
  adult; every other adult is a spouse.
  - `premium_per_period` is the self-only figure and the three wider tiers are **nullable**, a blank
    reading the next tier up (spouse or children to family, family to `premium_per_period`), so a plan
    with one figure costs the same at every tier. A three-tier employer ("employee + 1") enters the
    same figure under both middle tiers.
  - A **spousal surcharge** (`spousal_surcharge_per_period`) is added whenever the tier covers a second
    adult; it is often what makes "each on their own" win.
  - The fallback is silent and can reorder the comparison (a plan with only its self-only premium
    charges a family that price), so an enrollment of two or more on a plan with no wider tier raises
    the advisory `premium_self_only` warning (`HealthPlanChecks`) rather than refusing: an employer can
    charge one price at every tier, and the plan document is the authority.
  - Not modelled: employer HSA or HRA amounts that differ by tier.
- **Premium-unit rule**: a plan's five premium boxes (four tiers and the surcharge) are in **one unit
  per plan**, `health_plans.premium_period` (`App\Enums\HealthPremiumPeriod`): **per paycheck**,
  multiplied by the comparison's pay frequency, or **per month**, × 12 whatever that frequency is.
  Employers publish both, and dividing a monthly figure into paychecks by hand is where a 26/12 error
  comes from. The unit is **stored beside the figures, never converted on save**: a conversion rounds
  ($500 a month at 26 paychecks is $230.77, back as $6,000.02 a year), shows a figure nobody typed, and
  goes stale when the pay frequency changes. Per paycheck is the default. A spouse's plan paid on
  another schedule is best entered per month, since pay frequency is per comparison.
- **One-price rule**: a care need carries **one billed (allowed) price**, and each plan's benefits
  table turns it into the household's share. **Not:** a price per plan (the spreadsheet's copay in one
  column, full cost in the other), which mixes a plan term into the care estimate, makes every need a
  re-entry per plan, and is how its PPO lab work came to cost $0 beside "deductible then 20%". A plan
  whose network negotiates a different rate gets a `health_need_prices` row; blank means the same
  price. The benefits table is one JSON column keyed by `HealthService` (`HealthBenefits`): a fixed
  set, holding no ids, a missing row reading as the default, preventive **no charge** (an ACA fact)
  and everything else **deductible, then the plan's coinsurance**. Never a dollar default (the
  seed-never-invent rule). A row's blank coinsurance means *the plan's own rate*, so twenty rows
  cannot quietly disagree with the headline after it is edited.

## The arithmetic

- **Adjudication rule**: claims are walked **in calendar order**, not summed annually. Each need's
  yearly count is spread evenly and centered in its slot (`monthOf()`: one visit mid-year, two in
  spring and autumn, twelve monthly), and within a month by person then need. Order is what makes
  "deductible, then copay" honest: the prescription before the deductible is met costs full price,
  the one after a surgery the copay. **Not:** an annual sum, which charged the spreadsheet's HDHP
  prescriptions full price all year. Per claim:
  - `remaining deductible` is `min(person, family)` when **embedded**, the family's alone when
    **aggregate**, the person's alone for a household of one.
  - Under family coverage the person's figure is `deductible_embedded_individual` where the plan
    states one, since an SBC can carry **three** deductibles ("$2,000 individual, $4,000 family with
    an embedded $3,500 individual deductible for family coverage"; an HSA plan's embedded figure must
    reach the *family* HDHP minimum). Blank reads as the self-only figure, through
    `HealthPlan::embeddedDeductible()`, and `hdhp_embedded_low` checks the same figure. Treating the
    self-only deductible as the embedded one undercharged one sick person $1,500 on such a plan.
  - Coinsurance is charged on the bill **after the deductible part** (the sheet subtracted the met
    deductible twice), and everything is capped at the remaining out-of-pocket maximum.
  - Coverage tier is a count, not a setting: **two or more people on the plan** use the family
    figures, counted per enrollment in a mix.
- **Embedded OOP rule**: the remaining out-of-pocket maximum is always `min(person, family)` under
  family coverage, **even when the deductible is aggregate**. The ACA embeds a self-only maximum in
  every family plan, so one person's catastrophic year stops at their own figure; applying the
  aggregate deductible's logic to the maximum overcharges exactly the household the worst case is
  about.
- **Outside-the-plan rule**: dental and vision are `HealthService` cases but **not benefit rows**:
  always paid at billed cost, never toward a deductible or maximum. They exist because an HSA or
  general FSA pays them before tax and they are the *only* thing a limited-purpose FSA may pay;
  without them every limited-purpose FSA would read as pure forfeiture. A medical service a plan marks
  **not covered** is treated the same way.
- **Accounts rule**: applied in order, **HRA** first (employer money, medical cost-sharing only), then
  the **FSA** pool (election + employer money) against what it may pay, then the **HSA**.
  - Unspent FSA money carries up to the plan's allowance and the rest is forfeited **employer money
    first** (an employer's dollar was never the household's to lose); only the household's own
    forfeiture is a cost.
  - The HSA's employer contribution is money in hand. The household's own contribution is **not a
    cost** (it is still theirs) but the tax it saves is counted, capped at the IRS limit **minus the
    employer's share**.
  - Two combinations are refused in validation because no plan document can make them true: HSA money
    on a plan that is not `hsa_eligible`, and a general-purpose FSA beside an HSA. Everything else is
    advisory (`HealthPlanChecks`, per enrollment at its headcount, so a self-only HDHP is checked
    against self-only minimums).
  - **An FSA pays the whole family**, whichever plan they are on, so in a mix `runChoice()` spends one
    enrollment's otherwise-unspent FSA money on what the *other* enrollments' people still owe
    (anything for a healthcare FSA, dental and vision for a limited-purpose one) before carrying over
    or forfeiting (`shareFsas()`). Otherwise a spouse's FSA reads as forfeited while the children's
    bills on the other plan go unpaid. An HSA can pay the family too, but that only moves what is
    carried forward, which is never counted, so it is not redistributed.
  - **Spouses on two plans** keep a self-only HSA limit each only while both are self-only; once
    either enrollment with an HSA is family coverage they share **one family limit**, and `runChoice()`
    re-caps the two HSAs' tax-advantaged total, taking the excess off the later enrollment at the rate
    it saved. The lost saving is its own receipt row ("HSA tax saving past the shared family limit"),
    so the card says why. The catch-up flag is the comparison's, applied once to the shared limit
    (per-adult catch-up is on ROADMAP).
- **HSA rule**: only cash that changes hands in the plan year is counted. An HSA balance left at year
  end is the household's own money, **shown as carried forward and never subtracted**, and its growth
  is **not** counted. **Not:** the spreadsheet's full year's return on the whole contribution,
  overstated (contributions arrive through the year and claims draw it down) and a multi-year effect
  in a one-year comparison. Growth is counted in one place, the outlay chart.
- **Tax rule**: the payroll rate is federal + state + **FICA (7.65%)** when it applies: pre-tax
  premiums, FSA elections and payroll HSA contributions escape FICA as well as income tax. An HSA
  contribution made outside payroll saves income tax only. **Not:** the federal rate alone. FICA is a
  checkbox rather than a computation because the Social Security wage base needs a salary this
  feature does not ask for (ROADMAP).
- **The income tax rates are asked, not assumed.** `federal_rate_pct` and `state_rate_pct` are
  nullable, and null is *unanswered* (`HealthComparison::taxRatesUnanswered()`). A blank new
  comparison asks for both in its create form (a copy carries its source's); until both are set the
  Overview asks again above the results with a button into Settings, the facts line says *tax rates
  not set*, and MCP `health_plan_costs` reports `tax_rates_set: false`. Meanwhile the calculator counts
  an unanswered rate as no saving, which the prompt says. Settings requires both, so a 0% state rate
  is an answer. **Not:** the 0% default this replaced, which was indistinguishable from an answer and
  understated every pre-tax dollar. Comparisons left at 0% and 0% became unanswered. The fields open on
  the rates in the reader's situation, and an answer given here fills a blank there
  (`docs/situation-rules.md`); the comparison still stores its own, for its own plan year.
- **Worst-case rule**: the worst case is a **result column, not a fourth level**. It reads no counts
  for covered care: medical cost-sharing is set to the applicable out-of-pocket maximum. Care outside
  the plan has no maximum, so it is read from the **High** column; without it a limited-purpose FSA
  would show a forfeiture the household would never have. With no dental or vision it is exactly
  premiums + maximum − account benefits.
- **In-network rule**: out-of-network deductible, maximum and coinsurance are **captured** so the
  plan's terms are complete, but the estimate is in-network only. Computing them needs a per-need
  network flag and an estimate of balance billing, which no plan caps (ROADMAP).
- **Bundled-limits rule**: `App\Support\Data\IrsHealthLimits` holds each year's HSA, HDHP and
  health-FSA figures **with the Rev. Proc. they came from**: bundled, dated and cited, never fetched
  (the `MarketAssumptions` footing, firmer because these are published figures). The IRS publishes
  HSA figures in spring and FSA figures in autumn, so the newest year is often half known with a null
  FSA pair; a year not bundled caps nothing and says so. A new year is added in a commit beside its
  citation, and `IrsHealthLimitsTest` holds the table's shape. Checks are advisory because the plan
  document is the authority.

## The results

- **Verdict rule**: `HealthVerdict` says what the grid says, the cheapest choice in each column, and
  **never weighs the three levels against each other**, which would need a probability nobody gave
  it. When the answer changes with the year it names where, and the worst case is stated beside it. A
  tie to the cent names every plan in it. **The simulation is the one exception**: its card may put
  odds on the levels only because the reader gave it the reading (Low, Medium and High as a good,
  typical and bad year) in the card's first sentence. The verdict above it still weighs nothing.
- **Receipt rule**: `HealthPlanEstimate::net()` is the **sum of `receiptRows()`**, not a second
  formula, so the breakdown card and the ranking cannot disagree. The explainer `health.care-cost`
  narrates `$lines`, the calculator's own per-need totals; the net gets no link because its card is
  already its receipt.
- **One-engine rule**: there is **no JavaScript copy of the adjudication**. The care grid's count
  cells autosave through `PUT /health-care-needs/{need}/counts`, which answers with the **whole
  comparison recomputed**, and `health-care.js` only writes those figures into the strip and the
  per-person bars. `health-charts.js` only chooses which server figures to draw: each control (the
  outlay's level and horizon, the what-if level, the bars' level) switches between figures the page
  holds, except the break-even curve's views, fetched from `GET /health-insurance/{c}/curve` once per
  visit each. Counts are whole numbers, so `money-cell.js` has a `decimals` option rather than a
  sibling module.
  - **`estimate()` is `prepare()` then `run()`.** Prepare reads the plan's terms and each need's price
    and cost-sharing into a `HealthPreparedYear` once; run is the arithmetic over the counts (and, for
    the curve's one bill, a price override by need id). A caller that only moves counts (the
    simulation, the care and need curves) prepares once per plan and runs many times. It is a split of
    one engine, not a second: the results table and a thousand simulated years run the same lines.
    Reading attributes was most of the cost (a sample estimate 1.3 ms, its run ~0.2 ms). Claims are
    bucketed by month rather than sorted.

## The tabs and charts

- **Tabs rule**: Overview · Plans · Care estimate are one surface, built on the life-insurance tabs
  rule (`docs/insurance-rules.md`): server-rendered links to real routes declared once in
  `partials/_tabs`, one width for all (`container-fluid container-cards`, pinned by
  `HealthInsurancePageTest`), a switcher that keeps you on your tab, and a manage screen reached from
  the switcher's last item. Plans and Care require a comparison and render **disabled** without one.
  - One departure: the Overview carries a **Settings modal** (`#healthSettingsModal`). Tax rates, pay
    frequency, plan year, catch-up and the HSA's investment mix drive every figure on that tab, and
    kept inline among the results they read as output.
  - Charts sit where their question is asked, not on a fourth tab: break-even, what-if, outlay and
    simulation on the Overview under the table they explain, the per-person bars on the Care estimate
    beside the counts that move them. What-if events are **built** on the Care estimate (they are
    care) and **answered** on the Overview (they ask which plan).
- **Reality-check rule**: the care tab shows what the **tracking worksheet** says was spent on health
  in the two years before the plan year (`HealthTrackedSpendReader`). It **fills nothing in**: a
  worksheet records what was paid under the plan held then, after its deductible and copays, not
  billed costs or visit counts. Categories are chosen **by meaning**: an expense category whose name
  or group normalizes to the healthcare or pharmacy concept (`CategorySynonyms`), with insurance-named
  categories reported apart as premiums. Insurance labels that also name something other than health
  cover (such as Insurance and Property Tax) stay visible but contribute to neither total because their
  health share is unknown. Those words are matched whole on the name as typed. **Not:** on the
  normalized name, where "Health Care Insurance" contains "car".
- **Curve-drivers rule**: the Overview's first chart is each choice's year as **one thing grows**
  (`HealthCostCurveSampler`, `HealthCurveQuery`, value object `HealthCostCurve`). Every point is the
  calculator's own figure for a year built for that point (the one-engine rule applied to a chart).
  **Not:** the spreadsheet's chart alone, one synthetic bill on each plan's **headline terms**, which
  said nothing about copays and let only the amount of care move. Three drivers, each reduced to a
  `HealthCurvePath` (a parameter t, the needs at t, and where t lands on the axis) so all share the
  knees, the bisected crossings and the axis top:
  - **care** (the default): the household's own care walked from none through Low (t = 1), Medium (2)
    and High (3) and on as multiples of High, counts interpolated and **rounded to whole claims**, so
    the lines step as visits do. A copay is charged per visit, and at each knot the counts are the
    level's, so **the three dots sit on the lines**. x is covered care billed at each need's own price;
    dental and vision ride along to High and then hold. One person's care can walk instead, everyone
    else at Medium, and **x is still the household's billed care**, starting at everyone else's Medium
    bills, so the one Medium dot lands where it does on the household's walk
    (`HealthCostCurveSamplerTest` pins it). The browser starts that axis at the curve's first x
    (`xScale`'s `xMin`), not $0. The axis stops where every line has done **nine-tenths** of its
    climbing (`kneeSlack`), not its exact knee: a family maximum is approached forever by the member
    with the least care, and an exact knee drove the axis to the $250K cap. It opens on the bill driver
    when nobody expects covered care.
    **A care line need not reach the table's worst case, and the table is right.** Only entered care is
    walked, and one person's care stops at that person's embedded maximum, while the worst case is the
    family's. So each choice's worst case is a diamond on the right edge (`HealthCostCurve::$worst`, the
    table's own figure), and the caption says why a line stops short when one does. Drawn at full reach
    only. **Not:** walking care for people who have none until the lines get there, which would draw a
    household the reader did not describe.
  - **bill**: one extra bill **on top of a year** (no other care, or the Low, Medium or High year),
    charged as a chosen big-ticket service through that row of each plan's benefits or on headline
    terms (`HealthCareNeed::$onHeadlineTerms`, a plain property so it can never be saved); shared
    evenly by everyone, which runs to the family maximum, or **all on one named person**, where an
    aggregate deductible bites and the embedded OOP cap stops it. With no base, headline terms and
    shared it is the spreadsheet's chart, kept with its dots (which is why one can sit off its line);
    on any other bill view the dots are absent.
  - **need**: one need's count from none to `max(12, 2 × High)`, everything else at Medium ("PPO costs
    least up to 9 sessions, then HDHP from 10 on"). A count axis (`unit`) with its Low, Medium and High
    marked (merged when two share a count), and the crossing drawn between two counts.
  - **The copy.** The sentence above the chart names where the cheapest choice changes, each boundary
    **bisected on the calculator**, not interpolated; a crossing exactly on a sample is merged away,
    and the next region is read just past a boundary. It never says which amount to expect (the
    verdict rule). The **intro** says only what the view *holds fixed* ("Everyone else is held at
    their Medium estimate."), hidden when nothing is, and never describes an axis, since both carry
    titles. The **caption** reads only the marks. Both are the server's, per view, so Blade and JS
    cannot differ. The y axis is **"Your cost for the year"**, never "out of pocket", which would
    leave out premiums. The title is drawn at every width, rotated into the left margin; on a phone
    the type shrinks rather than the plot (`viz-narrow`).
  - **Cost.** The page renders only the default view; the rest come from the throttled curve endpoint
    (`expensive-page`), ~10–150 ms each on the sample comparison.
  - **Reach and scale.** Axis tops can run to six figures, squeezing the first few thousand dollars,
    where an HDHP's lower premium wins, into a sliver. A **reach** slider zooms the money axis from $0
    to a round stop (`HealthCostCurve::reaches()`, 1–2–3–5 per decade from $1,000, ending on the axis
    top), re-fitting the cost axis, and a **scale** choice draws it on log(1 + x/c) with c a hundredth
    of the axis (a plain log cannot reach $0; log(1 + x) in dollars hands the first $1,000 most of the
    width). Both are **drawn in the browser from points already held**, because re-asking the
    throttled endpoint per slider move would trip the limiter and the throttle-strike rule. That is
    honest only because the sampler adds `LOG_SAMPLES` on the same curve; even samples alone cut across
    every deductible's bend. Scale is a view preference (`health.curve_scale`, **log by default**);
    reach is not (it is where the reader was looking, and its stops are each comparison's own). The
    cost axis is never log. A count axis takes neither, and the row hides there.
- **What-if rule**: a what-if (`health_scenarios`, `HealthScenario`) is care that may or may not
  happen (a broken bone, a baby, a surgery), **built by the user** from services, counts and billed
  prices, all on **one person** (per-person deductibles make who matter). The items are JSON (no ids,
  the benefits precedent); the person is a column because the copy and the export remap it.
  - `HealthScenarioTemplates` offers **shapes only, never a price**: what a delivery is billed varies
    several times over by region and network, and an invented figure would read as a fact about the
    reader's plan. Three follow the SBC's own coverage examples.
  - On the Overview, `HealthScenarioRunner` puts each event on top of each level through the
    calculator (the ER visit finds the deductible the year already spent) and prints what it **adds**,
    while "Lowest" marks the choice whose **whole year** with it costs least: a plan can add the least
    for a baby and still cost the most.
  - `HealthScenario::needs()` is the one way an event becomes care (negative ids, the same count at
    every level, no per-plan prices), shared by the table and the simulation. Not modelled: the month
    an event happens, and per-plan negotiated prices on an event.
- **Simulation rule**: the Overview's last card (`HealthYearSimulator`, a **Run** button, the
  `health-simulation` limiter) draws many years and reports each choice's 10th–90th range, middle
  half, median, mean and **share of years it was cheapest**, with a sentence against the next best.
  - **Per-person years**: each person draws one quantile q per trial and every one of their needs
    reads its count there, so a person's bad year is bad across their care while two people are
    independent. **Not:** each need independent (bad years too mild), or one draw for the household
    (it only slides between the three levels).
  - The household's counts are the quantile curve: Low at the 10th, Medium at the 50th, High at the
    90th, straight between and **past both ends on the neighbouring slope**, floored at zero: a modest
    tail, since catastrophe is what the what-ifs and the worst case are for. Fractions round up with
    the probability of their fraction (a need with the same count at every level spends no randomness,
    so adding one does not reshuffle everyone's years). A what-if with a **yearly chance** joins each
    year at that chance; one without stays in the what-if table.
  - The bars are usually **narrower than Low-to-High**, since everyone's good year rarely comes at
    once; the card says so.
  - A button, not part of the page, for the retirement Monte Carlo's reason (a run is `trials ×
    choices` estimates); nothing on the Overview can make it stale, so the button goes once answered.
    **Deterministic**: seeded from a sha256 of everything the run reads, which is also the cache key.
    1,000 trials (`finuoso.health.simulation.trials`) take ~0.7 s for three plans (the one-engine
    rule's prepare-once).
- **Outlay rule**: the Overview's second chart repeats the plan year and lets the HSA grow
  (`HealthOutlay`, pure, derived from the comparison's result). Year *t* costs *t* × the year's net
  **less what the HSA has earned** by then, never less the balance, which the one-year net already
  left out (the HSA rule). The leftover goes in at each year's end and compounds at
  `MarketAssumptions::returnFor()` of the comparison's `hsa_allocation`, the stocks/bonds/cash mix a
  retirement account states (one vocabulary for returns, not a typed rate); blank reads as cash.
  Shown only when a plan carries an HSA. Its copy names two biases rather than modelling them: costs
  are held flat, and money a cheaper plan saves could be invested too.
- **Per-person rule**: the Care estimate's bars split each choice's share of care by person, from the
  estimate's own receipt lines (`HealthPlanEstimate::byMember()`), so the people add up to the strip's
  care figure, before any account pays it and without premiums, which are the household's. Worst case
  has no bars (it reads no counts), and there are none for one person. The bars reuse the budget
  report's `renderStackedYears()` with plans for rows, and repaint from the same counts response as
  the strip (`HealthComparisonResult::toArray()` carries a `people` map per level).
