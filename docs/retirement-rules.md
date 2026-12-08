# Retirement planner rules

The load-bearing reasoning behind `/retirement` and its three tabs, `app/Services/Retirement*`,
`app/Enums/{RiskProfile,LifeStage,SpendTreatment}.php`, `resources/js/retirement-chart.js` and
`resources/js/retirement-spend.js`. **Read this before changing any retirement screen or service** —
each rule below records an implementation that was tried, or a failure that was measured.

---

## The affine-basis rule

A retirement balance path is **exactly affine in the monthly contribution `C` and the annual spend
`W` at once**:

```
balance(t) = a[t] + C·b[t] − W·d[t]
```

`a` is the current balances plus fixed employer match compounding; `b` is the contribution annuity
per $1/mo; `d` is the withdrawal annuity per $1/yr, and is **zero before the retirement year**. A
fourth series, `k`, rides alongside without appearing in that line: it is what $1 held at the
retirement date is worth in year `t`, and it exists to run the identity *backwards* — see the
required-pot rule.

This is what makes *two* live sliders affordable. `RetirementAxis` therefore does not sample its
answer the way `PaymentAxis` does — a debt payoff has no closed form and needs a real simulation at
every one of 64 payments, whereas one call to `RetirementProjector::basis()` yields a handful of
short arrays per course and the browser composes any point on either axis exactly. Nothing is
interpolated and nothing round-trips.

The identity survives the drawdown recurrence, inflation-grown spend, fixed allocation weights and
**every milestone kind**. It breaks under an IRS contribution cap, which this app does not model.

**`basis()` walks month by month; it no longer evaluates a closed form.** It used to compose two
annuity formulas and a growing-annuity factor with a removable singularity in it. None of those can
express a rate that changes at 60, a fraction of one account moving into another, or a pension
starting at 67 — so when milestones landed, the closed forms went. A walk expresses all of it and
stays exactly affine while doing it, because every step it takes is an affine map: scale by
`(1+r)`, add a constant, move a fraction. The cost is about 720 months by a handful of accounts per
course, pure float work with no queries behind it, and
`RetirementDrawdownTest::test_an_empty_timeline_reproduces_the_closed_form` is what says the trade
cost nothing. One subtlety the old form got right by care is now right by construction: the
accumulation pair is picked up at *exactly* the retirement month rather than at the nearest year
boundary, because the walk simply arrives there — and `basis()` now **returns** that pair rather than
only passing through it, because the health score's numerator is that moment.

**What a milestone handler may and may not do follows directly.** It may scale, move a fraction,
add a constant, or set a rate. It may not clamp, take a `min`/`max` of two state values, or branch
on a balance. That is why a reallocation is a **percentage** and not a dollar figure — a dollar
figure has to be clamped against what the account actually holds, which depends on the contribution
slider, and `min()` is not affine. The full ledger:

| Effect | Affine? |
|---|---|
| A time-varying per-account return, drawdown return, employer match or contribution weight | yes |
| Moving a **percentage** of one account into another | yes |
| A one-off dollar amount in or out | yes — a constant, folds into `a[]` |
| Recurring income from a date | yes — a constant series |
| Spend × a share from a date | yes — scales `d[]` |
| Moving a **fixed dollar amount** *clamped* by the balance | **no** — `min()` |
| Withdrawing pro-rata across accounts by balance | **no** — a ratio of C-dependent terms |
| An IRS contribution cap; a milestone triggered by a balance | **no** |

Three consequences worth knowing before touching any of it:

- **The clamp at zero is deliberately not in the coefficients.** `max(0, x)` is not affine, and
  folding it in would destroy the identity. It lives in the two places that compose — 
  `RetirementAxis::compose()` on the server, `compose()` in `retirement-chart.js` in the browser —
  one line each, alongside the depletion crossing it implies.
- **The expression is evaluated in two places, and that is the cost.**
  `tests/Unit/RetirementDrawdownTest.php` is what stands between the shortcut and a silently wrong
  chart: it pins `basis()` against a direct month-by-month `simulate()` walk at sixteen slider
  positions across every year of a fifty-year horizon, plus the zero-rate, already-retired and
  growth-equals-return singularity branches, **and a run with every milestone kind in play at once,
  two of them stacked on one account**. If anyone adds a rule the line cannot express, that
  test fails loudly rather than the chart going quietly wrong — and this module must then stop
  composing and start asking.
  The two walks stay separate on purpose. `simulate()` walks *money*, `basis()` walks
  *coefficients*, and neither is derived from the other, because a guard test proves nothing when
  the thing it checks against came from the same expression. What they share is
  `App\Retirement\ProjectionState` and every milestone handler: a handler only ever performs affine
  operations, and those degenerate to plain money the moment the `b` coefficients are left at zero.
  So a milestone kind is written **once** and both walks obey it — which is what stops the timed
  half of the engine being a second copy of the rules rather than a second copy of the arithmetic.
  `simulate()` still has no production caller and exists to be that oracle.
- **The chart's y scale follows the lines and the target, never the band's upper edge.** Compounding
  is why: an aggressive profile's best case runs 4.5 points above its middle, and over fifty years
  that is not a wider ribbon but a different order of magnitude — **$150M against $2.5M, measured in
  a browser**. Letting it set the scale flattened every curve the page exists to show into one line
  along the axis. The band is clipped to the plot instead. And it follows the lines **over the span
  drawn**, not the whole horizon (see the stage rule): with the saving years in view, a course still
  growing after retirement would otherwise set the top from a year that is not on screen.

## The required-pot rule

**Retirement health is measured against the pot the drawdown needs, never against a number the user
typed.** `RetirementProjector::project()` used to score `projected_total / target_amount`, where
`target_amount` was a required column the situation form defaulted to a hard-coded `1000000` and
nothing in the planner ever revised. That is a fact about a text box, and the failure it produced
was visible on one screen: a pot could clear the typed target, be declared **200% healthy and on
track**, and three inches lower the comparison table's *Money lasts until* cell — drawn from
`RetirementAxis::compose()`, the honest engine — would say it ran dry at 71. The score could not see
the spend figure, the drawdown, the horizon or a single milestone, because it never ran the walk.

The replacement is `App\Support\RetirementOutlook`, and every figure in it falls out of the affine
basis in one pass. With `T` the last horizon index:

```
ending balance    E  = a[T] + C·b[T] − W·d[T]
projected pot     P  = a_at_retirement + C·b_at_retirement
required pot      P* = P − E/k[T]
required monthly  C* = C − E/b[T]
sustainable spend W* = W + E/d[T]
```

`k` is the **fourth coefficient**, added for this: what $1 held at the retirement date is worth in
year `t` — zero before the date, 1.0 at the merge, carried by the drawdown rate after. It is the
exchange rate that converts a shortfall measured at the horizon back into a target at the retirement
date, and it needs no handling in `credit()` or `moveFraction()` because a constant belongs to `a`
and after the merge there is only one pot; `setRate()` reaches it through the rate it multiplies by.

The three inverses are **one statement pulled through three levers** — each says what it would take
for `E` to land on zero — which is why they can never disagree, and why the Outlook card can offer
*"contribute $740/mo more, or plan to spend $1,100/mo less"* without computing anything twice. Two
of them can be absent, and both absences are real rather than defensive: `b[T]` is zero once the
retirement date has passed (no contributing months left to spread a shortfall over — the case
`retirement-age-reached` owns), and `d[T]` is zero when nothing is ever withdrawn, where no spend is
unsustainable.

**The depletion index outranks the ratio when they disagree.** `E` is read straight from the
coefficients and so carries no clamp at zero — `max(0, …)` is not affine and never entered the basis
— so a path that dips under and is revived by a pension starting later reads `E ≥ 0` while the drawn
balances hit zero on the way. The balances are what the reader sees, so depletion decides the
*status* and the ratio only sizes it: `status()` demotes a depleting plan out of `on_track`
unconditionally. That demotion is what makes the original defect **structurally unreachable** rather
than merely unlikely.

`basis()` now also returns the pot at the **exact retirement month** as its own `(a, b)` pair, and
`compose()` reads it instead of the nearest year boundary. It had to: that quantity is now the
numerator of the health score as well as the comparison table's *Pot at retirement*, and a
retirement date is rarely a January, so the badge and the table would have been quoting two pots up
to six months apart on one screen. `simulate()` had always captured the moment exactly; the pair is
what lets `basis()` and the browser say the same thing.

**A null spend is not a zero spend**, the same distinction `retirement_spend_monthly`'s nullability
draws. Every inverse above collapses to zero when nobody has said what retirement costs — a pot
nobody draws on needs to be worth nothing — and zero is a *wrong* answer rather than a missing one:
it would print "needs $0" and score every plan at 200%. So `RetirementOutlook` carries them as null
and the status is `unknown`, and the Outlook card says what it is waiting for instead of inventing a
figure. `retirement-spend-unset` is the nudge that owns that state.

`retirement-pot-depletes` **stays a rule of its own** now that the score reads the drawdown too. The
score says how far short the pot lands; the rule names the year the money is gone and the age the
reader will be, which is what makes anyone act. They are the same finding at two volumes and can no
longer contradict each other. `retirement-no-target` was **retired** in the same change: it fired
only on `target_amount == 0`, which the form's `gt:0` rule made unreachable, and the question it
guarded is now exactly `retirement-spend-unset`.

## The derived-target rule

`retirement_plans.target_amount` is **nullable, and null is the ordinary state**: it means *work it
out from what I plan to spend*, and a value means *this is my own figure*. That is the shape
`retirement_spend_monthly` already had on the same table, which is why there is no provenance column
— **null is the provenance**. Adding a `target_derivation` blob beside `spend_derivation` was
considered and is unnecessary: unlike the spend worksheet there is nothing for the user to revise,
because the target is a pure function of figures they have already given.

There is deliberately **no target wizard**, and the reason is that the wizard already exists.
`RetirementSpendEstimator` walks the user's own budget groups, seeds from tracked actuals, and zeroes
a group funding a debt that clears before retirement. The target is a function of what that
produces, so a second wizard would re-walk the same ground to ask nothing new. The interaction is a
recommendation instead: the field renders **blank with the figure as a placeholder**, and an
override is cleared by a second submit on the same form (`target_source=derived`).

Blank rather than pre-filled is the load-bearing part. A field pre-filled with the recommendation is
posted back by anyone who opened the form to change their birth date, which would silently freeze
the derivation into an override that no longer tracks their spending — the exact drift the column
had before, re-introduced through the fix for it.

**An override is taken at face value rather than clamped to the required pot.** Someone whose
adviser handed them a number wants to track against that number, and quietly substituting a
different one would make the percentage answer a question they did not ask. Nothing is lost by
obliging them, because the two honest signals are unconditional: the required pot is printed beside
the score whatever the target says, and the depletion demotion above holds however flattering the
ratio. A reader can set a target of $1 and still cannot be told they are fine.

**An override that undercuts the required pot is still honored in the score, but never hidden from
view.** The chart's dashed line used to be the one figure — the override when set, the required pot
otherwise — so a low target made the true bar disappear from the one visualization built to show
whether the balance clears it. It now draws both whenever they differ
(`App\Services\RetirementAxis::build()`'s `required_pot` key, `.viz-target-secondary` in
`retirement-chart.js`), and the Outlook card and dashboard widget carry the same pairing in text. The
ratio and the status keep reading exactly as documented above; this only makes sure the honest number
is never off-screen when the user's own is.

