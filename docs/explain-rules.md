# "Show my math" rules

How the app shows its working. Covers `app/Explain/`, `App\Http\Controllers\ExplainController`,
`GET /explain/{key}`, `<x-explain-link>` and `<x-explain-modal>`. The front-end half — the dialog's
markup contract and why it is not a `data-modal-form` — is the **explain-modal rule** in
`docs/frontend-rules.md`.

It spans two surfaces (retirement and life insurance) and is meant to span more, which is why it is
its own file rather than a section of `docs/retirement-rules.md`.

## What it is

Several figures in this app cannot be checked by eye: a retirement health score, the pot the
drawdown needs, the spend it can carry, a Monte Carlo success rate, a year of the life-insurance
need. Each is presented as a bare number, and an unexplained number is either believed too readily
or dismissed. A quiet link beside each opens a dialog saying how it was reached, in plain language,
with the arithmetic behind a disclosure.

The math was already written down before any of this existed — `App\Support\RetirementOutlook`'s
docblock states the three inverses in full. The work was translating it, not deriving it.

## The narration rule

**An explainer narrates an already-computed value object. It never recalculates.**

This is the rule the whole framework rests on. Every explainer is handed — or fetches through the
very same seam the page uses — the object the figure was printed from, and then only *formats*.
`RetirementProjector::outlook()` is that seam for three of the five, and it is already "the single
place the retirement half of the app asks whether the money lasts".

The failure it prevents is silent. An explainer doing its own arithmetic renders perfectly and can
disagree with the number six inches above it, and a wrong explanation of a right answer is worse
than no explanation: it spends exactly the credibility the feature exists to earn.

Two consequences worth knowing:

- **`RetirementOutlook` carries `endingBalance`, `growthFactor` and `spendFactor`** solely so the
  substituted formula lines can be *stated*. They were computed inside `from()` and thrown away;
  keeping them is cheaper than the alternative, which was an explainer recomputing the affine
  coefficients and drifting.
- **`MonteCarloExplainer` re-asks `RetirementMonteCarlo::run()`** rather than taking the success
  rate from the browser. That is not a recomputation: the run is deterministically seeded and cached
  on a key built from the same inputs, so the call lands on the very entry the fan was drawn from and
  cannot answer differently. Trusting a client-supplied percentage would have been cheaper and would
  let a crafted request put any number it liked into a sentence the app appears to vouch for.

`tests/Feature/ExplainInvariantTest.php` is the only enforcement this rule has. It compares each
explainer's `answerAmount` against the figure in the **page's own view data** — as numbers, not as
rendered strings, since string-matching HTML fails over a currency symbol while both figures are
right, and passes whenever the page renders the number somewhere the test did not look.

### The prose is covered by this rule too, and only a test can hold it there

**A setting that changes the answer changes the sentences about the answer.** The invariant test
watches `answerAmount`, so a figure cannot drift; nothing watches the copy, and the copy is what the
reader is actually reading. `debt.payoff-order` shipped with the whole of that gap open:
`DebtPlanProjector::strategies()` hands `debt_plan_settings.rollover` straight to the calculator, so
its interest-saved figure moved correctly with the toggle from the first commit — while every
sentence around it described a finished debt's payment cascading onto the next one whether or not
the reader had switched that off.

That is the worst shape this failure takes, and it is worth stating why: **the number was right**.
Nothing on the screen contradicted the sentence that was wrong, so there was no symptom to notice —
the reader is simply told the app is doing something it is not. The same bug had a second copy in
`debts.blade.php`'s schedule legend, which explained a bold cell as "a finished debt's payment
rolling in" at a setting where `DebtPayoffCalculator`'s `$reserved` has taken that payment out of the
pool for good.

Two consequences. An explainer that reads a settings row **branches its copy on the same flag it
passed downstream**, and states the setting as a row of its own — a reader checking figures has to be
able to see which way it was set when they were worked out. And the branches are **pinned by tests
naming the phrases**, because a conditional nobody exercises is a conditional that will be written
once and then quietly bypassed by the next edit.

### Read a figure's inputs from the seam the figure came from, not one that resembles it

`retirement.allocation` shipped resolving "the first account that states a mix" when the σ it
explains comes from `RetirementProjector::blendedAllocation()`. Two different answers, and the
difference is not cosmetic: that method is balance-weighted across the whole portfolio, and it
returns **null unless every account states a mix** — which is precisely when `RetirementAxis`
abandons the mix and reads σ off the return curve instead. A hand-rolled fallback answered
confidently in exactly the state where the engine had declined to.

