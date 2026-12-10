# "Show my math" rules

How the app shows its working. Covers `app/Explain/`, `App\Http\Controllers\ExplainController`,
`GET /explain/{key}`, `<x-explain-link>` and `<x-explain-modal>`. The front-end half (the dialog's
markup contract and why it is not a `data-modal-form`) is the **explain-modal rule** in
`docs/frontend-rules.md`. It spans retirement, debt, life insurance and health insurance, which is why
it is its own file.

## What it is

Several figures cannot be checked by eye: a retirement health score, the pot the drawdown needs, a
Monte Carlo success rate, a year of the life-insurance need. An unexplained number is either believed
too readily or dismissed. A quiet link beside each opens a dialog saying how it was reached, in plain
language, with the arithmetic shown.

## The narration rule

**An explainer narrates an already-computed value object. It never recalculates.**

Every explainer is handed, or fetches through the very seam the page uses, the object the figure was
printed from, and then only *formats*. `RetirementProjector::outlook()` is that seam for the retirement
outlook explainers, "the single place the retirement half of the app asks whether the money lasts".

The failure it prevents is silent: an explainer doing its own arithmetic renders perfectly and can
disagree with the number six inches above it, and a wrong explanation of a right answer spends exactly
the credibility the feature exists to earn.

- **`RetirementOutlook` carries `endingBalance`, `growthFactor` and `spendFactor`** solely so the
  substituted formula lines can be *stated*. Keeping them is cheaper than an explainer recomputing the
  affine coefficients and drifting.
- **`MonteCarloExplainer` re-asks `RetirementMonteCarlo::run()`** rather than taking the success rate
  from the browser. That is not a recomputation: the run is deterministically seeded and cached on a key
  built from the same inputs, so the call lands on the entry the fan was drawn from. **Not:** trusting a
  client-supplied percentage, which would let a crafted request put any number into a sentence the app
  appears to vouch for.

`tests/Feature/ExplainInvariantTest.php` is the only enforcement. It compares each explainer's
`answerAmount` against the figure in the **page's own view data**, as numbers, not rendered strings
(string-matching HTML fails over a currency symbol while both figures are right, and passes whenever the
number is somewhere the test did not look).

### The prose is covered too, and only a test can hold it there

**A setting that changes the answer changes the sentences about the answer.** The invariant test watches
`answerAmount`, so a figure cannot drift; nothing watches the copy. `debt.payoff-order` once described a
finished debt's payment cascading onto the next one whether or not the reader had switched rollover off,
while its figure moved correctly with the toggle. That is the worst shape of this failure: **the number
was right**, so nothing on screen contradicted the wrong sentence.

- An explainer that reads a settings row **branches its copy on the same flag it passed downstream**, and
  states the setting as a row of its own, so a reader checking figures can see which way it was set.
- The branches are **pinned by tests naming the phrases**: a conditional nobody exercises is written once
  and quietly bypassed by the next edit.

### Read a figure's inputs from the seam the figure came from, not one that resembles it

`retirement.allocation` must read `RetirementProjector::blendedAllocation()`, the source of the σ it
explains: balance-weighted across the portfolio, and **null unless every account states a mix**, which is
exactly when `RetirementAxis` reads σ off the return curve instead. **Not:** "the first account that
states a mix", a hand-rolled fallback that answered confidently in the state where the engine had
declined to. The link into that dialog hangs off `MonteCarloExplainer`'s footer, so the narration rule
can be broken **across two modals**; pass the engine's null through rather than routing around it.

## Three kinds, not one

`App\Explain\ExplanationKind`. The typology keeps the copy short and stops a simulation pretending to be
a formula.

| Kind | What it shows | Rows | Used by |
|---|---|---|---|
| **Receipt** | Named amounts that add and subtract into the answer; the rows *are* the formula | Terms; they must sum to the answer | `insurance.needed`, `health.care-cost` |
| **Method** | A procedure whose steps cannot be listed | Inputs; they sum to nothing | `retirement.required-pot`, `retirement.sustainable-spend`, `retirement.projected-pot`, `retirement.allocation`, `retirement.simulation` |
| **Rule** | Why a *label* or an order was chosen, not how a number was reached | The facts a threshold was applied to | `retirement.health`, `debt.payoff-order` |

- **A Method may carry a formula and usually should.** The engine walks a balance month by month, but the
  affine basis gives the end of that walk a closed form worth printing. Monte Carlo carries none: a
  sampled percentile is not the output of an equation.
- **The required pot is a Method, not a Receipt.** A receipt (total spending across retirement, less what
  growth pays for) is arithmetically true without milestones, but its "growth" row would quietly absorb
  every pension and house sale on the timeline, labeling milestone income as investment return. It would
  have read better and said something false.