The migration **cleared every existing value**, and that is the change rather than a side effect of
it. The column had no nullable state, so every stored figure was the form's hard-coded default, the
factory's random one or the seeder's `1500000` — leaving them would leave every user measured
against the unsourced number the derivation exists to replace.

## The allocation rule

A retirement account states **what it holds** — a stocks/bonds/cash split — and the return follows
from it. `retirement_accounts.allocation` is that split as JSON behind `App\Support\PortfolioAllocation`;
`expected_return_pct` is nullable, and **null means "work it out from the mix"**. Same shape as
`target_amount` and `retirement_spend_monthly` on the plan, and for the same reason: null is the
provenance, so no second column records which of the two the user meant.

**Three coarse classes, not holdings, and the reason is what the app can honestly find out.** Full
holdings means a ticker list and then a price feed, and that path fails hardest on exactly the
accounts that most need it: a workplace plan's menu is usually collective investment trusts, which
have no ticker and publish no holdings at all, so the one input a lookup needs is the one input
those accounts cannot supply. A three-way split is answerable in one sitting by every kind of
holder there is — an ETF owner knows it, a fund fact sheet states it, a hundred individual shares is
100/0/0, a target-date fund publishes its glide path. The ROADMAP left this metric open on purpose
and this is the answer to it.

**Percentages, never dollars**, which is the affine-basis rule and not a UI preference. A
dollar-denominated allocation must be clamped against what the account holds that month, which
depends on the contribution slider, and `min()` is not affine. This is the same constraint that
makes `AllocationShift` move a share.

**The numbers are bundled, dated and cited — never fetched.** `App\Enums\AssetClass` carries a
return and a σ per class; `App\Support\MarketAssumptions` carries the blend, the correlation, the
as-of date and the sourcing note. These are long-horizon assumptions rather than prices: they move
slower than the release cadence, so a yearly bump in a release commit is the mechanism and a
scheduled fetch is not. Weigh what a feed would cost before proposing one — **the app owns no
outbound HTTP integration at all**, so it would be the first: a client, a scheduler that does not
exist yet, a key, a timeout and retry policy, a failure mode on a page that must always render, and
a fixture convention the test suite has never needed. Stating our own cited assumption also avoids
redistributing a vendor's published forecast. The consequence to accept is that the figures go stale
silently, which is what `asOf()` is for.

### The presets were never three risk levels

`RiskProfile` used to carry four tables — `expectedReturn()` 4.5/6.5/8.5, `volatility()` 6/10/15,
`postRetirementReturn()` 3.5/4.5/5.5, `spread()` 2/3/4.5 — and this section used to argue that they
must stay the authority, with `allocation()` merely *calibrated* to them, because "a formula that
got the ratio wrong would be wrong quietly". All four are gone as of 2026-08-31. **A preset now
states one thing: how far off the middle of a glide path it sits.** Everything else blends from the
mix that path yields at the user's own distance from retiring.

Why, in the order it was found:

**None of the numbers was ever sourced.** The returns, spreads and drawdown returns entered on
2026-08-19 (`efdad40`) as bare `match` arms with one-line docblocks, inside a ~1,500-word commit
message that never mentions them. σ followed on 2026-08-28 (`cb4867d`), pegged at ≈3.3× the spreads.
When `AssetClass` and `allocation()` arrived on 2026-08-31 (`335e9c8`) they were solved *backwards*
to reproduce the returns — exactly to the penny, `0.15·9 + 0.60·4 + 0.25·3 = 4.50`, which is the
signature of solving backwards rather than of reading a return off a mix. A repo-wide grep for
Vanguard, Fidelity, Schwab, Morningstar, Damodaran, Shiller or "capital market assumption" returned
**zero hits**, while this document and `MarketAssumptions` both used the word *cited*. The
`postRetirementReturn()` table was exactly the accumulation returns minus 1, 2 and 3, despite its
docblock insisting it was "separately stated rather than derived by subtracting a fixed glide".

**The calibration had already reported the problem, and it was read as a curiosity rather than as
the finding.** It could not fit all three presets to any single asset-class table: solving Aggressive
(8.5%, "mostly stocks") and Moderate (6.5%, "a balanced mix") together forces a bond return below the
cash return, and σ fitted only to about a third of a point. The old text concluded "they were three
independent judgments, never points on one curve." They were points on a curve — just not a *risk*
curve.

**Held against published guidance the three mixes are three points on one glide path:**

| Preset | Old fixed mix | What it actually was |
|---|---|---|
| Aggressive | 90/10/0 | Vanguard's target-date path **at age 25** |
| Moderate | 50/50/0 | the same path **at age 65** |
| Conservative | 15/60/25 | roughly Schwab's advice for **age 80+** |

Which is why "Moderate" read as far too conservative for anyone still working: it was a
sixty-five-year-old's portfolio, handed to every user at every age. Nothing in the app read
`birth_date` to influence an allocation — `RiskProfile`'s methods were bare `match ($this)` and could
not see one.

The refusal to blend was sound *while the mixes were fitted to the returns*, since blending an
unvalidated mix would have been circular. It became void the moment the mixes were the sourced half
and the returns the derivation. That direction is the whole change.

### The glide path

`App\Support\Glidepath` states the path once; `RiskProfile` says only how far off it to sit.
`MarketAssumptions` blends the result into a return and a σ. **One stated fact, four derived
answers.**

```
equity(y):  piecewise linear through (25, 90), (0, 50), (-7, 30), clamped flat outside
cash(y):    piecewise linear through (5, 0),  (0, 10), (-7, 20), clamped flat outside
bonds(y):   100 - equity - cash
```

**Keyed on years-to-retirement, never on age**, because `target_retirement_age` is a field and a path
keyed on age silently assumes everyone stops at 65. Note `Glidepath::yearsToRetirement()` is
deliberately *not* `RetirementProjector::monthsToRetirement()/12`: that floors at zero, and the
descent continues seven years past the date.

**Cash is keyed to the horizon rather than to the equity share**, and that is a reason rather than a
curve fit — cash is a near-term spending buffer, so it appears only once withdrawals are within about
five years. The consequence worth noticing: a *young* conservative investor holds bonds, not cash.

**Tiers shift the whole path by ±18 points of equity** (`Glidepath::TIER_SHIFT`), clamped to
[0, 100]. Eighteen rather than a rounder fifteen was **measured**: at ±15 with a 95 cap the top two
presets landed 0.25 points of return apart at long horizons, so switching from Moderate to Aggressive
at thirty did visibly nothing. ±18 gives a uniform **0.90-point** gap at every horizon, breaking only
on the far plateau where Aggressive clamps at 100/0/0 — which is Fidelity's own most aggressive
target mix, so the clamp lands on a real published portfolio.

| Horizon | Conservative | Moderate | Aggressive | Blended from |
|---|---|---|---|---|
| 25+ yrs out | 72/28/0 · 7.60% | **90/10/0 · 8.50%** | 100/0/0 · 9.00% | Vanguard 90% equity at 25; Fidelity "Most Aggressive" 100/0/0 |
| 10 yrs out | 48/52/0 · 6.40% | 66/34/0 · 7.30% | 84/16/0 · 8.20% | Vanguard 2030 fund ≈63% equity |
| At retirement | 32/58/10 · 5.50% | **50/40/10 · 6.40%** | 68/22/10 · 7.30% | Vanguard 50% at 65; Fidelity "Balanced" 50/40/10; Schwab 60-69 60/35/5 |
| 7+ yrs past | 12/68/20 · 4.40% | 30/50/20 · 5.30% | 48/32/20 · 6.20% | Vanguard landing 30% at 72; Schwab 80+ 20/50/30 |

`GlidepathTest` pins that table, and separately pins the *shape* — equity monotone non-increasing,
tiers ordered at every horizon, shares non-negative and summing to 100. The shape tests are the ones
that catch a mistake; the table test catches a change of mind.

**The landing point is a preset's post-retirement mix**, which is what replaced the deleted
`postRetirementReturn()` table. It is horizon-free — seven years past retirement wherever that falls
— so only the accumulation half of a preset glides.

**A strategy's drawdown does not inherit the situation's**, deliberately. A strategy is a whole
investment proposal, and half-inheriting one — this strategy's accumulation mix with the situation's
drawdown mix — would describe a plan nobody stated.

**What this makes visible: Conservative for a 30-year-old is 72% shares.** That is what every glide
path says, but a label reading "Conservative — 72/28/0" with no context reads as a bug, so the
horizon appears beside the mix everywhere a preset is shown — "at your age today" on the strategy
card, and the picker's help text saying the figures move as retirement nears.

**Existing preset strategies re-rate, and that is the point rather than a side effect.** A Moderate
strategy held by a 35-year-old moves from 6.5% to 8.5% and σ 10 to 15. Applied *accounts* do not
move: an applied preset wrote a stored mix, and a stored fact is never rewritten.

**`volatilityForReturn()` is a solve now, not a curve.** Its three anchors *were* the two deleted
tables. It finds the mix earning a given return — closed form, since return is linear in the weights
— and answers that mix's own σ. Both ends fall out of the asset table rather than being clamped by
hand, which retires the clamp-versus-extrapolate argument entirely: nothing reachable earns more than
all-stocks or less than all-cash. **σ is not monotone in return at the low end**, because a small
share sleeve genuinely lowers a bond portfolio's variance; that is the efficient frontier, and
`MarketAssumptionsTest` pins it so the next reader meets it as a property rather than as a bug.

**One resolver, one read site.** `RetirementAccount::resolvedReturn()` is the only place either
column is read — `ProjectionState::seed()`, `valueAt()`, `blendedReturn()` and the Monte Carlo
fingerprint all go through it — so the two can never be resolved two ways. **A stored rate wins over
a stated mix**, and that order is what makes the whole change a no-op for existing users: everyone
already has a rate, so nothing re-rates until they state a mix instead. The migration deliberately
does *not* clear the existing values, which is where it parts company with the derived-target
migration it otherwise copies; those values were a form default nobody had revised, these are the
only investment fact the app has ever asked for.

**A strategy states a mix too, and so does the drawdown.** `retirement_strategies.allocation` is
the same column with the same meaning, and it is what replaced that table's `spread()`; the
resolution order is `RetirementStrategy`'s own getters, mirroring `resolvedReturn()`'s — **a stored
rate wins over a stated mix** on the return, while the σ has no competing input and reads the mix
first. `retirement_strategies.post_retirement_allocation` and
`retirement_plans.post_retirement_allocation` do the same job for the pot after retirement, which is
one allocation rather than one per account because the accounts merge into a single pot at the
retirement date. The full table is under the Monte Carlo rule. A **preset** carries neither: its mix
lives in `RiskProfile::allocation()` and `RetirementStrategyController` nulls both columns for one,
so a stored mix can never outrank a preset's calibrated σ.