The link into that dialog hangs off `MonteCarloExplainer`'s footer, directly beneath a row reading
*"taken from how this course is invested: 70/25/5"*. So the narration rule can be broken **across two
modals** rather than between a modal and its page, and the seam is the whole defense: pass the
engine's null through rather than routing around it.

## Three kinds, not one

`App\Explain\ExplanationKind`. The typology is what keeps the copy short and stops a simulation
pretending to be a formula.

| Kind | What it shows | Rows | Used by |
|---|---|---|---|
| **Receipt** | Named amounts that add and subtract into the answer — the rows *are* the formula | Terms; they must sum to the answer | `insurance.needed` |
| **Method** | A procedure whose steps cannot be listed | Inputs; they sum to nothing | `retirement.required-pot`, `retirement.sustainable-spend`, `retirement.simulation` |
| **Rule** | Why a *label* was chosen, not how a number was reached | The facts a threshold was applied to | `retirement.health` |

**A Method may carry a formula and usually should.** The retirement engine walks a balance month by
month, but the affine basis means the balance that walk lands on has a closed form worth printing.
Monte Carlo is the one that carries none, because a sampled percentile genuinely is not the output
of an equation.

**The required pot is a Method, not a Receipt, and that was a decision.** A receipt framing was
available — total spending across retirement, less what growth pays for — and is arithmetically
true in the absence of milestones. It was rejected because that "growth" row would quietly absorb
every pension and house sale on the timeline, labeling milestone income as investment return. The
receipt would have read better and said something false.

**The only enforced invariant is the Receipt one**: `Explanation::balances()` checks that the terms
reach the answer, and the invariant test runs it over every explainer. That is the one claim a
reader can check by eye, so it had better hold — a receipt whose rows do not reach its own total
produces exactly the impression the feature exists to dispel.

## The formula line must be arithmetic a reader can do

The substituted line exists so someone can work it through, which means **it has to come out**. Both
retirement formulas therefore pre-divide, and every term prints at the same precision as the
headline above it.

That was learned the hard way. The required pot first shipped reading
`$1,527,936.23 = $2,562,855.94 − ( $4,937,870.51 ÷ $4.77 )`, and anyone who actually did the
division landed $272 away from the answer — the divisor was being *displayed* rounded to two places
while the real coefficient had four. Two smaller faults in the same line: it asked the reader to
divide seven-figure numbers in their head, and it mixed cents into a dialog whose headline had none.

`ExplainInvariantTest::test_every_substituted_formula_reconciles` parses each line into three terms
and checks them, with two dollars of slack for display rounding.

## Folding

`Explanation::folded()` collapses a long receipt to eight rows plus the answer. Two things about it:

- **The folded row carries the net of everything it hides**, so the arithmetic on screen still
  reaches the answer. A receipt that merely truncated would show rows that visibly do not add up.
  It flips to a subtraction when the hidden rows net negative, or the receipt gains money it does
  not have.
- **The rows kept are the largest, not the first.** A reader skimming a thirty-item insurance need
  wants the mortgage and the college fund, not whichever six sort first. Original order survives
  among the keepers and the folded row sits where the first hidden row would have been. Context
  rows are never folded and count against the budget, since they are what makes the terms legible.

## The insurance receipt

Rows are **line items, not kind subtotals**. "Why do I need $1.2M?" is answered by the mortgage and
the college fund, not by the word "liabilities" — and with only five kinds, folding would never fire.

A cumulative kind contributes its **suffix sum from the chosen year**, which is the projector's own
rule at the point it adds an item to the kind total, read back rather than recomputed. The row says
so, because a reader comparing "$4,000 a month of childcare" against a row reading $384,000 would
otherwise think something had broken.

The projector floors the need at zero. Where that floor bites, an explicit **"Covered, with room to
spare"** row carries the difference, rather than leaving a receipt that visibly does not reach its
own total.

## Freshness

The retirement Overview's two sliders recompose their figures live, so an explanation rendered into
the page at load would contradict the card beside it the moment a handle moved. Two things make this
smaller than it looks:

1. **The Outlook card is already not live.** `retirement/index.blade.php` says so in as many words:
   it "describes the course as *stored*, not wherever the sliders happen to be sitting". So the
   three Outlook explainers read the stored outlook and send no handle positions at all.
2. **A modal is modal.** Fetching when the dialog opens is exactly-fresh by construction — the
   sliders sit behind the backdrop and cannot move while it is up. It is the only arrangement with
   that property; a live re-render would be a second copy of the compose loop that `RetirementAxis`
   and `retirement-chart.js` already pay a pinned test to keep in agreement.

