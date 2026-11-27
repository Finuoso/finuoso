# Health-insurance planner rules

The load-bearing reasoning behind the health-insurance screens (`/health-insurance/*`,
`App\Services\HealthPlanCostCalculator`, `app/Http/Controllers/Health*`). Shipped 2026-10-10,
replacing the household spreadsheet `HIC2023.xlsx`; its charts followed on 2026-10-13 (the
curve-drivers, outlay and per-person rules at the end), and on 2026-10-14 the curve learned to grow
more than one bill, beside what-if events and a simulation (the what-if and simulation rules).
Several rules below record what that sheet got wrong, because the wrong version is the
simpler-looking one.

Read this before changing any `/health-insurance` screen or the calculator. Coverage options —
mixes of plans across the household — and premium tiers followed on 2026-10-19 (the
coverage-option and tier rules).

- **Comparison rule**: the container is a **comparison** — one open-enrollment decision
  ("2027 Open Enrollment", `health_comparisons`) — holding its plans, the people covered and the
  care expected. People are **per comparison, not per user**: a household changes between
  enrollments (a newborn, a child aging off), and last year's comparison must still say who it
  was for. That makes the year-to-year **copy** (`HealthComparisonCopier`) the ordinary way to
  start, so it carries everything — settings, plans with their benefits, people, needs and
  per-plan prices — in one transaction, **remapping member and plan ids** as it goes. A price
  override points at both; a verbatim row copy would leave the new comparison's overrides
  pointing into the old one. A care need reaches its comparison **through its member** and has no
  `comparison_id` of its own, so the two cannot disagree. The word "scenario" is deliberately not
  used: the spreadsheet called its three usage levels scenarios, and life insurance uses it for
  something else again — which is also why a mix of plans is a **coverage option**, not a
  scenario.

- **Coverage-option rule** (2026-10-19): what the results rank is a **coverage choice**
  (`App\Support\HealthCoverageChoice`), not a plan. Every plan is one — everyone on it, derived and
  **never stored** — and each stored `health_coverage_options` row is another: a mix such as "Alex
  on Acme, Sam and the kids on Beta", one `health_coverage_assignments` row per person. It is the
  two-earner question: both on one employer's plan, each on their own, or the children on one.
  Three decisions hold it up.
  **One comparison, not two linked ones.** Comparing two comparisons "for the same plan year" was
  considered and rejected: the care would be typed twice and the copies drift (the one-price rule's
  lesson, one level up), the settings could disagree, and two simulations draw different years, so
  their odds could not be set beside each other. Inside one comparison every choice reads the same
  needs, the same settings and — in the simulation — the same per-person draws.
  **A mix is the sum of its enrollments** (`HealthEnrollment`: a plan and the people on it), and
  that is honest only because separate plans adjudicate separately — their own deductibles,
  maximums, premium and accounts. `HealthPlanCostCalculator::prepareChoice()`/`runChoice()` run
  each enrollment through the ordinary `prepare()`/`run()` over *its* people's needs at *its*
  headcount, and `HealthPlanEstimate::combine()` adds the components, keeping the parts so the
  breakdown card can say what each plan contributed; `net()` is still the sum of `receiptRows()`.
  Exactly one figure crosses enrollments, the shared family HSA limit (the accounts rule). A
  whole-household choice is one enrollment and costs **to the cent** what the plan always did —
  `HealthCoverageChoiceTest` pins it, which is what made the refactor safe.
  **Ids stay ints**: a plan's choice takes the plan id and a stored option's takes its id
  **negated** — the what-if needs' precedent — so the int-keyed grids, curves, simulation and the
  explainer's `plan` parameter carry a mix without a second key type.
  **One plan per person**: a person is on exactly one plan per option (unique `(option_id,
  member_id)`). Dual coverage and coordination of benefits are not modelled; the rules (birthday
  rule, non-duplication, carve-out) live in each plan document and would have to be invented.
  **What makes a mix impossible** is stated once, `HealthCoverageChoice::problems()`, and asked
  twice: `HealthCoverageOptionController` refuses to save one, and the results catch one a later
  edit broke — someone left off every plan (a person added since), an employer plan covering
  others without its **sponsor** (`health_plans.sponsor_member_id`, the person whose employer
  offers it; null for a plan anyone may enroll in), and a **healthcare FSA beside the other
  enrollment's HSA** (a general FSA pays a spouse's costs, so it disqualifies the family's HSA,
  whichever plan it is on — the plan-level refusal moved up a level). A broken option is still
  listed, costed and explained, with its problem beside it, and **never ranked**:
  `HealthComparisonResult::valid()` is what the verdict, `cheapest()`, the curve, the what-ifs,
  the outlay and the simulation read. Everyone on one plan is refused as an option, since it is
  already compared as the plan. Options appear on the Plans tab only once there are two plans and
  two people.