The **form** half of all three columns is `App\Http\Controllers\Concerns\ValidatesAllocations` —
the rule, the sum check and the blank-means-null pass, shared once there were three of them. Two
defects were fixed in the extraction and both had been reachable from the account modal: three
blanks were rejected as "must add up to 100%" (a non-empty array summing to zero, which the sum
check and the normaliser beside it read differently), and a share left empty was refused outright by
a bare `numeric` rule, so 60/40 with cash blank could not be saved. `allocationStated()` is now the
one definition of "nobody answered", read by both.

`resolvedVolatility()` is the σ half. A stated mix answers directly; anything else falls back to
`RiskProfile::volatilityForReturn()`, exactly as every account did before. On the Overview,
`RetirementProjector::blendedAllocation()` reads the whole portfolio as one mix and is **null unless
every account states one** — all-or-nothing rather than best effort, because a portfolio half
described and half assumed is not one anybody can reason about: calling the silent accounts cash
understates the risk, and dropping them from the weighting overstates it. The *drawdown* σ stays on
the curve either way, since a mix describes how the money is invested now and says nothing about
what it moves to at retirement.

**The field renders blank with the derived figure as a placeholder, and is never pre-filled.** This
is inherited directly from the derived-target rule, whose measured failure it would otherwise
repeat: anyone opening the form to change a balance would post the pre-filled figure back and
silently freeze the derivation into an override. It also retires the hardcoded `value="7"` the
modal used to hand every new account — the app stating a fantasy before the user had typed anything.

**Applying a preset now writes the mix and clears the override**, rather than writing a flat rate
onto every account. The projection lands where it always did, because the mix blends to the rate the
preset has always quoted, but the account now records what it is *meant to hold*. Clearing the
override is not optional: leave it and it keeps winning, and the strategy appears applied while
changing nothing. `RetirementStrategyTest::test_applying_writes_the_strategy_onto_the_accounts`
pins all three halves.

That is what lets the `Rebalance` follow-up **compare rather than ask** — the payoff the ROADMAP
predicted. When every account it touches states a mix, the item says what to move it from and to;
when any of them does not, the old wording stands, because the app is back to knowing only what it
assumes and the refusal it made then is still the right one. Note the enactment is built *before*
the applier writes, which is what lets the sentence quote the mix being left behind.

**The alert is a ceiling argument, and it is made twice.** `RetirementReturnOptimisticRule` is the
mirror of `retirement-return-unset` — a zero makes every figure too low, an unreachable rate makes
every figure too high, and the second is worse because nothing on the page looks wrong. The claim is
not "that seems high", which is taste; it is that **no mix of the three classes reaches it**, since
stocks are the highest of the three. That footing matters: the catalog lists and rejects a rule of
this family, 4.15 `implausible-history`, for lacking exactly it. The second reason 4.15 was rejected
was that "there is no moment where the user is looking at the number" — here there is, and
`resources/js/return-check.js` is that moment, saying the same thing live in the account modal. One
key with branching severity rather than two keys, per the catalog's own note on 2.2: above the
ceiling is a Warning, between the Aggressive preset and the ceiling is Info, because holding nothing
but shares for forty years is a real position rather than an impossible one.

**`max:30` on the field deliberately did not move.** Tightening it to the ceiling would reject
figures already saved and refuse a deliberate override, and an override is a legitimate thing to
want. The check and the rule persuade; validation stays a bound rather than an opinion. What
validation *does* now refuse is an account stating **neither** a rate nor a mix, which would project
flat and silently understate everything.

One asymmetry worth keeping straight: the allocation sum is **enforced on the form and normalized on
read**. Normalizing is the right degrade for a blob already on disk — an old rounding must not make
a projection throw — and the wrong response to a form, where silently rescaling would tell somebody
60/30/20 was accepted as entered.

## The strategies rule

`retirement_strategies` is **one level, not two**, exactly as `debt_plans` is: named, reusable, N
compared at once, with `retirement_plans` as the implicit scenario. There is no
`retirement_scenarios` table and there should not be one.

This rule used to go on to say that a strategy is *only* a set of scalar assumptions, so there is
deliberately no `retirement_strategy_actions` table and debt's registry machinery has nothing to
model here. **That was true of a planner with no notion of time, and it is no longer true**; see the
milestone rule below. What is worth keeping from it is the reason the new table is not named that:
what grew an ordered list is the **situation**, not the strategy. A strategy may extend the
situation's timeline, and that is a different claim from a strategy being an action list.

There is also **no active-strategy pointer**. `applied_at` plus `RetirementStrategyApplier` is the
mechanism, for the reason the debt plans rule gives: a pointer lets the chosen strategy and the real
records drift apart while the page insists they agree. Applying collapses the difference, and the
strategy stays live, editable and in the comparison afterwards.

**Editing an applied strategy never touches `applied_at`**, which used to leave the "Applied" badge
claiming a match no matter how far the strategy had since diverged — including a full rename. The
fix is not a live comparison against the accounts: a preset's mix is resolved from the glide path at
the strategy's horizon, which moves every month with zero edits, so diffing against live account
state would flag drift for everyone, constantly, for reasons that have nothing to do with editing.
Instead `applied_snapshot` (json) freezes the strategy's own **applied fields** — `risk_profile`,
`expected_return_pct`, `allocation`, `retirement_age`, `monthly_contribution`, exactly what
`appliedFields()` returns and exactly what the applier writes — at the moment `apply()` runs, and
`RetirementStrategy::driftedSinceApplied()` compares the strategy's current columns against that
snapshot rather than against anything live. `name`, `note` and the post-retirement columns are
deliberately excluded: the first two are identity/metadata that were never written anywhere, and
`retirement_accounts` has no post-retirement columns at all, so there is nothing for those to have
ever matched. A strategy applied before this existed has no snapshot yet and reads as matching until
its next apply captures one. The existing Apply button already stays visible and repeatable after
applying, so re-applying is the flow that clears drift — no new button.

Applying also writes **follow-ups** — a contribution written onto an account is not a contribution
payroll has been told about, so `App\Enactment\RetirementEnactment` turns each change into
something the reader can go and do and tick off. Two of the four things a strategy changes emit
nothing (the retirement age is a plan rather than an errand; milestones are dated intentions at a
different grain), and the contribution wording forks on `category_id` alone, since a pre-tax
deduction never touches the budget. Nothing computes from a tick. See `docs/enactment-rules.md`.

**Every nullable column means "inherit"** — from the situation, or from the risk profile. That is
resolved in exactly one place, the model's own getters (`expectedReturn()`, `spread()`,
`postRetirementReturn()`, `retirementAge()`, `suggestedContribution()`), so no consumer re-derives
it. A strategy that states nothing changes nothing, which is why `preview()` can be empty and the
page offers no Apply button rather than one that would do nothing.

One judgment worth naming: **a preset does state one mix, so applying Moderate writes the same
allocation onto every account.** That flattens a portfolio holding an aggressive 401(k) beside a
conservative bond fund, and it is the honest reading — "I have moved everything to a moderate mix"
is what choosing a risk profile and applying it means. It is not silent: every account that changes
is one line in the preview.

Which mix it writes is read at the horizon *the strategy* implies, not the situation's — a strategy
retiring at 62 sits three years further along the glide path than the page's own default, and
`RetirementStrategyApplier::presetMix()` resolves that once and hands it to both the write and the
follow-up sentences, so the two cannot describe different moves.

`RiskProfile` is **no longer a table of rates at all**: it states an equity shift and nothing else,
and every figure blends from the glide path. See "The presets were never three risk levels" under
the allocation rule. `Custom` returns null from it and defers to the strategy's own columns, and a
preset **discards** anything typed into those columns — including both allocation columns — rather
than storing it where nothing would ever read it.

**A Custom strategy's own mix and/or rate are applied too**, resolved the same order
`expectedReturn()` and `RetirementAxis::courses()` already use — `$strategy->mix ?? presetMix(...)`
— with a stated rate written as the account's override, the same precedence
`RetirementAccount::resolvedReturn()` gives a typed rate over a stated mix. This used to be a real
bug: `apply()`/`preview()` resolved a mix only through `presetMix()`, which is `null` by design for
Custom, so a Custom strategy's mix (or rate) was silently never written anywhere — applying one
moved only the age, the contribution and the milestones. Fixed 2026-09; a preset never has a stored
mix or rate of its own (discarded above), so this changed nothing for a preset. It also means a
Custom strategy stating a mix now earns a rebalance follow-up the same way a preset does —
`RetirementEnactment::rebalance()`'s guard is keyed on whether a mix was actually resolved, not on
the risk profile, so only a **bare** Custom rate (no mix at all) still emits nothing, on the same
reasoning as before: that is the reader restating an assumption, not a stated allocation.

## The milestone rule

A **milestone** is a dated, typed change to the trajectory: shift 40% of the 401(k) into bonds at
60, take Social Security at 67, sell the house in 2038, spend 15% less from 75. One class in
`app/Retirement/Milestones/` plus one line in `MilestoneRegistry::TYPES` — the idiom
`WidgetRegistry`, `GuidanceRegistry`, `ViewPreference` and `ActionRegistry` already share, including
its two standing rules. **Never remove a key from `TYPES`** (a stored row would fatal on the
unguarded lookup; filter in `available()`), and an unknown type or a missing account **degrades
quietly** rather than throwing.

**This is the timed model `App\DebtPlanning` deferred**, not a copy of it. Every `DebtPlanAction`
applies at month 0 and its own docblock records that timed events "want an `$events` parameter and
are deliberately not here yet". A retirement trajectory is nothing *but* timing, so the two
registries are siblings: the shape is copied deliberately and none of the code is, because the
domain object differs — a milestone mutates `ProjectionState`, a debt action reshapes a
`Collection<DebtAccount>` — and the timing is the whole of the difference.

**Ownership is `strategy_id`, and it is the whole design.** Null means the row belongs to the
situation: a *fact*, inherited by **every** course including the current one. Non-null means a
*proposal*, seen only by that strategy's series, layered on the situation's. That is the spend
rule's reasoning applied to a list instead of a scalar — a pension you will draw is true whichever
way you invest, and leaving it off the strategies would make the comparison between them dishonest,
exactly as a per-strategy spend figure would.

**There is one thing that must stay a percentage.** An allocation shift moves a *share* of an
account, never a dollar figure, and the reason is the affine-basis rule above rather than a UI
preference. It also pays for itself twice: it is how a glidepath is actually stated, and it is why
there is no `narrate()` walk here. A debt plan has to narrate its actions against running balances
because three $2,000 lump sums on a $2,000 card otherwise all read alike; a percentage means the
same thing wherever it lands, so `Milestone::summary()` takes the *stored* accounts and the
action-narration rule's whole failure mode never arises.

**Applying a strategy re-parents its milestones rather than writing anything, and this is the one
place the retirement applier diverges from `DebtPlanApplier`.** A debt plan's actions have to be
written onto the debts because `DebtPayoffCalculator` cannot see a plan — and because the write
happens at month 0 while the actions stay on the plan, an applied debt plan projects its own moves a
second time and carries a caution line saying so. Nothing here needs writing: a milestone dated 2040
has no effect to commit today, and one dated in the past already fires on the first month of every
projection. So `strategy_id` becomes null, every course inherits the row from the situation, and
there is **no double-application to warn about** — after applying, the strategy sees exactly the
timeline it saw before, now by inheritance.