Only `retirement.simulation` reads live values, and it reads them **off the page at open** rather
than from the link's data attributes, which would freeze the positions the page loaded with. The
parameter names are the ones `RetirementController@simulation` validates, read from the same hidden
inputs that endpoint posts (`[data-curve-contribution]`, `[data-curve-spend]`), so the two cannot
drift. `MonteCarloExplainer::rules()` repeats that controller's three rules for the same reason: a
dialog accepting a handle position the chart would reject could describe a course that cannot be drawn.

## Adding an explainer

A class in `app/Explain/Explainers/` and a line in `ExplainRegistry::TYPES` — the bar
`GuidanceRegistry` and `WidgetRegistry` already meet. No migration, no endpoint, no route.

Keys are dotted and named after the **figure, not the page**, because the same explanation is
reached from more than one place — the health score is on the Overview and on a dashboard widget,
and both link to `retirement.health` rather than each holding a copy.

Then add `<x-explain-link key="…" />` to the page. **One link per card, not per figure**: the
dialog's footer reaches the siblings through the explainer's `related()` list, so a card carrying
four numbers still costs the page one link. Whether the link appears at all is the *caller's*
business — the `<x-toolbar-actions>` rule — so a page with no figure renders nothing and there is no
way to offer a link whose explanation would 404.

Never remove a key from `TYPES` to hide an explainer; filter in `available()`, the accounts-off rule.

## What does not get a link

Deliberately: savings-goal progress, the budget report's ratios, the Net Worth widget, the
debt-budget reconciliation sentence. Each is addition and subtraction over numbers already on the
screen. Putting the affordance there would cheapen it everywhere else — the link is a signal that
something non-obvious happened, and a link on `$600 − $210 = $390` teaches the reader to ignore it.

`debt.payoff-order` (a Rule — avalanche versus snowball, and why *this* order) and two retirement
Methods one layer below the existing five — `retirement.projected-pot` (the future-value-of-annuity
compounding that produces "what you're on course for") and `retirement.allocation` (the portfolio-
variance formula behind a mix's expected return and volatility, including the diversification
cross-term the Monte Carlo σ depends on but never explained) — are built. The unbuilt candidates
worth doing next: the offer-analyzer verdict (a Rule, `App\Support\TransferOfferVerdict`'s branching
decision tree plus the level-payment annuity solve behind `OfferAnalyzer::clearingPayment()`), the
payment axis (a Method, `App\Services\PaymentAxis`'s grid/zones), the "ongoing charges" figure
(`App\Services\CardChargeObserver`'s transactor test and gross/net median), the insurance
line-item resolution one layer below the existing receipt
(`InsuranceNeedsProjector::resolveSeries()`'s per-kind link dispatch and standalone-liability
amortization), and `RetirementSpendEstimator`'s three-source waterfall.

One narrower gap is worth naming separately, since a link already reaches past it:
`retirement.allocation` describes the **accounts as they stand** and says so in its own copy, but the
Monte Carlo footer offers it from a dialog that may have been opened for a *strategy* course, whose
σ comes from `RetirementStrategy::volatility()` and a glidepath-resolved mix instead. Closing that
means taking the course key as an input and resolving the mix through `RetirementAxis::courses()` —
the live-input pattern `retirement.simulation` already follows, including repeating the controller's
own validation rules.

## The arithmetic is always shown

There is no disclosure switch. The formula renders whenever an explainer carries one, for every
reader, with nothing to turn on.

It did ship as one — `explain.show_formulas` in `App\Support\ViewPreference::KEYS`, default off, with
its control in the dialog footer — and the removal is worth recording because **the switch passed
every test that registry applies and was still the wrong thing to offer**. It was a genuine
reader-level boolean: one line, no migration, no change to `resources/js/view-prefs.js`, carried
entirely by the existing `data-view-pref-target` / `data-view-pref-class` contract. All of that was
true and none of it was the question.

The question is whether the choice is worth putting in front of anyone, and here it was not, for two
reasons that point the same way:

- **A formula only exists where it earns its place.** A Rule carries none by definition, a Receipt's
  rows *are* its arithmetic, and a Method carries one only where the closed form says something the
  rows cannot (see "Three kinds, not one"). So the switch defaulted to hiding the one part of the
  dialog that answers the question the reader pressed the link to ask.
- **Every trivial formula it protected the reader from was a sign the figure needed no explainer.**
  Hiding `$600 − $210 = $390` behind a toggle is the same mistake as putting a link beside it —
  the answer in both cases is to not make the claim, which is what "What does not get a link" already
  says.

The general lesson for the next key: passing `ViewPreference`'s test says a preference **can** live
there, never that the choice is worth offering. A setting that mostly exists so a default can be
wrong is a default that should be right.

Removal needed no migration in the other direction either — a value left behind in a stored blob is
simply never read again, which `ViewPreference::KEYS`' own docblock promises.