- **Tier rule**: a plan charges one premium per **coverage tier** (`App\Enums\HealthCoverageTier`
  — self only, self + spouse, self + children, family), and the tier is **read from who is on the
  plan, never chosen** — the adjudication rule's "coverage tier is a count" carried over to
  premiums. A person is an `adult` or a `child` (`health_members.role`); the subscriber is the
  plan's sponsor where it names one, else its first adult; every other adult is a spouse.
  `premium_per_period` is the self-only figure and the three wider tiers are **nullable**, a blank
  reading the next tier up — spouse or children to family, family to `premium_per_period` — so a
  plan entered before tiers existed, with its one figure, costs exactly what it did at every tier.
  A three-tier employer ("employee + 1") enters the same figure under both middle tiers. A
  **spousal surcharge** (`spousal_surcharge_per_period`, some employers' charge for covering a
  spouse who could be covered at their own job) is added whenever the tier covers a second adult;
  it is often exactly what makes "each on their own" win. The fallback is what keeps an old plan's
  figure, and it is also silent: a plan entered with only the self-only premium charges a family
  of four that price, and only the plans entered that way, which can reorder the comparison. So an
  enrollment of two or more on a plan with no wider tier raises the advisory `premium_self_only`
  warning (`HealthPlanChecks`) rather than refusing — an employer can charge one price at every
  tier, and the plan document is the authority. Not modelled: employer HSA or HRA
  amounts that differ by tier — the plan holds one figure, entered for the tier being compared.

- **Premium-unit rule** (2026-10-27): a plan's five premium boxes — the four tiers and the
  spousal surcharge — are stated in **one unit per plan**, `health_plans.premium_period`
  (`App\Enums\HealthPremiumPeriod`): **per paycheck**, multiplied by the comparison's pay
  frequency, or **per month**, multiplied by 12 whatever that frequency says. Employers publish
  both — an enrollment packet shows the deduction, a benefits cost sheet often the month — and
  dividing a monthly figure into paychecks by hand is where a 26/12 error comes from. The unit is
  **stored beside the figures, never converted on save**: a conversion rounds ($500 a month at 26
  paychecks is $230.77, which comes back as $6,000.02 a year), shows the reader a figure they did
  not type, and would go stale the day the pay frequency changed. Per paycheck is the default and
  the column's, so every plan entered before the choice existed costs exactly what it did. The
  pay frequency is per comparison, so a plan from a spouse's employer paid on another schedule is
  best entered per month.

- **Tabs rule**: Overview · Plans · Care estimate are one surface, built on the life-insurance tabs
  rule (`docs/insurance-rules.md`) — server-rendered links to real routes declared once in
  `partials/_tabs`, one width for all of them (`container-fluid container-cards`, pinned by
  `HealthInsurancePageTest`), a switcher that keeps you on the tab you are reading, and a manage
  screen outside the strip reached from the switcher's last item. Plans and Care require a
  comparison and render **disabled** without one. One departure, deliberate: the Overview carries a
  **Settings modal** (`#healthSettingsModal`), where the life-insurance Overview is read-only. The
  tax rates, pay frequency, plan year, catch-up and the HSA's investment mix drive every figure on
  that tab, and the user asked specifically that they stop sitting among the results — the
  spreadsheet kept them inline in its output, where they read as output. The charts went where
  their question is asked rather than onto a fourth tab, the user's call: the break-even, what-if,
  outlay and simulation cards on the Overview, under the table they explain, and the per-person
  bars on the Care estimate, beside the counts that move them. What-if events are **built** on the
  Care estimate (they are care) and **answered** on the Overview (they are a question about which
  plan) — the inputs-on-their-tab, answers-on-the-Overview split the Settings modal already makes.