Two kinds where the boundary needed a decision. `IncomeStream` and `SpendChange` bite only in the
drawdown phase, because the model tracks contributions and withdrawals rather than income; one dated
earlier stands ready and takes effect on the retirement date, and `notices()` says so rather than
leaving the reader to wonder at a flat curve. And `AllocationShift` does nothing after retirement —
the accounts have merged — so `ReturnChange` exists as a fifth kind to say "I moved to something
safer at 75" on that side of the line, with the shift's own `notices()` pointing at it. Without that
fifth kind a post-retirement risk change is simply unsayable, which is half of what the feature is
for.

**A contribution change is the second thing that must stay a percentage**, and for a different
reason than the shift. `ContributionChange` ("stop at 60 and coast", "half as much again once the
loan is gone") is a **multiplier on the slider's figure**, never an amount: the contribution is the
one quantity on the Overview the reader moves live, and "$800 a month from 50" would leave half the
trajectory deaf to the slider. A share composes with the handle — drag it to $1,000 and "150% from
50" means $1,500 from 50. It turns `ProjectionState::$contributionFactor`, absolute rather than
cumulative like `spendFactor`, and the walks read it as `b += weight × factor`: the factor does not
depend on C, so the identity holds (`RetirementDrawdownTest`'s oracle carries a raise, a cut and a
stop). It scales what each month **adds**, never `weights` — `credit()` splits an unnamed one-off by
those, and a stop that zeroed them would make a later inheritance vanish. **The employer match
follows a cut and ignores a raise** (`matchFactor()`, `min(1, factor)`): stopping your own
contribution stops the match that depends on it, while contributing more does not raise a match the
account states as a fixed figure. That is the one exception to "the match is a fact about the job",
and only downward. It bites only before retirement, and `notices()` says so of one dated after.
Like every milestone it is invisible to `project()` (see ROADMAP), so the Outlook's health score
does not yet see a stop — the pot figure beside it does.

`RetirementStrategy::postRetirementReturn()` and `RetirementAssumptions::forCurrentCourse()` both
decline to model a glide on the grounds of "inventing a glide they never asked for". **That
reasoning stands and is not contradicted here** — those two are about what to assume in the absence
of a statement. This is the mechanism by which the statement gets made.

## The timeline rule

When a milestone happens is `anchor` + `anchor_offset` (`App\Enums\MilestoneAnchor`), resolved by
`MilestoneContext::resolveMonth()` and ordered by `MilestoneTimeline`. Three anchors, and the third
is why the other two are not enough:

- `age` — the everyday spelling, and what most milestones use.
- `year` — for events that are genuinely calendar facts. A house sale is not rescheduled by
  deciding to retire early.
- `retirement` — an offset in years either side of the retirement date. **A strategy may move
  `retirement_age`**, and each series already carries its own `retirement_offset` because of it, so
  "shift to bonds when I retire" has to move with the course that says when that is. A stored year
  could not.

That anchor is the reason **a timeline is built per series, not once per page**: the same stored row
lands on a different month for a course that retires at 62 than for one that retires at 67. Building
it once would quietly pin every strategy to the situation's own date. `RetirementAxis::series()` is
where that happens, and it is also why the x-axis ticks dedupe on *(milestone, year)* rather than on
the milestone: a fact every course agrees about collapses to one neutral tick, while a
retirement-anchored one keeps a tick per course, tinted to that course's slot.

Resolution is floored at zero and dropped past the horizon. A date already behind the reader fires
on the **first month** of the projection, which is what makes the trajectory reflect a shift they
have already made rather than pretending it is pending; a date past the last year on the chart can
change nothing on it, so it is not carried. Ties within one month break on `sort_order` then id —
"sell the house" and "move the proceeds into bonds" are two milestones on one date, and doing them
the other way round moves nothing.

The column is `anchor_offset`, not `offset`, because `OFFSET` is reserved in MySQL 8, which CI runs.

## The spend rule

What retirement costs is **one figure on the situation, never one per strategy**. It is a fact about
the person; every strategy is compared against it. A per-strategy figure would make two strategies
differing only in their spend look like a comparison of investment approaches, which is the same
error the payment-axis rule guards against on the debt side.

**The figure is in today's money.** The reader states what retirement costs *at today's prices*;
`RetirementProjector` inflates it by `spend_growth_pct` to the retirement date
(`$toRetirement = (1+g)^(retireAt/12)`, folded into `basis()`'s `d[]` as well as `simulate()`'s
walk) and keeps compounding it month by month through retirement. That fact lived only in a code
comment inside `simulate()` for a long time, and the cost of leaving it there was exact: a marker in
*retirement-year* dollars ended up on the spend slider's today's-dollars axis, and the handle
defaulted to it, so one press of Save stored an already-inflated figure that the projector inflated
again — a 1.85× overstatement inherited by the required pot, the health score, the deficit line and
the depletion nudge. So the unit is now named on the control, in the readout, in the confirm modal
and in the nudge, and `RetirementAxisTest::test_the_spend_handle_defaults_to_todays_budget_when_unset`
is the pin.

**Storing a retirement-date figure instead was considered and rejected.** Three reasons, the first
decisive: strategies retire at **different ages**, and a today's-dollars figure re-inflates to each
course's own date, so one figure compares honestly across courses that stop at 62 and at 67 — the
same argument as "one figure on the situation, never one per strategy" above. A nominal figure also
goes silently stale the moment the retirement age or the rate is edited, where a real one is
invariant under both. And it would not take inflation out of the model anyway, since growth
continues *through* retirement; it would only remove the first leg.

Two ways to *arrive at* it, and **one writer** — `PUT /retirement/model`:

- **The vertical slider** is the fast answer. Committing from it *clears* any stored derivation —
  the figure no longer came from the worksheet, and a derivation that no longer explains the number
  beside it is worse than none. See the model-commit rule for why that clearing is exactly why the
  unified commit writes only the halves that moved.
- **The guided worksheet** is the way to answer it well, and additionally stores its working. It
  **stages rather than saves**: "Use this figure" pushes the planned column's sum onto the spend
  handle and parks the rows on the model form, and the same "Save these settings" that commits the
  contribution commits them. It had its own `PUT /retirement/spend/estimate` for a while, and that
  endpoint redirected — which reset the contribution handle and silently discarded whatever the
  reader had just placed there. That is the exact defect the unified commit exists to fix, surviving
  in a third door; deleting the endpoint is what makes "one curve, one commit" true rather than
  nearly true.

The staged rows arrive under the field names the worksheet already used, so the model endpoint
validates them with the rules the deleted one had. Two things follow from the fold, and both are
pinned:

- **A staged worksheet is a change to the spend half whatever the total does.** It rewrites the
  rows, the `built_at` date `retirement-spend-stale` reads, and the inflation rate — so a reader who
  only retyped the rate must not be told there is nothing to save.
- **A worksheet replaces the working; a bare handle move clears it.** They are two branches of one
  write, so the derivation is never left describing a figure it no longer explains, and the confirm
  modal's "that working is not kept" warning is suppressed on the branch that is in the middle of
  writing better working.

**The figure and its working are one write.** A bare $4,200 can only be replaced, never revised, and
cannot be aged — which is precisely what `retirement-spend-stale` needs. `spend_derivation` holds
the rows, the source and the source year, behind `App\Support\RetirementSpendDerivation`, which is
read-tolerant in the manner of `GuidanceSnapshot::fromArray()`: unknown keys dropped, a row saved
before the worksheet collapsed to one figure per group reading its old `monthly` key as the new
`planned` one — it is literally what the row cost when the user last looked at it, so it is the
right degrade rather than a migration — and a malformed blob reading as empty. **The stored total
is not trusted** — `total()` recomputes from the rows, and the endpoint ignores any posted total, so
a page that miscounts cannot write a figure its own rows disagree with. That rule is why the staged
figure and the posted `retirement_spend_monthly` can safely be the same number arriving twice: the
browser pushes the rows' sum onto the handle, and the server reads the rows anyway.

`RetirementSpendEstimator` seeds the worksheet from **three sources tried in order, and the order is
the point**: tracked actuals, then the budget, then the user's bare category groups at zero. Tracked
beats budgeted because a budget is an intention and retirement has to be planned against what really
happens. No data at all is **not a failure state** — the groups still carry the shape of a life's
spending, which is most of the work.

Three details that were wrong once each:

- **A partial year is scaled, not summed.** Three months of tracking is a quarter of a year, and
  reading it as an annual figure understates the need fourfold — the direction of error a retirement
  plan can least afford. It is scaled by the months that actually carry a figure, per group, because
  a group tracked for three months and one tracked for twelve are different rates that one
  denominator would flatten.
- **"Non-empty" is not the test for a source; it has to carry money.** `BudgetSummaryService`
  `COALESCE`s a missing budget to zero and so answers with *every* group, so an untouched budget
  year was briefly reported as the source of an estimate of nothing. That also means a group losing
  that fight is not shown at zero — it is dropped from `rows` entirely rather than lying about having
  a figure. `seed()`'s `other_groups` names exactly what was left out, and the worksheet's own
  "+ Add other spending group(s)" link (`resources/js/retirement-spend.js`) is the way back to it,
  offered on request rather than by default — the same restraint as the filter it is undoing.
- **A paragraph of suggestion text under every row is not a form anyone wants to read.** It is a
  small "?" badge beside the group name now, a hover/focus popover (native Bootstrap `Popover`, not
  the note-popover machinery — that one always renders an Edit button, which this has nothing to
  point at), present only on a row that actually carries a reason.

**Every row is one number: what to plan for, in today's dollars.** There is no per-row treatment —
inflation is not a per-category decision, it is the single `spend_growth_pct` rate the worksheet
grows every row by, entered once in a box at the top and applied alike to every row's "Then" preview.
That box is a second door onto `spend_growth_pct` — the same field `RetirementProjector` already
grows this figure by between now and retirement — not a second field, so committing the worksheet
writes it back onto the plan alongside the derivation, and editing it here or on the situation form
is the same edit. A row is changed by retyping its planned figure directly: $0 says a category goes
away, a bigger number says it grows beyond inflation. Two pre-fills are chosen for the user rather
than left at today's figure, and both rest on something already in the database rather than on a
guess about how people live: a group funding a debt that clears before the retirement year pre-fills
at $0, and a `Discretionary` group keeps today's figure but carries a reason to reconsider it.

**`spend_growth_pct` is cost-of-living inflation only — a uniform drift applied to every dollar,
never a stand-in for lifestyle change.** A deliberate shift in spending level (a raise, a lifestyle
upgrade, cutting back at a life stage) is a `spend_change` milestone instead — see the milestone
rule. The two are not the same knob and neither substitutes for the other: inflation runs
continuously in the background from today, a milestone is a dated, one-time step up or down layered
on top of it. Both the situation form and this worksheet's label call the field "Inflation" for
exactly this reason, after "Spending growth" was tried and read as an invitation to describe
lifestyle growth here.

That debt pre-fill uses `DebtPayoffCalculator::yearStartBalances()` — the **standalone** single-debt
amortization on the debt's own minimum payment, deliberately *not* the portfolio simulation. Tying
it to the debt advisor's current monthly amount would let one setting silently move a retirement
suggestion two screens away; and on its own minimum a debt clears at its latest plausible date, so a
$0 pre-fill here is one the real plan can only beat.

**Reading that series takes care.** It records a January balance for every year a debt survives and
then simply *stops*, so a payoff shows up as a recorded zero only when it lands in December. Looking
for the zero alone misses almost every real payoff; treating a missing year as cleared wrongly
clears every debt once the calculator's month cap runs out. Both cases are handled explicitly, and
the cap is checked rather than assumed.

## The model-commit rule

**The two sliders are one commit, because they draw one curve.** `PUT /retirement/model` writes the
contribution and the spend together, behind `#modelConfirmModal`, and the two forms it replaced are
the reason: each committed half the picture. Saving the contribution reloaded the page, which reset
the spend handle to the stored figure and silently discarded the other half of an exploration the
reader had just spent a minute on — and the reverse for the spend button. A reader drags both
handles until the curve looks right; committing has to mean *that curve*.

**Each half is written only if it actually changed, and that is a correctness rule rather than an
optimization.** Committing a spend clears `spend_derivation` — deliberately, per the spend rule — so
re-writing an unchanged spend would destroy the guided worksheet's working every time somebody
nudged only the contribution slider. That is the same class of silent loss the unified commit exists
to fix, arrived at from the other side, and
`RetirementSpendTest::test_a_commit_that_does_not_move_the_spend_keeps_the_derivation` is the pin.
The contribution half is skipped for a quieter reason: `spreadContribution()` hands its rounding
remainder to the last account, so re-splitting an unchanged total shuffles a cent between accounts
for nothing. `modelChanges()` is the **one** definition of "changed", read by the write and by its
preview, so the modal cannot describe a change the commit then declines to make.

**The confirm modal shows an unchanged half rather than hiding it.** The reader is confirming a
pair, and being told that the handle they did not move is not moving is what makes one button safe
to press; a half that silently vanished would leave them guessing which one they had committed. The
spend section also *names* the derivation it is about to clear, which the old direct-submit button
did silently. Confirm stays disabled until the preview says something would change.

`GET /retirement/model/preview` is fetched on every `show.bs.modal` rather than rendered with the
page, for the reason `#spendModal`'s seed is: both handles move client-side with no reload, so a
value baked in at page load is stale the moment either is dragged. The contribution rows come from
the same `RetirementStrategyApplier::spreadContribution()` call the write makes — the modal previews
the real arithmetic, not an approximation. The write itself is still an ordinary redirect/flash
POST: Confirm is a `form="modelForm"` submit, so there is exactly one writer for the pair.

The modal is **not** gated on having accounts, though the contribution field is: a user with no
retirement accounts still has a spend to commit, and `monthly_contribution` is `nullable` on both
endpoints for exactly that case.

### Pending, Reset, and the tag

Once the worksheet stages instead of saving (see the spend rule), the Overview **holds unsaved
work** — two handle positions and a dozen worksheet rows — and nothing on the page used to say so.
Three controls answer that, all from one flag:

- **Save and Reset are disabled together** whenever nothing is pending. A grayed pair is the page
  saying "this is what is stored" without spending a sentence on it. Both are `disabled` in the
  markup and enabled from the browser, which is the honest default: with JavaScript dead the sliders
  do not move either.
- **Reset** puts both handles back to `curve.contribution.selected` / `curve.spend.selected` — the
  positions `RetirementAxis` derived from the stored figures, which is what makes them the committed
  ones — and empties the staged container. It empties it *first*, because the chart answers
  `retirement:reset` by applying, which dispatches `retirement:change` straight back.
- **`beforeunload`** is armed while pending and stood down on submit. The rows used to be written
  the moment they were typed; now leaving discards them.

**Pending is decided by the same test `RetirementController::modelChanges()` applies** — third
occurrence of one rule, so the button, the confirm modal and the write cannot disagree about whether
there is anything to do. The committed figures are server-rendered onto `#modelForm` through
`Money::plain()` rather than read off the handles' opening positions: those agree *except* when
nothing has ever been saved for the spend, and that case has to read as pending, because saving
would write something. The attribute is **empty for null**, and `Number('')` is `0`, so the string is
tested before it is converted — reading it as a number would call an untouched page "against a
stored $0" and be wrong the moment a reader dragged the handle down to zero. That null baseline is
**promoted the first time Reset actually runs**: by then the handle is back at
`curve.spend.selected`, the same figure a Save would still write, so comparing against it rather
than against `null` forever is what lets Reset settle instead of leaving the pair — and
`beforeunload` — lit no matter how many times it is pressed. Harmless to do unconditionally on every
Reset, committed or not, since `RetirementAxis` renders a committed spend as an exact grid sample and
the promoted figure and the committed one already agree.

**The "Not saved yet" tag is shown by the staged worksheet, not by the spend differing from what is
stored**, and it sits under the spend slider with the link that fills it rather than up in the
button row. Dragging a handle plainly moves it; a modal with a submit button in it *feels* like a
save and is not one, and that gap is the only one worth a tag. A tag driven by the spend delta would
also appear when the reader had merely dragged, which is the state Save and Reset already announce.

### The four-event contract

`retirement-chart.js` owns the sliders, `retirement-model.js` owns the form, `retirement-spend.js`
owns the worksheet, and `retirement-simulation.js` owns the Run button. They meet at four
`CustomEvent`s on `document` — the delegation style the front-end rules already use — and never
reach into each other:

| Event | Dispatched by | Effect |
|---|---|---|
| `retirement:change` | chart, at the end of every `apply()` | model recomputes pending; simulation clears its fan |
| `retirement:set-spend` | worksheet | chart moves the spend handle |
| `retirement:reset` | model's Reset button | chart restores both handles; worksheet forgets its rows; simulation clears |
| `retirement:simulation` | the Run button | chart draws or clears the Monte Carlo fan |

The fourth is the odd one out and says something about the other three: it carries **values**
rather than a figure to compose, because a percentile fan is the one thing on this chart the browser
cannot work out for itself. See the Monte Carlo rule.

One consequence worth naming, because it is a loop waiting to happen: the chart answers
`retirement:simulation` with `draw()` and **not** `apply()`. `apply()` ends by dispatching
`retirement:change`, which is exactly what the simulation module treats as "a handle moved, clear
the fan" — so redrawing through it would have the chart clear the fan it was in the middle of
drawing. Relatedly, `retirement:change` fires once during the chart's own setup at the handles'
opening positions, which is how the simulation module learns where they are at all; it records the
figures without treating that first one as movement, or the button would open already stale.

`retirement:change` is **undebounced**, unlike the `aria-live` readout beside it: the Save button's
enabled state hangs off it, and a button that stays gray for 400ms after a drag reads as broken.

A pushed figure is **inserted as an exact sample** rather than snapped to the nearest one, which is
what `RetirementAxis::grid()` does with every figure it prints, and it is needed here twice over.
The rows are what gets stored, so a handle rounding $4,237.11 up to a $4,250 grid point would make
the confirm modal quote a figure the commit does not write. And a total *above* the axis top is
reachable for real by anyone already retired, where `top` is only 1.4× today's budget, so snapping
would silently clamp it; `slider.max` moves with the grid, since it was written once at bind time.
Composing is exact at any value — the basis is affine — so widening the grid costs nothing but the
point.

### The one thing the chart cannot show

`spend_growth_pct` lives **inside** the basis coefficients: `d[]` already carries the growth from
today to each year, so a rate the reader has changed in the worksheet but not yet committed cannot
be recomposed in the browser. Between "Use this figure" and "Save these settings" the handle holds
the new total while **the curve is still drawn at the saved rate**; the redirect after saving is
what puts it right. The pushed figure itself is unaffected, because worksheet rows are today's
dollars. The mitigation is that the confirm modal *names* the rate change rather than letting it
land silently. Fixing it properly means an endpoint that returns a fresh curve, which is a bigger
thing than the wart.

## The stage rule

`App\Enums\LifeStage` — `Accumulating`, `Approaching` (≤ 60 months out), `Retired` — **changes
emphasis, never structure**. The Overview keeps the same chart, the same two sliders and the same
cards in the same order; the stage decides which figure leads the Outlook row and how the drawdown
nudge is worded.

That is a deliberately weaker mechanism than a mode switch, and it is what stops the page having a
second layout nobody tests. Money going in is the whole story while there are decades left; money
coming out is the whole story once there are none. Asking one page to serve both at equal weight
makes it serve neither, and forking it into two screens makes one trajectory look like two.

**The stage also picks how much of the chart is drawn, and that is still emphasis.** The axis spans
today to life expectancy, so a thirty-year-old's chart spent most of its width on a drawdown forty
years off, and a course still growing after retirement set the y scale from those years and
flattened the ones their contribution moves. `retirement.chart_span` (`App\Enums\RetirementChartSpan`,
a view preference) is *For my stage*, *Saving years* or *Whole plan*, and the default resolves in the
browser from the stage the axis payload already carries: the saving years — to the latest retirement
across the drawn courses plus five, with a ten-year floor — until retired, then the whole plan. It
passes the test above because it is a **zoom, not a layout**: the same chart, the same sliders, the
same cards, and every figure on the page — the course table, the readout, both "makes it last"
ticks, the screen reader's sentence about when each course runs out — still reads the whole horizon;
only `draw()` is clipped (`visibleEnd()` in `retirement-chart.js`). The control is not rendered once
retired, since there are no saving years left to zoom to. It redraws with `draw()` rather than
`apply()`, the Monte Carlo fan's reason: an echoed `retirement:change` would clear a simulation the
reader just ran.

Sixty months is the boundary because that is roughly where the questions change hands. Further out,
a bad year is recoverable by carrying on; inside it, the balance on the day matters more than the
contribution — which is exactly when the spend slider stops being hypothetical.

The stage is derived from `RetirementProjector::monthsToRetirement()` **and nowhere else**: the
retirement date already has one derivation that the insurance needs analysis shares, and a second is
how the two come to disagree about the same birthday.

## The retirement-axis rule

`RetirementAxis` is the counterpart of `PaymentAxis` and named to match. Three of that class's four
load-bearing decisions carry over unchanged:

- **Every course is drawn at the same monthly figure.** A strategy's own suggested contribution is a
  *marker* on the axis, never a lock on its series — two curves at different contributions are not a
  comparison of strategies, they are a comparison of contributions.
- **Figures that get printed are inserted as exact samples**, so the slider only ever picks a point
  that was really computed.
- **The funding bands come from `PaymentCapacity`**, whose `blind()` state draws no bands at all
  rather than guessing.

**Two markers are live; every other tick is a standing figure the server placed.** "Makes the money
last" appears on both sliders, and each is a fact about the **opposing** handle — so each goes
quietly wrong the moment that handle moves, and neither is touched by the one beside it. The algebra
is why, substituting `ending` into `RetirementOutlook::from()`:

```
requiredContribution    = max(0, (W·d[last] − a[last]) / b[last])      ← C cancels entirely
sustainableSpendMonthly = max(0, (a[last] + C·b[last]) / d[last]) / 12 ← W cancels entirely
```

Both are closed forms over coefficients the payload already carries, so `retirement-chart.js`
recomputes and repositions them on every `apply()` rather than hiding them — the tick chases the
handle instead of vanishing, which is the page's whole feedback loop. This is a **third evaluator**
of arithmetic `RetirementOutlook` owns, on exactly the terms `compose()` already established, and it
is licensed by the two independence tests in `RetirementDrawdownTest`: an outlook change that broke
either cancellation fails there loudly rather than showing up as a tick drifting away from the curve
it points at.

**Each of the two is a threshold, so it is drawn as a region and not just a line.** A tick names the
boundary and says nothing about which side of it the handle is standing on, which is the only thing
the reader wants from it — so the losing side is shaded, and the shading slides with the opposing
handle exactly as the line does. Above the line on the spend axis, below it on the contribution
axis. The line and the region are **two elements** rather than one box grown in one direction, for a
reason specific to the contribution axis: `placeMark()` writes `style.left`, which *is* that
element's position, so a merged box could not extend leftward from it, and `layoutMarks()` both
sorts on that `left` and measures `firstElementChild`. The spend axis could merge and deliberately
does not — one structure, one code path, and the fill then outlives the line, which is what the
off-scale cases below need. The percentage is computed once and written to both in the same call;
that, rather than a shared constant, is what stops the edge and the fill drifting apart.

The two axes get **different color treatments, and that is not a style choice.** The spend track is
a bare groove, so a flat red fill there means exactly one thing. The contribution track already
carries the four funding bands and one of them — `unfunded` — *is* `--viz-bad`, so a wash would make
red mean two different things on one control and would turn the green "your budget covers this" band
olive underneath it. Diagonal stripes let the band read through the gaps. They span the marker
scale's full height rather than the 0.5rem groove, which is both where stripes get room to read as
stripes and the coordinate system already inset by half a thumb — the same one the ticks and the
band gradient share, so the region's edge lands on the tick.

**Off the axis, the two ends stop meaning the same thing, and they invert between the sliders.** A
shared "hide it" was right while these were lines and is wrong now that they bound a region:

| | boundary past the top | boundary at or below the floor |
|---|---|---|
| spend (`sustainable`) | no drawn spend drains the pot — region **empty** | nothing is sustainable — region **fills the axis** |
| contribution (`required`) | no drawn contribution suffices — region **fills the axis** | you need contribute nothing — region **empty** |

The *line* goes in all four, because there is no boundary on the axis to draw; that is precisely
when the region is carrying the answer alone. The two "fills the axis" cells are the ones the old
shared hide got wrong, and it got them wrong in the reader's favor.

It follows that both marks and both regions are rendered **unconditionally**, `hidden` when the
server has no figure for them. `spendAxis()` and `contributionAxis()` still guard which markers they
*emit*, and that still decides the opening state; from the first `apply()` the browser owns
visibility. Without this, a required contribution of $0 at page load — the ordinary case of already
contributing enough — is an element that was never rendered, and no amount of dragging the spend
handle brings it back. For the same reason `layoutMarks()` **excludes** hidden marks rather than
measuring them: a hidden element measures zero, which its zero-width guard reads as "the browser has
not laid out yet" and abandons the entire packing over.

The server still places them, through a **second outlook taken at the handles' opening positions**
rather than at the stored course. The two agree whenever a spend has been stored, since the handle
opens on it, and differ only when none has — where the opening one is the better answer, because the
handle still sits somewhere and so there is a real requirement to state.

**The Outlook card's deficit line is deliberately not made live with them.** It describes the course
*as saved*, is server-rendered, and `retirement-chart.js` never touches it — so mid-drag it can name
a different figure than the tick. That is stated on the card in one muted line rather than resolved
by syncing it: the range-input rule records what happens when two things name one figure and one of
them lags, and the fix there was to stop saying it twice, not to keep two copies in step.

**Everything on the spend axis is in today's money**, including its markers — see the spend rule for
the unit and for the double-inflation bug that came of leaving it unsaid. Today's budget grown to
the retirement year is still worth showing and still ships, as `inflation_factor`, feeding a live
readout beside the handle. It is a statement about the plan, and may sit far above the axis top
without anything being wrong; it was never a position *on* the axis.

**The lowest band means *budgeted*, and it starts at $0.** A retirement account names the budget
line that funds it (`retirement_accounts.category_id`, the twin of `debt_accounts.category_id`), and
the dark band spans zero to what those lines carry. It used to span zero to the *current
contribution*, labeled "What you already contribute" — which the `current` marker on the same track
already states, in words, with a tick. A band repeating a marker is not a second reading of the
axis; it is one reading printed twice, and it cost the pale band its meaning as well: `committed`
was the contribution, so `fundedCeiling()` was `contribution + BudgetRemaining/12` and **climbed by
whatever was committed**. Deciding to save $200 more reported $200 more affordable headroom, which
is the opposite of what raising a contribution does. Both figures are facts about the budget now, so
committing moves the handle *within* the bands and moves nothing else. See the shared-capacity rule
for the arithmetic and its two invariants.

Two consequences of the floor being zero rather than a minimum. `PaymentCapacity::committed` is
**0.0** on this axis, so `budgetCeiling()` reduces from `committed + headroom` to the budgeted
figure itself — the same expression, read against a different floor. And `tierAt(0.0)` therefore
answers the budgeted tier even when nothing is linked, which would put a zero-width band at the left
edge and a "Budgeted for retirement" row in the key strip for a budget line the reader does not
have; `RetirementAxis::zones()` folds that tier into its neighbor rather than filtering the zone
afterwards, because the chip reads the same array and a chip naming a band nobody can see is the
same wrong answer one step further on.

**The bands are painted on the contribution slider's own track**, and that is forced by the axis
rather than chosen. `PaymentAxis`'s x axis *is* the payment, so `payment-curve.js` draws each zone
as a `<rect class="viz-band">` across the plot; here the x axis is time and the contribution is a
control beside the chart, so the track is the only axis those zones have. Three consequences:

- **Every horizontal position is inset by half a thumb.** A range handle's center travels from half
  a thumb in to half a thumb short of the far edge, never 0% to 100%, so a boundary drawn at a naive
  p% sits *beside* the handle it describes — and the tier chip would then disagree with the band
  under the handle at every boundary. `_retirement-axis.blade.php` maps every gradient stop through
  `calc(var(--range-thumb) / 2 + (100% - var(--range-thumb)) * f)`, and the marker scale is inset by
  the same figure in `app.scss`. `--range-thumb` is Bootstrap's own `$form-range-thumb-width`
  republished as a custom property, because that one number is read from both languages.
- **The gradient is server-rendered and the chip is not.** The zones never change for the life of
  the page, so painting them in Blade costs no script and cannot flash; the chip names the zone the
  *handle* is in, which moves, so `retirement-chart.js` owns it. A blind capacity sets no
  `--contribution-track` at all rather than an empty gradient — one band stretched across the whole
  track would claim the budget covers every level of it.
- **The band colors are the chart's colors at a different strength.** `$payment-bands` in
  `app.scss` carries a hue and *two* alphas per tier: the chart alpha (0.07–0.16, tuned to sit
  behind a plotted line) is simply invisible against `--bs-secondary-bg`, so the track gets its own,
  through `color-mix` — SCSS cannot open a `var(--viz-good)` at build time, and mixing at run time
  is what keeps the light and dark palettes feeding both contexts from one map. The key strip under
  the retirement slider therefore uses the *track* strength (`.retirement-axis-bands`), because that
  is what it is keying; the debt page's identical strip keeps the chart strength.

**The marker labels are packed by measurement, not by parity.** Blade stripes them across two rows
in position order, which is right often enough to paint with; `layoutMarks()` then measures each
label and greedily takes the first row that has cleared it, up to three, dropping the words (never
the tick) from any that still will not fit — `yearTicks()` thins the chart's year labels on the same
principle. Parity alone is not enough because *what you contribute now* and *what makes the money
last* are routinely within a few dollars of each other, and how wide a label is is a fact about the
rendered text at the current width. The track then reserves exactly the rows that were used, via
`--mark-rows`. Below `sm` the labels go and the ticks stay, the same call `geometry()` makes with
`markerLabels: false`; a zero-width measurement there leaves Blade's stagger untouched rather than
packing against nonsense.

One thing differs, deliberately: the contribution **floor is zero**, where a debt payment's is a
contractual minimum. Contributing nothing is always available, and is what a great many people are
doing.

Until 2026-08 a second difference stood here — the current course carried no band, and every
strategy carried one drawn at expected ± spread. Both are gone; see the Monte Carlo rule below for
what replaced them and why the reasoning behind each reversed.

Two front-end details, each recording a measured failure:

- **The root `<svg>` carries a `viewBox`.** Without one, `.viz-chart svg { max-width: 100% }` clips
  rather than scales — the bug `insurance-chart.js` carried until 2026-12-06.
- **The vertical spend slider's track states a definite height.** A range input stood up with
  `writing-mode` has a very large intrinsic block size in Chromium, so a stretched flex row let the
  *slider* decide the row's height: 1000px beside a plot a few hundred pixels tall. The fix has a
  matching trap — `align-items: flex-start` shrink-wraps horizontally once the axis becomes a column
  below 560px, which left the horizontal fallback at its intrinsic 129px in a 420px page. Both
  values are commented in `app.scss` with what they stop.

**Each year tick carries the plan owner's age under it**, `curve.birth_year` (added to `build()`'s
return purely so the chart's own x-axis can compute it — nothing else reads the key) minus the
tick's year, drawn by `retirement-chart.js` as a second, smaller `<text>` line rather than beside the
year, since beside would crowd two labels into the space `yearTicks()` already thinned to keep
legible. `geometry()`'s `height` and `margin.bottom` both grew by the same 14px so the age line has
somewhere to sit without the plot itself shrinking — `$retirement-chart-height`/`-sm` in `app.scss`
must keep moving with them, same as every other change to those constants.

The "How each course compares" table carries the same fact where it actually matters: beside **Money
lasts until**, not Retires — the age worth seeing at a glance is how old the plan owner is when a
course runs dry, not when it starts. That cell is live-patched on every slider drag
(`updateCourseTable()`), so the age has to be computed there too, from the same `curve.birth_year`
the chart ticks use — `retirementAge` was tried as a per-series field first and removed, because
"Money lasts until" moves with the sliders while a series' own retirement date does not, and a fact
that changes with the sliders cannot be baked into the series that ships before they move. A
decorative arrow column sits between Pot at retirement and Money lasts until, reading the row as
*this pot* → *lasts until this year (Age: this old)*.

**Committing confirms before it writes**, and the whole of that mechanism is now the model-commit
rule below — one button, one endpoint, one preview covering both handles. What used to stand here
described a confirm modal for the contribution alone, beside a spend button that submitted straight
away; that asymmetry is exactly what the unified commit removed.

## The Monte Carlo rule

The Overview's chart can be asked, for one course at a time, *how often does this actually work?*
A run walks a thousand simulated markets and draws a 10th–90th percentile fan with a dashed median,
plus one sentence: **"Current course — 57% of 1,000 simulated futures still had money at age 92."**

### The button has a budget

A run is a thousand full-horizon walks, so since 2026-09-21 the endpoint carries its own limiter
at 6/min per user — separate from the 20/min `expensive-page` ceiling the Overview itself sits
under, because these are two different kinds of expensive and must not share an instrument. A
*button* whose answer is costly can carry a tight budget, since pressing it faster than that is
not reading; a *page* cannot, because a cooldown there breaks the back button. Six per minute is
faster than anyone can read a percentile fan and caps one user near a tenth of the single core.

The refusal carries a sentence rather than "Too Many Requests": `resources/js/api.js` reads
`body.message` off any sub-500 response and `retirement-simulation.js` prints it under the chart,
so the limiter's `response()` callback lands verbatim with no front-end change. A busy server that
reads as a broken feature is the failure this avoids.

**Both handles are quantized before the engine sees them** ($25 contribution, $50 spend), and the
reason is not the UI — the chart already snaps to the axis grid and memoizes per course, so an
ordinary reader re-presses into the cache. It is that `simulation()` validates both as bare
`numeric`, so a *caller* walking cents was a fresh thousand-walk recompute **and** a fresh `cache`
row per value, and that table is MySQL in production and one `/settings/status` already counts.
The rounding is applied to the **input, not to the cache key**: quantizing the key would answer a
question that was not asked, and `MonteCarloOutcome` carries no record of what it was run at.
Rounding the input keeps "what was asked" and "what was answered" one sentence — and because the
seed derives from the same fingerprint, it also stabilizes the fan across a small drag, which is
exactly what the determinism paragraph below wants.

### What it replaced, and why that band was wrong

Until 2026-08 each strategy carried a **best/worst-case band**: two ordinary fixed-rate paths at
`expected ± spread`, drawn as two extra `basis()` calls per course and toggled by
`retirement.show_band`. At a Moderate profile the edges were 3.5% and 9.5%, held constant for forty
years, which compounds to roughly a **tenfold spread in terminal wealth**. It was the widest thing
on the chart, and what it drew was a future in which *every year* goes badly for four decades —
an outcome with essentially no probability at all. `RiskProfile`'s docblock carried a standing
disclaimer that it was never a percentile. The disclaimer was honest and the band was still not
worth having.

### Why it is a button and not a toggle

This is the structural half, and it is the reason the interaction looks different from everything
else on the page.

Every other series here is **affine in both sliders**, so `basis()` ships coefficients and the
browser composes a curve on every drag with no round trip (the affine-basis rule). A percentile of a
distribution of paths is **not a path**, and is not affine in anything: the fan is a set of fixed
values belonging to exactly the contribution and spend it was run at. So it cannot ride along with
the series and it cannot follow a handle.

That rules out both shapes a display option normally takes. It is not `retirement.show_band`'s kind
of preference — that hid data already on the page with one CSS rule. It is not `debt.axis_plans`'s
kind either — that gates work done at page render, and paying a second on every visit to
`/retirement` for an answer most readers have not asked for is exactly the trade `debt.axis_plans`
exists to refuse. It is a third thing: **work done on demand, whose answer expires**. Hence a
button, and hence the fan clearing the moment any input that produced it moves — a stale fan is an
answer to a question nobody asked, drawn in the same ink as the answer to the one they did.

`ROADMAP` predicted the shape before it was built: *"the affine basis does not survive it … so it
wants a second, sampled series alongside the composed one rather than a change to `basis()`."*

### The engine is not a second engine

Each path is `RetirementProjector::simulate()` — the same month-by-month walk that has always been
the oracle `RetirementDrawdownTest` pins `basis()` against — handed an optional `ReturnSequence`.
Nothing here reimplements any arithmetic.

The shock is an **additive monthly delta applied after `$timeline->applyAt()`**, and that ordering is
load-bearing: a `ReturnChange` milestone sets the base rate and the market moves around it, so "I
moved to something safer at 75" still means what it says under simulation. Every milestone handler
works unchanged, because a handler only ever sees `ProjectionState` and cannot tell what is driving
it. The floor is `-1.0` — a month cannot lose more than everything — deliberately **not** the
`max(0.0, …)` the old band edges used, since a losing year is the entire point.

`$sequence = null` is byte-for-byte the old behavior, which is what leaves the oracle property
untouched. **The thing to protect here is that `simulate()` stays independently readable.** It had
no production caller before this; it has one now, and the moment somebody writes a fast path through
it for simulation speed it stops being a reference anyone can check `basis()` against, and
`RetirementDrawdownTest` quietly stops proving anything. Tune `trials` instead.

### The statistics, and what the fan does not say

- **Monthly iid normal draws** at σ/√12, not annual. Sequence-of-returns damage comes from *when* a
  bad stretch lands relative to withdrawals, so resolution is what matters, and 720 draws resolve
  the first five years of retirement — where the damage is done — far better than 60.
- **Two σs**, spliced at the retirement month. A more conservative post-retirement allocation earns
  less and bounces less.
- **Antithetic variates**: each drawn sequence is run twice, once negated. The pair's mean shock is
  exactly zero by construction, so the sampling error that would otherwise shift the whole fan up or
  down cancels rather than accumulating. `trials` is rounded down to an even number because a pair
  is the unit.
- **The draws are centered so the *median* grows at the stated rate**, not so their average does.
  This is a σ²/2 monthly drift in `ReturnSequence`, and it is the one piece of the sampler that is
  not obvious. A multiplicative walk drawn with arithmetic mean μ has a median that compounds at
  roughly μ − σ²/2, and reading `expected_return_pct` as that arithmetic mean disagreed with every
  other number on the page: `ProjectionState::seed()` turns it into a monthly rate and both engine
  walks compound it, so the solid line, the health score, the required pot and the sustainable
  spend all take "7%" to mean *the rate the money actually grows at*. Drawn at μ, the fan sagged
  beneath the very line it was meant to straddle — measured over 40 years at σ = 10%:

  | | value | vs. the deterministic line |
  |---|---|---|
  | Solid line | 5,887,096 | — |
  | Fan **mean** | 5,857,306 | 0.995 |
  | Fan **median**, drawn at μ | 5,018,877 | **0.853** |
  | Fan **median**, drawn at μ + σ²/2 | 6,012,025 | 1.021 |

  The mean landing on the line is what says the shock itself is sound and mean-zero; the median was
  low by exactly the drag. Through a drawdown the correction is close to total rather than partial
  — p50/deterministic ran 0.93 / 0.86 / 0.73 / 0.00 at years 20/25/30/35 before, and 1.00 / 1.01 /
  1.01 / 1.05 after — and the success rate on that case moved 10% → 15%, so this was not only a
  drawing error but a headline reporting a failure rate the user never asked for. That is the same
  class of defect the ±spread band was removed for.

  Two traps. **The drift is held in its own array**, because `antithesis()` negates everything it is
  given and a mirrored path must carry the opposite *noise* around the *same* drift — fold the two
  together and each pair straddles the uncorrected rate, canceling the fix exactly. And it is a
  **first-order** correction: the exact median-preserving form draws the log return, which would
  mean the shock replaced the rate instead of riding on top of it, and riding on top is what keeps
  milestones meaning what they said. The residual is about +2% at forty years, far inside the width
  of the fan. `RetirementMonteCarloTest::test_the_median_future_grows_at_the_stated_rate` is the
  guard, and it fails by 14% if the drift is removed.
- **Inflation stays deterministic.** One source of randomness is one thing to explain; a second
  would roughly double the copy the page owes the reader for a modest change in the answer.
- **Deterministic seeding.** `App\Support\RandomSource` is the app's own generator, never
  `mt_srand()` — global RNG state is not this service's to move — seeded from a hash of the inputs,
  so the same question always gets the same answer. A reader told 84% and then 86% has learned the
  number is noise and will not trust either.

> **A percentile series is not a path.** `p10[$k]` is the tenth-percentile balance in year `$k`
> taken on its own; no single simulation traces that line end to end, and the run that was worst in
> year 10 is usually not the run that was worst in year 30. This is the ordinary fan-chart
> convention and it is the right one — the reader wants the range of outcomes *at a date* — but the
> natural misreading ("this is the bad case") is a statement about paths, so the copy says so out
> loud: *"the middle 80% of those futures in each year, not a best and a worst path."*

`successRate` is the figure that *does* describe whole paths, which is why it leads. It is
deliberately **chart-local**: the Outlook card's health score still comes from the deterministic
drawdown, and rewiring it to a probability would put the dashboard widget and five guidance rules
behind a run the reader may never make.

### σ comes from the mix, with one table behind it

**A stated mix is the answer wherever there is one**, blended by `MarketAssumptions::volatilityFor()`.
Everything below it is a fallback for a course that has not said how it invests.

There is no σ table any more. `RiskProfile::volatility()` stated 6 / 10 / 15 until 2026-08-31 and is
gone with the rest of them — see "The presets were never three risk levels" under the allocation
rule. `RiskProfile::volatilityForReturn()` is the only fallback left, and it is a *solve* rather than
a curve: the σ of whichever mix earns the stated return.

| Course | σ (accumulation) | σ (drawdown) |
|---|---|---|
| Preset strategy | the glide path at its own retirement age | the glide path's landing point |
| Custom strategy | its own `allocation`, else the solve at its rate | its drawdown mix, else the solve |
| **Current course** | the portfolio's blended mix, else the solve at the blended return | the situation's drawdown mix, else the solve |

A preset's two σs therefore come off the same path as its two returns, so they can never disagree
about which way risk went — which is what deleting the table bought. Only a course that states no mix
at all reaches the solve, which is the current course before anyone fills in an allocation, and a
Custom strategy that typed a bare rate.

**The drawdown half is where a mix buys the most, and it was the last place added.** Until 2026-08
every course read its drawdown σ off the curve at its post-retirement return, and that is the
inference the allocation rule rejects for accounts in as many words: the curve cannot tell a
bond-heavy pot from a stock-heavy one that happens to be assumed at the same rate. The accounts'
own mixes cannot stand in for it — they describe how the money is invested *now* and say nothing
about what it moves to — so the situation states it separately in
`retirement_plans.post_retirement_allocation`, and a strategy may propose its own in
`retirement_strategies.post_retirement_allocation`. Null means *no change at retirement*, which is
what the app always assumed. A strategy's drawdown deliberately does **not** inherit the
situation's: a strategy is a whole investment proposal, and half-inheriting one — this strategy's
accumulation mix with the situation's drawdown mix — would describe a plan nobody stated.

Both halves of each pair follow from the one mix, which is the property worth protecting: the rate
and the σ can never disagree about which way risk went.

#### What replaced `return_spread_pct`

A strategy used to carry a *spread*, a half-width in the same units as its return, and
`RetirementStrategy::volatility()` turned it into a σ by multiplying by `3.3`
(`VOLATILITY_PER_SPREAD`, the ratio the preset table implies — 6/2, 10/3, 15/4.5). That was the one
place in the app where one of these numbers was computed from the other, and it was licensed by
applying only to a Custom strategy, where the user had supplied the input themselves.

It went in 2026-08, along with the column, and the reason is worth keeping. **The app had two risk
vocabularies.** Accounts and the current course stated a mix and got a real σ from it; strategies
stated a return and a spread and got a σ from a table or from the 3.3. The quieter of the two
derived the number the simulation actually drew against from a number the form described as
something else — the strategy modal still said *"The spread is drawn as a band around the line"* and
*"Leave blank for a single line"* long after the band had been replaced by the fan, so blanking that
field silently swapped σ over to the curve rather than removing anything. One vocabulary, and it is
the one that states a fact about the portfolio rather than a width nobody could check.

Existing Custom strategies were **not** converted: a σ cannot be inverted to a unique mix, so the
migration left their stored `expected_return_pct` alone (their lines did not move) and let their σ
fall to the curve until their owner states a mix.

> **This reverses a rule.** The current course used to carry no band, because "drawing a spread
> around a figure the user typed as fact would invent an uncertainty they did not express." That
> argument holds for a spread around an *assumption* and not for volatility: a real 7% account is
> exposed to market variance whether or not its owner expressed it, and the current course is the
> one line on this chart drawn from their actual money. It would have been the strangest possible
> omission to fan every hypothetical and not the real thing.

### σ does not follow a milestone

`ReturnSequence::draw()` fixes **one σ per phase** — one for the contributing months, one for the
months after — before the walk starts. So a `ReturnChange` milestone at 75 lowers the rate the money
compounds at and leaves the width of the fan around it exactly where it was. A reader who says "I
move to something safer at 75" gets half of what they asked for.

This is a known limitation rather than an oversight, and the shape of the fix is clear: σ would have
to become a *series* driven by the timeline and carried on `ProjectionState`, the way the rate
already is. That is a change to the engine's shape, not a copy fix, and it is the reason it has not
been made yet. `ReturnSequence`'s docblock used to claim the opposite — that a milestone lowered
"the bouncing around it, through the drawdown σ" — which was only ever true in the weak sense that a
milestone *after* retirement already sits in the lower-σ phase.

### What the reader is told the fan assumed

The simulation readout names, for the run it belongs to: the mix both σs were read off (or says
plainly that none was stated and the σ came from the curve), both σs when they differ, that
inflation is treated as steady rather than random, and `MarketAssumptions::asOf()`.

It lives **inside the readout** rather than beside the Run button, and that placement is the rule.
The disclosure is true of one fan and nothing else, and a fan clears the moment either handle moves
or the course picker changes; a panel that outlived its run would go on describing σs that no longer
applied — the same staleness the button exists to avoid, reintroduced one element away.

Deliberately **not** offered as controls: the trial count, the stock/bond correlation, the
asset-class table, and a σ stress multiplier. The first is not a user-meaningful lever — more trials
change how steady the answer is, never what it is — and the middle two are the allocation rule's
"bundled, dated and cited" stance, which a per-user override would quietly turn off along with
`MarketAssumptionsTest`'s calibration. The lever a reader actually has is the mix, which is what
this whole section is about.

### Three more decisions

**The dashed median stays, even though it now sits nearly on top of the solid line.** Once the
draws are centered correctly (above), p50 tracks the composed curve within about 1% for most of a
run, so the line looks redundant — and removing it as clutter is the tempting call. It is kept for
two reasons. It is the on-screen evidence that the fan is centered where the copy claims, which is
exactly the property that was silently wrong before and would be silently wrong again. And the two
*do* part company where it matters most: deep into a depleting drawdown, and on a high-σ course,
where the median falling away from the expected path is the finding rather than noise.

**The fan does not set the y scale**, and is clipped to the plot instead — the rule the old band was
written under, kept. The 90th percentile runs about 2.25× the median at forty years, far tamer than
the band's own excursion, but letting it in would still visibly compress the curve at the exact
moment the reader pressed a button to look at it. Clipping reads as "outcomes run off the top of
this chart", which is true.

**The cache is keyed by a fingerprint, not by a TTL.** It follows `GuidanceEvaluator`'s precedent —
hand-rolled read-through, `CACHE_VERSION` in the key, plain scalars in the payload, and the standing
rule that deploy flushes nothing — with one difference in kind: the key carries a digest of the
resolved assumptions, the timeline, the account tuples and both slider figures, so an edit makes a
stale entry *unfindable* rather than merely wrong. That is what lets the TTL be an hour rather than
a freshness mechanism. A `MilestoneTimeline` fingerprints its **resolved months**, since two courses
retiring at different ages put the same stored row in different places and must not share an entry.
The browser keeps its own memo in front of all of it, so dragging a handle away and back costs
nothing at all.

## The shared-capacity rule

`PaymentCapacityService` is a **budget-layer** service. The retirement axis is its second consumer,
which is what makes that placement pay — but it means **the same unallocated surplus is visible to
the debt advisor and to the retirement planner at once**, and both can truthfully report the same
dollars.

`forContributions()` deliberately does **not** subtract what debt already spends. The overlap is
real but softer than a double-count, and ordering the two is guidance's job rather than arithmetic's.

**The savings split arrives here for free, and should.** `savingsSplit()` serves both axes, so the
contribution axis bands past-target money apart from money still funding a goal exactly as the debt
axis does — see the payment-capacity rule in `docs/debt-rules.md` for the shape and for why the
funded boundary did not move. That it needed no change on this side is the placement paying off
again: one stock, one line drawn through it, two consumers. The axis's own `tier_labels` map gains
the second savings row like any other tier, since the lowest band here is still not "your debt
budget".

It also does not net out **unbudgeted debt minimums**, which `for()` does — so the two axes can
quote different `unallocated` figures for the same year, and that is intended. That netting exists
to keep the *debt* axis's `fundedCeiling()` still while a debt is tagged to a budget category (see
the payment-capacity rule in `docs/debt-rules.md`), and it charges those minimums to a pool this
axis has no opinion about. Here they are part of the same softly overlapping surplus the paragraph
above already declines to arbitrate: on the debt screen the money is going to the debts, and saying
so there is the point of the netting.
**A retirement account names the budget line that funds it**, so the lowest tier is a real figure
rather than a permanent null. `retirement_accounts.category_id` is nullable and `nullOnDelete`,
exactly as `debt_accounts.category_id` is, and `RetirementBudgetReconciler` is the twin of
`DebtBudgetReconciler` down to its two standing rules: sum the budget over **distinct** categories,
because one "To Retirement" transfer routinely funds two accounts; and the link is only ever an
input to a derived figure and a label on a row, never a per-account contribution override. The
picker offers Transfer and Expense categories and refuses Cash In — `BudgetRemaining::of()`
subtracts the first two alike, and linking an income line would count the same dollars on both sides
of the ceiling. The default category set already ships `To Retirement` as a Transfer, so for most
users this is a pick rather than a setup step.