- **The only enforced invariant is the Receipt one**: `Explanation::balances()` checks that the terms reach
  the answer, and the invariant test runs it over every explainer. It is the one claim a reader can check
  by eye.

## The formula line must be arithmetic a reader can do

The substituted line exists so someone can work it through, so **it has to come out**. Both retirement
formulas pre-divide, and every term prints at the precision of the headline above it. **Not:** a divisor
displayed rounded to two places while the real coefficient has four, which put a reader doing the
division $272 away from the answer, nor seven-figure divisions or cents under a headline with none.
`ExplainInvariantTest::test_every_substituted_formula_reconciles` parses each line into three terms and
checks them, with two dollars of slack for display rounding.

## Folding

`Explanation::folded()` collapses a long receipt to eight rows plus the answer.

- **The folded row carries the net of everything it hides**, so the arithmetic on screen still reaches
  the answer, and flips to a subtraction when the hidden rows net negative. **Not:** truncating, which
  shows rows that visibly do not add up.
- **The rows kept are the largest, not the first.** A reader skimming a thirty-item insurance need wants
  the mortgage and the college fund. Original order survives among the keepers, the folded row sits where
  the first hidden row was, and context rows are never folded and count against the budget.

## The insurance receipt

Rows are **line items, not kind subtotals**: "why do I need $1.2M?" is answered by the mortgage and the
college fund, not the word "liabilities", and with only five kinds folding would never fire.

A cumulative kind contributes its **suffix sum from the chosen year**, the projector's own rule read back
rather than recomputed, and the row says so, or "$4,000 a month of childcare" beside a row reading $384,000
looks broken. Where the projector's floor at zero bites, an explicit **"Covered, with room to spare"** row
carries the difference, so the receipt still reaches its total.

## Freshness

The retirement Overview's sliders recompose their figures live, so an explanation rendered at load would
contradict the card beside it once a handle moved. Two things make this smaller than it looks:

1. **The Outlook card is not live.** It "describes the course as *stored*, not wherever the sliders happen
   to be sitting", so the Outlook explainers read the stored outlook and send no handle positions.
2. **A modal is modal.** Fetching when the dialog opens is exactly fresh by construction, since the sliders
   cannot move behind the backdrop. **Not:** a live re-render, a second copy of the compose loop that
   `RetirementAxis` and `retirement-chart.js` already pay a pinned test to keep in agreement.

Only `retirement.simulation` reads live values, and it reads them **off the page at open**, not from the
link's data attributes, which would freeze the load-time positions. The parameter names are the ones
`RetirementController@simulation` validates, read from the same hidden inputs that endpoint posts
(`[data-curve-contribution]`, `[data-curve-spend]`), and `MonteCarloExplainer::rules()` repeats that
controller's three rules, so the dialog cannot describe a course the chart would reject.

## Adding an explainer

A class in `app/Explain/Explainers/` and a line in `ExplainRegistry::TYPES`, the bar `GuidanceRegistry`
and `WidgetRegistry` meet. No migration, endpoint or route.

- Keys are dotted and named after the **figure, not the page**: the health score is on the Overview and a
  dashboard widget, and both link to `retirement.health`.
- Add `<x-explain-link key="…" />` to the page, **one link per card, not per figure**: the footer reaches
  the siblings through `related()`. Whether the link appears is the *caller's* business (the
  `<x-toolbar-actions>` rule), so no link is offered whose explanation would 404.
- Never remove a key from `TYPES` to hide an explainer; filter in `available()` (the accounts-off rule).

Candidates not yet built are in `ROADMAP.md` under "Show my math".

## What does not get a link

Deliberately: savings-goal progress, the budget report's ratios, the Net Worth widget, the debt-budget
reconciliation sentence. Each is addition and subtraction over numbers already on screen. The link
signals that something non-obvious happened, and a link on `$600 − $210 = $390` teaches the reader to
ignore it everywhere.

## The disclosure note

**The arithmetic is always shown.** There is no switch: the formula renders whenever an explainer carries
one, for every reader.

**Not:** `explain.show_formulas`, a `ViewPreference` toggle (default off) that shipped and was removed. It
passed every test that registry applies and was still the wrong thing to offer:

- **A formula exists only where it earns its place.** A Rule carries none, a Receipt's rows *are* its
  arithmetic, and a Method carries one only where the closed form says something the rows cannot. So the
  switch hid, by default, the part of the dialog that answers the question the reader pressed the link to
  ask.
- **Every trivial formula it protected the reader from was a sign the figure needed no explainer**, which
  is what "What does not get a link" already says.

The general lesson: passing `ViewPreference`'s test says a preference **can** live there, never that it is
worth offering. A setting that mostly exists so a default can be wrong is a default that should be right.
A stored value left behind is simply never read again, as `ViewPreference::KEYS`' docblock promises.