- **One-price rule**: a care need carries **one billed (allowed) price**, and each plan's benefits
  table turns it into the household's share. The spreadsheet entered a price per plan — a copay in
  the PPO column, a full cost in the HDHP column — which mixed a plan term into the care estimate,
  made every need a re-entry per plan, and is how its PPO lab and imaging came to cost $0 while its
  own Coverage tab said "deductible then 20%". A plan whose network negotiates a different rate gets
  a row in `health_need_prices`; blank means the same price. The benefits table is one JSON column
  keyed by `HealthService` (`HealthBenefits`): a fixed set, edited all at once, holding no ids, and
  a missing row reads as the default — preventive **no charge** (an ACA fact), everything else
  **deductible, then the plan's coinsurance**. Never a dollar default; the seed-never-invent rule.
  A row's blank coinsurance means *the plan's own rate*, so the twenty rows that say "deductible
  then 20%" cannot quietly disagree with the headline after it is edited.

- **Adjudication rule**: claims are walked **in calendar order**, not summed annually. Each need's
  yearly count is spread evenly and centered in its slot (`monthOf()`: one visit mid-year, two in
  spring and autumn, twelve monthly), and within a month by person and then need. Order is the
  whole of what makes "deductible, then copay" honest — the prescription filled before the
  deductible is met costs full price, the one after a surgery costs the copay — and the
  spreadsheet, having no order, charged its HDHP prescriptions full price all year. Per claim:
  `remaining deductible` is `min(person, family)` when **embedded**, the family's alone when
  **aggregate**, the person's alone for a household of one. Under family coverage the person's
  figure is `deductible_embedded_individual` where the plan states one, since an SBC can carry
  **three** deductibles ("$2,000 individual, $4,000 family with an embedded $3,500 individual
  deductible for family coverage" — an HSA plan's embedded figure must reach the *family* HDHP
  minimum, its self-only one only the self-only minimum); blank reads as the self-only figure,
  through `HealthPlan::embeddedDeductible()`, and `hdhp_embedded_low` checks the same figure.
  Treating the self-only deductible as the embedded one charged one sick person $1,500 too
  little on exactly that plan and raised a false warning beside it; the coinsurance is charged on the
  bill **after the deductible part** (the sheet subtracted the met deductible twice, a sign error
  masked only by its HDHP's 0% coinsurance); everything is capped at the remaining out-of-pocket
  maximum. Coverage tier is a count, not a setting: **two or more people on the plan** use the
  family figures — which, for a mix of plans, is counted per enrollment (the coverage-option rule).

- **Embedded OOP rule**: the remaining out-of-pocket maximum is always `min(person, family)` under
  family coverage, **even when the deductible is aggregate**. The ACA embeds a self-only
  out-of-pocket maximum in every family plan, so one person's catastrophic year stops at their own
  figure; modeling the aggregate deductible's logic onto the maximum overcharges exactly the
  household the worst case is about.

- **Outside-the-plan rule**: dental and vision are `HealthService` cases but **not benefit rows** —
  always paid at billed cost, never toward a deductible or maximum. They exist because they are
  health spending an HSA or general FSA pays before tax, and the *only* thing a limited-purpose FSA
  may pay; without them every limited-purpose FSA would read as pure forfeiture. A medical service
  a plan marks **not covered** is treated the same way.

- **Accounts rule**: applied in order — **HRA** first (employer money, medical cost-sharing only),
  then the **FSA** pool (election + employer money) against what it may pay, then the **HSA**.
  Unspent FSA money carries up to the plan's allowance and the rest is forfeited **employer money
  first** — an employer's dollar was never the household's to lose — and only the household's own
  forfeiture is a cost. The HSA's employer contribution is money in hand; the household's own
  contribution is **not a cost** (it is still theirs) but the tax it saves is counted, capped at
  the IRS limit **minus the employer's share**. Two combinations are refused in validation because
  no plan document can make them true — HSA money on a plan that is not `hsa_eligible`, and a
  general-purpose FSA beside an HSA; everything else is advisory (`HealthPlanChecks`, run per
  enrollment at that enrollment's headcount, so a self-only HDHP is checked against self-only
  minimums). **An FSA pays the whole family**, whichever plan they are on, so in a mix of plans
  `runChoice()` spends one enrollment's otherwise-unspent FSA money on what the *other*
  enrollments' people still owe — anything for a healthcare FSA, dental and vision alone for a
  limited-purpose one — before carrying over or forfeiting the rest (`shareFsas()`). Without it a
  spouse's FSA on a plan covering only themselves read as forfeited while the children's bills on
  the other plan went unpaid; the browser check of the first build caught exactly that. An HSA can
  pay the family's costs too, but that only moves what is carried forward, which is never
  counted, so it is not redistributed. **Spouses on two plans** keep a self-only HSA limit each only while both are
  self-only; once either enrollment with an HSA is family coverage they share **one family limit**,
  and `runChoice()` re-caps the two HSAs' tax-advantaged total at it, taking the excess off the
  later enrollment first at the rate it saved. The lost saving is its own receipt row ("HSA tax
  saving past the shared family limit") rather than a quiet reduction, so the card says why. The
  catch-up flag is still the comparison's, applied once to the shared limit (ROADMAP).

- **HSA rule**: only cash that changes hands in the plan year is counted. An HSA balance left at
  year end is the household's own money, so it is **shown as carried forward and never
  subtracted**, and its investment growth is **not** counted. The spreadsheet added a full year's
  return on the whole contribution — overstated (contributions arrive through the year, claims draw
  it down) and a multi-year effect inside a one-year comparison. Growth is counted in exactly one
  place, the multi-year chart (the outlay rule).

- **Tax rule**: the payroll rate is federal + state + **FICA (7.65%)** when it applies — pre-tax
  premiums, FSA elections and payroll HSA contributions all escape FICA as well as income tax. An
  HSA contribution made outside payroll saves income tax only. The spreadsheet used the federal
  rate alone. FICA is a checkbox rather than a computation because the Social Security wage base
  needs a salary this feature does not ask for (ROADMAP).

- **Worst-case rule**: the worst case is a **result column, not a fourth level** — it reads no
  counts for covered care: medical cost-sharing is set to the applicable out-of-pocket maximum.
  Care outside the plan has no maximum to reach, so it is read from the **High** column; without
  it a limited-purpose FSA would show a forfeiture the household would never have. With no dental
  or vision it is exactly premiums + maximum − account benefits.

- **Verdict rule**: `HealthVerdict` says what the grid says — the cheapest plan in each column —
  and **never weighs the three levels against each other**, which would need a probability nobody
  gave it. When the answer changes with the year it names where, and the worst case is stated
  beside it. A tie to the cent names every plan in it.

- **Receipt rule**: `HealthPlanEstimate::net()` is the **sum of `receiptRows()`**, not a second
  formula, so the breakdown card and the number plans are ranked by cannot disagree. The
  explainer `health.care-cost` narrates `$lines`, the calculator's own per-need totals; the net
  gets no link because its card already is its receipt.

- **Verdict rule, the simulation's exception**: the simulation card is the one place that *does*
  put odds on the levels, and it may only because the reader gave it the reading — Low, Medium and
  High as a good, typical and bad year — in the card's own first sentence, beside the run. The
  verdict above it still weighs nothing. See the simulation rule.

- **One-engine rule**: the care grid's count cells autosave through
  `PUT /health-care-needs/{need}/counts`, which answers with the **whole comparison recomputed**
  and `health-care.js` only writes those figures into the strip and the per-person bars. There is
  no JavaScript copy of the adjudication: a second implementation is the drift the retirement
  chart pays a pinned test to prevent. The same holds for every chart — `health-charts.js` only
  chooses which server figures to draw, and each control (the outlay's level and horizon, the
  what-if level, the bars' level) switches between figures the page already holds — except the
  break-even curve's "what changes", whose views are too many to render up front and are fetched
  from `GET /health-insurance/{c}/curve`, each once per visit. Counts are whole numbers, so
  `money-cell.js` gained a `decimals` option rather than a sibling module. **`estimate()` is
  `prepare()` then `run()`**: prepare reads the plan's terms and each need's price and cost-sharing
  into a `HealthPreparedYear` once; run is the arithmetic, reading only the counts off the needs
  (and, for the curve's one bill, a price override by need id). A caller that only moves counts —
  the simulation, the care and need curves — prepares once per plan and runs many times. That is
  a split of the one engine, not a second one: `estimate()` is literally the pair, so the results
  table and a thousand simulated years run the same lines. Reading attributes was most of the cost
  (an Eloquent read is ~10µs; a sample household's estimate took 1.3ms and its run ~0.2ms); the
  claims are bucketed by month rather than sorted, for the curve's longer years.

- **In-network rule**: out-of-network deductible, maximum and coinsurance are **captured** on the
  plan so its terms are complete, but the estimate is in-network only. Computing them needs a
  per-need network flag and an estimate of balance billing, which no plan caps (ROADMAP).

- **Bundled-limits rule**: `App\Support\Data\IrsHealthLimits` holds each year's HSA, HDHP and
  health-FSA figures **with the Rev. Proc. they were read from** — bundled, dated and cited, never
  fetched (the `MarketAssumptions` footing, firmer because these are published figures). The IRS
  publishes HSA figures in spring and FSA figures in autumn, so the newest year is often half
  known and its FSA pair is null; a year not bundled at all caps nothing and says so. A new year is
  added in a commit, beside its citation, and `IrsHealthLimitsTest` holds the table's shape.
  Checks are advisory because the plan document is the authority.

- **Reality-check rule**: the care tab shows what the **tracking worksheet** says was spent on
  health in the two years before the plan year (`HealthTrackedSpendReader`). It **fills nothing
  in**: a worksheet records what was paid under the plan held then — after its deductible and
  copays — not billed costs or visit counts, and no honest arithmetic turns one into the other.
  Categories are chosen **by meaning**, not by a picker: an expense category whose name or group
  normalizes to the healthcare or pharmacy concept (`CategorySynonyms`), with insurance-named
  categories reported apart as premiums.

- **Curve-drivers rule**: the Overview's first chart is each plan's year as **one thing grows**
  (`HealthCostCurveSampler`, `HealthCurveQuery`, value object `HealthCostCurve`). Every point is the
  calculator's own figure for a year built for that point — premiums, tax, HRA, FSA, HSA, the
  benefits table and both caps — the one-engine rule applied to a chart. It began (2026-10-13) as
  the spreadsheet's chart: one synthetic bill charged on each plan's **headline terms**, which said
  nothing about copays, so a copay plan's dots sat below its own line and only the amount of care
  could move. Three drivers now, each reduced to a `HealthCurvePath` (a parameter t, the needs at
  t, and where t lands on the axis) so all share the knees, the bisected crossings and the axis top:
  - **care** (the default): the household's own care walked from none through Low (t = 1), Medium
    (2) and High (3) and on as multiples of High, counts interpolated between the knots and
    **rounded to whole claims** — the lines step, because visits do. Every claim is real, so a copay
    is charged per visit, and at each knot the counts are exactly the level's, so **the three dots
    sit on the lines**. x is covered care billed at each need's own price; dental and vision ride
    along to High and then hold (they have no maximum and would keep every line climbing). One
    person's care can walk instead, everyone else at Medium — and **x is still the household's
    billed care**, starting at everyone else's Medium bills, with that person's own Low, Medium and
    High marked on it. It first counted only the walker's bills; y is always the household's year,
    so that put the same Medium year at two different x and drew every plan dearer than on
    Everyone's care (0.2.5 withheld the view over it). Now the one Medium dot lands exactly where
    it does on the household's walk, which `HealthCostCurveSamplerTest` pins. The browser starts
    that axis at the curve's first x rather than $0 (`xScale`'s `xMin`), since on the log scale a
    curve beginning at $3K of a $30K axis left half the plot empty, and the reach stops start
    past it for the same reason. The axis
    stops where every line has done **nine-tenths** of its climbing (`kneeSlack`), not at its exact
    knee: a family maximum is approached for ever by the member with the least care, one small
    deductible step at a time, and an exact knee drove the axis to the $250K cap with the
    interesting part squeezed into its first few percent. Opens on the bill driver instead when
    nobody expects covered care.
  - **bill**: one extra bill **on top of a year** (no other care, or the Low, Medium or High year),
    charged as a chosen big-ticket service through that row of each plan's benefits, or on headline
    terms (`HealthCareNeed::$onHeadlineTerms`, a plain property so it can never be saved); shared
    evenly by everyone, which runs to the family maximum, or **all on one named person** — where an
    aggregate deductible bites and the embedded OOP cap stops it. On top of a year, the year's own
    claims have already spent the deductible. With no base, headline terms and shared it is exactly
    the spreadsheet's chart, kept with its dots (each plan's estimates at the covered care they
    bill, which is why one can sit off its line). On any other bill view the dots are absent: they
    are a whole household's year with nothing extra.
  - **need**: one need's count from none to `max(12, 2 × High)`, everything else at Medium — "PPO
    costs least up to 9 sessions, then HDHP from 10 sessions on". A count axis (`unit`), its Low,
    Medium and High marked on it (merged when two share a count), and the crossing drawn between
    two counts rather than on one.
  The sentence above the chart names where the cheapest plan changes, each boundary **bisected on
  the calculator** rather than interpolated; a crossing that lands exactly on a sample ties for zero
  width and is merged away, and the next region is read just past a boundary, never on it. It
  never says which amount to expect — the verdict rule. Two more lines of copy are the server's,
  per view, so Blade and JS cannot describe them differently, and they split one job that used to
  be a single heavy caption: the **intro** above the chart says only what the view *holds fixed*
  ("Everyone else is held at their Medium estimate.") and is hidden when nothing is, as on
  Everyone's care — it never describes either axis, since both carry their own titles and an
  "Along the bottom / Up the side" paragraph was a third copy of them — and the **caption** under it only reads the marks — the lines, the dots, the axis marks
  and, when the cheapest plan changes, the dashed rules. The y axis is titled **"Your cost for the
  year"** and never "out of pocket": it carries premiums and nets out the HRA, FSA, HSA and tax, so
  out-of-pocket would undercount every plan by its premiums. The title is drawn at every width,
  rotated into the existing left margin; on a phone the tick and title type shrink rather than the
  plot (`viz-narrow`). Cost: the page renders only
  the default view; the rest come from the throttled curve endpoint (`expensive-page`), ~10–150ms
  each on the sample comparison now that every view prepares once (the one-engine rule).
  **Reach and scale** (2026-10-16): the axis tops above can run to six figures, which squeezed
  the first few thousand dollars — where an HDHP's lower premium wins — into a sliver. Under the
  chart, a **reach** slider zooms the money axis from $0 to a round stop (`HealthCostCurve::reaches()`,
  1–2–3–5 per decade from $1,000, ending on the axis top) with the cost axis re-fitted to what is
  visible, and a **scale** choice draws it on log(1 + x/c) with c a hundredth of the axis — not a
  plain log, which cannot reach $0, and not log(1 + x) in dollars, which hands the first $1,000 most
  of the width. Both are **drawn in the browser from points already held**: the curve endpoint is
  throttled, and a slider asking it again would trip the limiter and the throttle-strike rule. That
  is only honest because the sampler adds `LOG_SAMPLES` spaced on the same curve; with the even
  samples alone the first tenth of the axis held four points, and lines drawn between them cut
  across every deductible's bend. Scale is a view preference (`health.curve_scale`, **log by
  default** — a linear axis to every plan's maximum is the sliver this exists to fix) and reach
  deliberately is not — it is where the reader was looking, and its stops are each comparison's
  own. The cost axis is never log: yearly costs span a few times over, not orders of magnitude. A
  count axis takes neither (every whole count is already on it), and the row hides there.

- **What-if rule**: a what-if (`health_scenarios`, `HealthScenario`) is care that may or may not
  happen — a broken bone, a baby, a surgery — **built by the user** from services, counts and billed
  prices, all on **one person** (per-person deductibles make who matter). The items are JSON (they
  point at no ids — the benefits precedent); the person is a column because the copy and the export
  remap it. `HealthScenarioTemplates` offers **shapes only, never a price**: what a delivery is
  billed at varies several times over by region and network, and an invented figure would be read
  as a fact about the reader's plan (the user's call, over cited national averages). Three follow
  the SBC's own coverage examples. On the Overview, `HealthScenarioRunner` puts each event on top of
  each level through the calculator — the ER visit finds the deductible the year already spent —
  and prints what it **adds**, while "Lowest" marks the plan whose **whole year** with it costs
  least: a plan can add the least for a baby and still cost the most. `HealthScenario::needs()` is
  the one way an event becomes care (negative ids, the same count at every level, no per-plan
  prices), shared by the table and the simulation. Not modelled: the month an event happens (its
  claims spread like any need's) and per-plan negotiated prices on an event.

- **Simulation rule**: the Overview's last card (`HealthYearSimulator`, a **Run** button, the
  `health-simulation` limiter) draws many years and reports each plan's 10th–90th range, middle
  half, median, mean and **share of years it was cheapest**, with a sentence against the next best
  plan. The model, the user's choice of three: **per-person years** — each person draws one quantile
  q per trial and every one of their needs reads its count there, so a person's bad year is bad
  across all their care while two people are independent (each need independent made bad years too
  mild; one draw for the household only slid between the three levels). The household's own counts
  are the quantile curve: Low at the 10th, Medium at the 50th, High at the 90th, straight between
  and **past both ends on the neighbouring slope**, floored at zero — a modest tail, by design,
  since catastrophe is what the what-ifs and the worst-case column are for. Fractions round up with
  the probability of their fraction (a need counted the same at every level spends no randomness,
  so adding one does not reshuffle everyone's years). A what-if with a **yearly chance** joins each
  year at that chance; one without stays in the what-if table only. Consequence worth knowing: the
  bars are usually **narrower than Low-to-High**, since everyone's good year rarely comes at once;
  the card says so. It is a button, not part of the page, for the retirement Monte Carlo's reason —
  a run is `trials × plans` estimates — but unlike that one nothing on the Overview can make it
  stale, so the button simply goes once it has answered. **Deterministic**: seeded from a sha256 of
  everything the run reads, which is also the cache key, so the same comparison always gets the same
  odds. 1,000 trials (`finuoso.health.simulation.trials`) take ~0.7s for three plans, because each
  plan is prepared once and run per trial (the one-engine rule).

- **Outlay rule**: the Overview's second chart repeats the plan year and lets the HSA grow
  (`HealthOutlay`, pure, derived from the comparison's result alone). Year *t* costs *t* × the
  year's net figure **less what the HSA has earned** by then — never less the balance, which the
  one-year net already left out of the cost (the HSA rule); only growth is new. The leftover goes
  in at each year's end and compounds at `MarketAssumptions::returnFor()` of the comparison's
  `hsa_allocation`, the stocks/bonds/cash mix a retirement account states (user's choice over a
  typed rate, so the app has one vocabulary for returns); blank reads as cash, the only mix
  claiming no growth nobody described. Shown only when a plan carries an HSA. Its copy names two
  biases rather than modelling them: costs are held flat, and money a cheaper plan saves could be
  invested too while only the HSA's growth is counted.

- **Per-person rule**: the Care estimate's bars split each plan's share of care by person, read
  from the estimate's own receipt lines (`HealthPlanEstimate::byMember()`), so the people add up to
  the strip's care figure — before any account pays it, and without premiums, which are the
  household's. Worst case has no bars: it reads no counts. Only for two or more people, since one
  person's bar is the strip's number again. The bars reuse the budget report's
  `renderStackedYears()` with plans for rows, and repaint from the same counts response as the
  strip (`HealthComparisonResult::toArray()` carries a `people` map per level).