With `B` the budgeted figure, `fundedCeiling()` is **`B + BudgetRemaining/12`**, and two invariants
follow that between them are the whole point:

- **Committing a bigger contribution moves no band.** Both terms are facts about the budget. What
  changes is where the handle sits inside them, which the tier chip and the readout already say.
- **Budgeting a contribution moves no band either.** Raising the line by a dollar raises `B` by a
  dollar and lowers `BudgetRemaining` by the same, since transfers are subtracted there — so the
  money moves from the pale band to the dark one and the total holds. That is the retirement twin of
  the tagging invariant `PaymentCapacity`'s docblock states, and `PaymentCapacityServiceTest` pins
  both.

**There is deliberately no netting here, and that is the sharpest difference from `for()`.** The
debt side subtracts the minimums no category covers, because those are the axis *floor* — paid at
every point on it, so charging them to a pool is right. A contribution is not a floor: it is the
entire variable the axis chooses, so the part of today's contribution no budget line covers is money
the reader could stop spending by moving the handle down. Subtracting it would charge the same
dollars twice — once as a fixed cost and again as the cost of the level the handle is at — and would
make the axis's reach depend on where the reader currently sits, so two visits with an unchanged
budget would offer different maxima. Netting was written first, by analogy with `for()`, and
`test_budgeting_a_contribution_moves_it_between_bands_not_the_ceiling` is what caught it.

**An unlinked account is not assumed to be funded out of budgeted income**, and that is the one
place the two reconcilers differ in kind. An untagged debt minimum is still paid out of cash the
budget could have seen; a pre-tax payroll deduction never touches take-home pay, so the budget
cannot see it by construction. Null means *the budget does not fund this*, not *not filled in yet* —
which is why `Unlinked` is the mildest of the four `FundingGap` states on this surface and says so.

The tier is still **null with a reason** in the two states that earn it — nothing linked, and linked
to a category carrying no budget — never a confident `0.00`, per the payment-capacity rule; that
second state is reachable by linking one account, and it is what `blind()` exists to keep out of.
`FundingGap` now carries a **second complete set of copy** for this surface, picked by
`App\Enums\FundingSurface`: the same four states, but the thing linked is an account rather than a
debt, the fix lands on the Accounts tab, and Unlinked is a note rather than a nudge. Two sets rather
than one sentence taking a noun, because composing copy from a fragment plus a flag is what let two
call sites drift before. The axis also ships its own `tier_labels` map, because the lowest band here
is not "your debt budget" but *budgeted for retirement*.

**The deference lives in `retirement-contribution-headroom`**, which stands down entirely while a
debt at 15% APR or more exists, encoding the catalog's ladder (buffer → high-APR debt → retirement
gap → goals) so it and `debt-budget-surplus` never claim the same dollar. It is expressed as
**dormancy rather than a silent null**, so the guidance page says *why* it is standing aside — a
more useful answer than "all clear" for a rule that is deferring rather than satisfied. The 15%
threshold is duplicated from `HighAprVersusSavingsRule` on purpose: one number meaning the same
thing in two rules, where a shared constant would make one rule depend on the other.

## Guidance

Thirteen rules, registered in `GuidanceRegistry::TYPES` in the order a user meets them. Eight come
from `docs/guidance-catalog.md` §2; five are new and only possible because of the drawdown model.

`retirement-at-risk` was **deliberately not built as its own key** — it is folded into
`retirement-off-track` as branching copy and severity, as the catalog itself advises. The registry
does not need two keys for one question, and a user who dismisses "you are off track" has answered
the at-risk version too. That rule quotes a **dollars-per-month gap** rather than the health score: a
score is a fact about a formula, and a gap is the only form of this anyone can act on.

`retirement-pot-depletes` is the headline, and the thing that closes ROADMAP's drawdown entry. It is
invisible to the health score, which reads **100% for a pot that hits its target and then runs dry
at 79** — the target was met. It waits on a spend figure rather than assuming one, which is what
makes `retirement-spend-unset` worth firing.

`no-employer-match` is **phrased as a question and must stay one**. A zero match may be true, and
there is no match-cap column, so the app cannot claim money is being left on the table — that needs
the cap and the percentage, and inventing them to make a stronger nudge would be inventing the
user's benefits package.

`retirement-off-track` **stands down once the retirement date has passed**: the required contribution
is null there, since there are no contributing months left to spread a shortfall over.
`retirement-age-reached` owns that case and says something useful about it.

`CACHE_VERSION` was bumped to **v3** in the same commit. New keys alone would be survivable —
`fromArray()` drops what it does not recognize — but a v2 payload lists every rule as evaluated, so a
warm entry would report the whole retirement half as *All clear* rather than as unevaluated, which
is the one wrong answer the framework exists to avoid.
