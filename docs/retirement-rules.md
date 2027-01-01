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

`a` is the current balances plus any employer match already at its cap, compounding; `b` is the
contribution annuity per $1/mo, plus the match it earns while under the cap; `d` is the withdrawal annuity per $1/yr, and is **zero before the retirement year**. A
fourth series, `k`, rides alongside to run the identity backwards (the required-pot rule).

This is what makes *two* live sliders affordable. `RetirementAxis` does not sample its answer the
way `PaymentAxis` does — a debt payoff has no closed form and needs a real simulation at every one
of 64 payments — whereas one `RetirementProjector::basis()` call yields a handful of short arrays
per course and the browser composes any point on either axis exactly. Nothing is interpolated and
nothing round-trips.

The identity survives the drawdown recurrence, inflation-grown spend, fixed allocation weights and
**every milestone kind**. It breaks under an IRS contribution cap, which this app does not model,
and it holds only **piece by piece** under the employer match, which is `min(rate × C, cap)` (the
match rule below).

**`basis()` walks month by month** rather than evaluating a closed form, because no closed form can
express a rate that changes at 60, a fraction of one account moving into another, or a pension
starting at 67. Every step of the walk is an affine map (scale by `(1+r)`, add a constant, move a
fraction), so it stays exact; the cost is about 720 months by a handful of accounts per course, pure
float work. `RetirementDrawdownTest::test_an_empty_timeline_reproduces_the_closed_form` pins the
equivalence. Because the walk arrives at the retirement month itself, `basis()` **returns** the pot
there as its own `(a, b)` pair rather than reading the nearest year boundary: it is the health
score's numerator and the comparison table's *Pot at retirement*, and a retirement date is rarely a
January, so the two would otherwise quote pots up to six months apart on one screen.

**What a milestone handler may and may not do follows directly.** It may scale, move a fraction,
add a constant, or set a rate. It may not clamp, take a `min`/`max` of two state values, or branch
on a balance. That is why a reallocation is a **percentage** and not a dollar figure — a dollar
figure has to be clamped against what the account holds, which depends on the contribution slider,
and `min()` is not affine.

| Effect | Affine? |
|---|---|
| A time-varying per-account return, drawdown return or contribution weight | yes |
| An employer match of a rate on the contribution up to a cap | **piecewise** — one piece per cap reached (the match rule) |
| Moving a **percentage** of one account into another | yes |
| A one-off dollar amount in or out | yes — a constant, folds into `a[]` |
| Recurring income from a date | yes — a constant series |
| Spend × a share from a date | yes — scales `d[]` |
| Moving a **fixed dollar amount** *clamped* by the balance | **no** — `min()` |
| Withdrawing pro-rata across accounts by balance | **no** — a ratio of C-dependent terms |
| An IRS contribution cap; a milestone triggered by a balance | **no** |

Two consequences worth knowing before touching any of it:

- **The clamp at zero is deliberately not in the coefficients.** `max(0, x)` is not affine, and
  folding it in would destroy the identity. It lives in the two places that compose —
  `RetirementAxis::compose()` on the server, `compose()` in `retirement-chart.js` in the browser —
  one line each, alongside the depletion crossing it implies.
- **The expression is evaluated in two places, and that is the cost.**
  `tests/Unit/RetirementDrawdownTest.php` pins `basis()` against a direct month-by-month
  `simulate()` walk at sixteen slider positions across a fifty-year horizon, plus the zero-rate,
  already-retired and growth-equals-return branches, **and a run with every milestone kind in play
  at once, two of them stacked on one account**. A rule the line cannot express fails there loudly
  rather than the chart going quietly wrong — and this module must then stop composing and start
  asking. The two walks stay separate on purpose: `simulate()` walks *money*, `basis()` walks
  *coefficients*, and a guard test proves nothing when its reference came from the same expression.
  What they share is `App\Retirement\ProjectionState` and every milestone handler, whose affine
  operations degenerate to plain money when the `b` coefficients are left at zero — so a milestone
  kind is written **once** and both walks obey it. `simulate()`'s one production caller is the
  Monte Carlo run, which keeps it the same walk (the Monte Carlo rule).

## The match rule

**The employer match is worked out from the contribution: a rate on what goes in, up to a monthly
cap.** `retirement_accounts.employer_match_rate_pct` is the rate (100 = dollar for dollar) and
`employer_match_monthly`, the old fixed figure, is now the cap. Existing rows got 100%, which leaves
every projection where it was wherever the account already contributes at least its stated match.

A match of `min(slope × C, cap)`, with `slope = rate × the account's weight × the contribution
factor`, is not affine in `C`, so `basis()` returns **one affine piece per interval between the
contributions where some match reaches its cap** — one break point per matched account per
contribution factor the timeline sets. Within a piece the set of capped matches is fixed: a capped
match is a constant in `a`, an uncapped one adds its slope to `b`. The top-level `a`/`b`/`*_at_retirement`
are the first piece (from $0), `pieces` lists them all with the contribution each starts `from`, and
`d`/`k` are shared. `App\Support\RetirementBasis::at()` picks the piece for a contribution;
`pieceAt()` in `retirement-chart.js` is its twin, and both `compose()`s go through them.

**The required contribution is solved piece by piece**
(`RetirementBasis::requiredContribution()`, `requiredContribution()` in the browser). The ending
balance rises with `C` and is continuous across the pieces, so the first piece whose own root falls
before the next piece starts holds the answer. That is what stops the minimum assuming the full
match: below the threshold the match is only a share of what goes in, so the minimum there is higher
than the old fixed-match answer. `RetirementDrawdownTest` pins every piece against `simulate()`
(two matched accounts, a raise and a cut) and the solved minimum against the walk.

The match given up below the threshold is shown, not just counted: the contribution slider marks
*Full employer match* and says how much match the handle's position leaves unclaimed, the Accounts
tab says it per account, and *Show my math* and MCP `retirement_outlook` carry it
(`employer_match_unclaimed_monthly`).

**Not:** the fixed dollar match it replaced, which made every minimum assume a match the user
might not be contributing enough to earn. **Not:** stating the match as a share of salary, which
would need a salary this module does not hold; "50% of the first 6% of a $6,000 salary" is entered
as 50% up to $180. **Not:** a non-elective employer contribution that does not depend on yours;
the closest statement is a match at whatever rate reaches its cap at your contribution.

## The required-pot rule

**Retirement health is measured against the pot the drawdown needs, never against a number the user
typed.** The score used to be `projected_total / target_amount` against a form default of
`1000000`, and could call a plan **200% healthy** while the comparison table on the same screen said
the money ran dry at 71: it never ran the walk, so it could not see the spend, the drawdown, the
horizon or a milestone.

`App\Support\RetirementOutlook` takes every figure from the affine basis in one pass. With `T` the
last horizon index:

```
ending balance    E  = a[T] + C·b[T] − W·d[T]
projected pot     P  = a_at_retirement + C·b_at_retirement
required pot      P* = P − E/k[T]
required monthly  C* = C − E/b[T]
sustainable spend W* = W + E/d[T]
```

`k` is what $1 held at the retirement date is worth in year `t` — zero before the date, 1.0 at the
merge, carried by the drawdown rate after. It converts a shortfall measured at the horizon back into
a target at the retirement date, and needs no handling in `credit()` or `moveFraction()` because a
constant belongs to `a` and after the merge there is only one pot; `setRate()` reaches it through
the rate it multiplies by.

The three inverses are **one statement pulled through three levers** — each says what it would take
for `E` to land on zero — so they can never disagree, and the Outlook card can offer *"contribute
$740/mo more, or plan to spend $1,100/mo less"* without computing anything twice. Two can be absent,
and both absences are real: `b[T]` is zero once the retirement date has passed (the case
`retirement-age-reached` owns), and `d[T]` is zero when nothing is ever withdrawn.

**An empty pot has not run out.** Zero is a crossing only once the pot has held money; below zero
always is, since something is then being drawn that is not there. Exempting year zero alone told a
24-year-old with no accounts that their money ran out next year. The rule has three copies
(`RetirementOutlook::depletion()`, `RetirementAxis::compose()`, `compose()` in
`retirement-chart.js`), each also answering `funded`, whether the pot ever holds anything. Where it
is false every surface says *Nothing saved yet* and links to Accounts, in place of a run-out year
and of the shortfall's "spend $3,000 a month less", and the Overview prints no score, since 0% and
*off track* grade a plan that has not started. **Not:** a null from `RetirementOutlook::score()`,
which would also silence `RetirementOffTrackRule`, the nudge that tells an empty account what it
needs each month.

**The depletion index outranks the ratio when they disagree.** `E` carries no clamp at zero, so a
path that dips under and is revived by a later pension reads `E ≥ 0` while the drawn balances hit
zero on the way. The balances are what the reader sees, so depletion decides the *status* and the
ratio only sizes it: `status()` demotes a depleting plan out of `on_track` unconditionally, which
makes the original defect structurally unreachable.

**A null spend is not a zero spend.** Every inverse collapses to zero when nobody has said what
retirement costs, and zero is a *wrong* answer rather than a missing one: it would print "needs $0"
and score every plan at 200%. So `RetirementOutlook` carries them as null, the status is `unknown`,
and the Outlook card says what it is waiting for. `retirement-spend-unset` owns that state.

## The retirement-tax rule

**The pot is stated in what it is worth once spent: a pre-tax account counts net of one effective
tax rate.** `retirement_plans.retirement_tax_rate_pct` (default 15) is the rate;
`retirement_accounts.tax_treatment` (`pre_tax` | `roth` | `taxable`, default `pre_tax`, so the rate
applies to existing plans the moment it ships) says which accounts it touches.

The tax is applied once, in `ProjectionState::merge()`: each account enters the pot scaled by its
`keep` factor, `1 − rate` if pre-tax and `1` otherwise. With the pot drawn pro rata, that is the
same thing as grossing up the pre-tax share of every withdrawal — the spend `W` is unchanged, a
dollar of pre-tax money buys `1 − rate` of it — and because it multiplies `a` and `b` by a
constant at one index it keeps the walk affine: `basis()` and `simulate()` carry it alike, so no
inverse changes. `RetirementAccount::spendableShare()` states the same factor for callers that
work per account (the `strategy-unapplied` nudge's `totalUnder()`), so the two figures it
compares are in the same dollars.

What follows from stating the pot after tax: `projected_total`, the Overview's *Projected* tile
(labelled *after N% tax on pre-tax accounts* when a tax applies), the course table's pot at
retirement and MCP `retirement_outlook.projected_pot` are all net. The Accounts tab's per-account
future values stay gross: they describe the account, not what it buys.

**Not:** tax brackets, or a withdrawal order (Roth last, taxable first). Either needs a tax table
and an income model this app does not have, and would make the figure look more precise than its
inputs. **Not:** grossing up the spend instead of netting the pot — identical under pro-rata
withdrawals, but it would make `d` depend on the account mix and move the tax out of the one place
the accounts are still separate. A fund an `allocation_shift` creates inherits the treatment of the
account it came from; moving pre-tax money into a Roth account is **not** taxed as a conversion —
the moved money simply adopts the destination's treatment. That is a known simplification.

## The derived-target rule

`retirement_plans.target_amount` is **nullable, and null is the ordinary state**: it means *work it
out from what I plan to spend*, and a value means *this is my own figure*. Same shape as
`retirement_spend_monthly` on the table — **null is the provenance**, so there is no provenance
column. **Not:** a `target_derivation` blob beside `spend_derivation`; unlike the spend worksheet
there is nothing to revise, because the target is a pure function of figures already given.

There is deliberately **no target wizard**, because the wizard already exists:
`RetirementSpendEstimator` walks the budget groups, and the target is a function of what it
produces. The field renders **blank with the figure as a placeholder**, and an override is cleared
by a second submit on the same form (`target_source=derived`).

Blank rather than pre-filled is the load-bearing part. A pre-filled field is posted back by anyone
who opened the form to change their birth date, silently freezing the derivation into an override
that no longer tracks their spending.

**An override is taken at face value rather than clamped to the required pot.** Someone whose
adviser handed them a number wants to track against that number. Nothing is lost by obliging them,
because the two honest signals are unconditional: the required pot is printed beside the score
whatever the target says, and the depletion demotion holds however flattering the ratio. A reader
can set a target of $1 and still cannot be told they are fine.

**An override that undercuts the required pot is never hidden from view.** The chart draws both
lines whenever they differ (`RetirementAxis::build()`'s `required_pot` key,
`.viz-target-secondary` in `retirement-chart.js`), and the Outlook card and dashboard widget carry
the same pairing in text. The ratio and status are unchanged; this keeps the honest number on screen
when the user's own is.

## The allocation rule

A retirement account states **what it holds** — a stocks/bonds/cash split — and the return follows
from it. `retirement_accounts.allocation` is that split as JSON behind
`App\Support\PortfolioAllocation`; `expected_return_pct` is nullable, and **null means "work it out
from the mix"** — the same null-is-provenance shape as `target_amount`.

**Three coarse classes, not holdings, because of what the app can honestly find out.** Holdings
means a ticker list and a price feed, and that fails hardest on the accounts that most need it: a
workplace plan's menu is usually collective investment trusts, which have no ticker and publish no
holdings. A three-way split is answerable in one sitting by every kind of holder — an ETF owner
knows it, a fund fact sheet states it, a target-date fund publishes its glide path.

**Percentages, never dollars**, which is the affine-basis rule and not a UI preference: a dollar
allocation must be clamped against what the account holds, and `min()` is not affine.

**The numbers are bundled, dated and cited — never fetched.** `App\Enums\AssetClass` carries a
return and a σ per class; `App\Support\MarketAssumptions` carries the blend, the correlation, the
as-of date and the sourcing note. They are long-horizon assumptions, not prices, so a yearly bump in
a release commit is the mechanism. **Not:** a feed, which costs a client, a key, a timeout and retry
policy and a failure mode on a page that must always render, and would redistribute a vendor's
forecast. The figures go stale silently, which is what `asOf()` is for.

### The presets were never three risk levels

`RiskProfile` used to carry four rate tables (return, σ, post-retirement return, spread). All four
are gone: **a preset now states one thing, how far off the middle of a glide path it sits**, and
everything else blends from the mix that path yields at the user's own distance from retiring.

The tables were never sourced — the asset-class figures had been solved *backwards* from the
returns, and no source was cited anywhere. Held against published guidance, the three fixed mixes
were three points on one glide path, not three risk levels:

| Preset | Old fixed mix | What it actually was |
|---|---|---|
| Aggressive | 90/10/0 | Vanguard's target-date path **at age 25** |
| Moderate | 50/50/0 | the same path **at age 65** |
| Conservative | 15/60/25 | roughly Schwab's advice for **age 80+** |

So "Moderate" was a sixty-five-year-old's portfolio handed to every user at every age, which is why
it read as far too conservative for anyone still working. Once the mixes are the sourced half and
the returns the derivation, blending is no longer circular. That direction is the whole change.

### The glide path

`App\Support\Glidepath` states the path once; `RiskProfile` says only how far off it to sit;
`MarketAssumptions` blends the result into a return and a σ. **One stated fact, four derived
answers.**

```
equity(y):  piecewise linear through (25, 90), (0, 50), (-7, 30), clamped flat outside
cash(y):    piecewise linear through (5, 0),  (0, 10), (-7, 20), clamped flat outside
bonds(y):   100 - equity - cash
```

**Keyed on years-to-retirement, never on age**, because `target_retirement_age` is a field and a path
keyed on age assumes everyone stops at 65. `Glidepath::yearsToRetirement()` is deliberately *not*
`RetirementProjector::monthsToRetirement()/12`: that floors at zero, and the descent continues seven
years past the date.

**Cash is keyed to the horizon rather than to the equity share** — it is a near-term spending
buffer, so it appears only once withdrawals are within about five years. A *young* conservative
investor therefore holds bonds, not cash.

**Tiers shift the whole path by ±18 points of equity** (`Glidepath::TIER_SHIFT`), clamped to
[0, 100]. Eighteen was **measured**: at ±15 with a 95 cap the top two presets landed 0.25 points
apart at long horizons, so switching Moderate to Aggressive at thirty did visibly nothing. ±18 gives
a uniform **0.90-point** gap, breaking only where Aggressive clamps at 100/0/0 — Fidelity's own most
aggressive target mix.

| Horizon | Conservative | Moderate | Aggressive | Blended from |
|---|---|---|---|---|
| 25+ yrs out | 72/28/0 · 7.60% | **90/10/0 · 8.50%** | 100/0/0 · 9.00% | Vanguard 90% equity at 25; Fidelity "Most Aggressive" 100/0/0 |
| 10 yrs out | 48/52/0 · 6.40% | 66/34/0 · 7.30% | 84/16/0 · 8.20% | Vanguard 2030 fund ≈63% equity |
| At retirement | 32/58/10 · 5.50% | **50/40/10 · 6.40%** | 68/22/10 · 7.30% | Vanguard 50% at 65; Fidelity "Balanced" 50/40/10; Schwab 60-69 60/35/5 |
| 7+ yrs past | 12/68/20 · 4.40% | 30/50/20 · 5.30% | 48/32/20 · 6.20% | Vanguard landing 30% at 72; Schwab 80+ 20/50/30 |

`GlidepathTest` pins that table, and separately pins the *shape* — equity monotone non-increasing,
tiers ordered at every horizon, shares non-negative and summing to 100. The shape tests catch a
mistake; the table test catches a change of mind.

**The landing point is a preset's post-retirement mix.** It is horizon-free — seven years past
retirement wherever that falls — so only the accumulation half of a preset glides.

**Conservative for a 30-year-old is 72% shares.** Every glide path says so, but "Conservative —
72/28/0" with no context reads as a bug, so the horizon appears beside the mix wherever a preset is
shown — "at your age today" on the strategy card, and the picker's help text saying the figures move
as retirement nears. Preset strategies re-rate as their holder ages; applied *accounts* do not, since
an applied preset wrote a stored mix and a stored fact is never rewritten.

**`volatilityForReturn()` is a solve, not a curve.** It finds the mix earning a given return (closed
form, since return is linear in the weights) and answers that mix's own σ. Both ends fall out of the
asset table: nothing reachable earns more than all-stocks or less than all-cash. **σ is not monotone
in return at the low end**, because a small share sleeve genuinely lowers a bond portfolio's
variance; that is the efficient frontier, and `MarketAssumptionsTest` pins it as a property.

### Resolving a rate and a σ

**One resolver, one read site.** `RetirementAccount::resolvedReturn()` is the only place either
column is read — `ProjectionState::seed()`, `valueAt()`, `blendedReturn()` and the Monte Carlo
fingerprint all go through it. **A stored rate wins over a stated mix**, which made the change a
no-op for existing users: everyone already had a rate, so nothing re-rates until they state a mix.
Unlike the derived-target migration, the existing rates were kept — they are the only investment
fact the app had ever asked for.

**A strategy states a mix too, and so does the drawdown.** `retirement_strategies.allocation` is
the same column with the same meaning, resolved by `RetirementStrategy`'s own getters in
`resolvedReturn()`'s order: a stored rate wins on the return, while the σ has no competing input and
reads the mix first. `retirement_strategies.post_retirement_allocation` and
`retirement_plans.post_retirement_allocation` do the same job after retirement — one allocation
rather than one per account, because the accounts merge into a single pot at the retirement date. A
**preset** carries neither: its mix lives in `RiskProfile::allocation()`, and
`RetirementStrategyController` nulls both columns for one, so a stored mix can never outrank a
preset's calibrated σ. The σ for each kind of course is tabled under the Monte Carlo rule.

`resolvedVolatility()` is the σ half: a stated mix answers directly, anything else falls back to
`RiskProfile::volatilityForReturn()`. On the Overview, `RetirementProjector::blendedAllocation()`
reads the whole portfolio as one mix and is **null unless every account states one**. A portfolio
half described and half assumed is not one anybody can reason about: calling the silent accounts cash
understates the risk, and dropping them overstates it.

### The form

The form half of all three columns is `App\Http\Controllers\Concerns\ValidatesAllocations` — the
rule, the sum check and the blank-means-null pass. `allocationStated()` is the one definition of
"nobody answered", read by both the sum check and the normalizer (they once disagreed, so three
blanks were refused as "must add up to 100%").

**The field renders blank with the derived figure as a placeholder, and is never pre-filled** — the
derived-target rule's measured failure, which it would otherwise repeat.

**`max:30` on the rate deliberately stays a bound.** Tightening it to the ceiling (the
return-optimistic rule under Guidance) would reject figures already saved and refuse a deliberate
override. What validation *does* refuse is an account stating **neither** a rate nor a mix, which
would project flat and silently understate everything.

**The allocation sum is enforced on the form and normalized on read.** Normalizing is the right
degrade for a blob already on disk — an old rounding must not make a projection throw — and the
wrong response to a form, where silently rescaling would tell somebody 60/30/20 was accepted as
entered.

## The strategies rule

`retirement_strategies` is **one level, not two**, exactly as `debt_plans` is: named, reusable, N
compared at once, with `retirement_plans` as the implicit scenario. There is no
`retirement_scenarios` table and there should not be one. A strategy is also not an action list:
what grew an ordered list is the **situation**, whose timeline a strategy may extend (the milestone
rule).

There is **no active-strategy pointer**. `applied_at` plus `RetirementStrategyApplier` is the
mechanism, for the debt plans rule's reason: a pointer lets the chosen strategy and the real records
drift apart while the page insists they agree. Applying collapses the difference, and the strategy
stays live, editable and in the comparison afterwards.

**Drift is measured against a snapshot, never against the accounts.** `applied_snapshot` freezes the
strategy's **applied fields** — exactly what `appliedFields()` returns and the applier writes
(`risk_profile`, `expected_return_pct`, `allocation`, `retirement_age`, `monthly_contribution`) — when
`apply()` runs, and `RetirementStrategy::driftedSinceApplied()` compares the strategy's columns to
it. **Not:** a live comparison against the accounts. A preset's mix is resolved from the glide path
at the strategy's horizon, which moves every month with zero edits, so it would flag drift for
everyone, constantly. `name`, `note` and the post-retirement columns are excluded: they were never
written anywhere. A strategy with no snapshot reads as matching until its next apply, and
re-applying is the flow that clears drift.

Applying also writes **follow-ups**, since a contribution written onto an account is not one payroll
has been told about (`App\Enactment\RetirementEnactment`, `docs/enactment-rules.md`).

**Every nullable column means "inherit"** — from the situation, or from the risk profile — resolved
only in the model's own getters (`expectedReturn()`, `postRetirementReturn()`, `retirementAge()`,
`suggestedContribution()`). A strategy that states nothing changes nothing, which is why `preview()`
can be empty and the page offers no Apply button.

**A strategy's drawdown does not inherit the situation's.** A strategy is a whole investment
proposal, and half-inheriting one — this strategy's accumulation mix with the situation's drawdown
mix — would describe a plan nobody stated.

**`Current` ("Keep my current mix") is the exception, and the default for a new strategy.** It asks
"what if I stopped at 62" without also proposing a new portfolio, so it *is* the current course at
the strategy's own retirement age: the accounts' own rates, their blended risk, and the situation's
after-retirement mix. It resolves in `RetirementAssumptions::forStrategy()`, which hands it to
`forCurrentCourse()`, and applying it writes nothing about investments. **Not:** the strategy's own
getters, which answer null for it and would put the drawdown at 0%. The form used to open on
Moderate, so a strategy meant to move only the date also moved the mix. Saved strategies keep the
level they had.

**The card and the Overview read one horizon, the strategy's own retirement age.** The card read the
situation's, so a strategy that moved the date showed one rate on each page.

**Applying a preset writes the mix and clears the rate override**, rather than writing a flat rate
onto every account. The projection lands where it always did, because the mix blends to the preset's
rate, but the account now records what it is *meant to hold*. Clearing the override is not optional:
left in place it keeps winning, and the strategy appears applied while changing nothing.
`RetirementStrategyTest::test_applying_writes_the_strategy_onto_the_accounts` pins all three halves.
That is what lets the `Rebalance` follow-up say what to move from and to.

**A preset writes the same allocation onto every account.** That flattens a portfolio holding an
aggressive 401(k) beside a conservative bond fund, and it is the honest reading of choosing a risk
profile and applying it. It is not silent: every account that changes is a line in the preview. The
mix is read at the horizon *the strategy* implies, not the situation's —
`RetirementStrategyApplier::presetMix()` resolves it once for both the write and the follow-up
sentences, so the two cannot describe different moves.

`Custom` returns null from `RiskProfile` and defers to the strategy's own columns; a preset
**discards** anything typed into them, both allocation columns included, rather than storing what
nothing would read. **A Custom strategy's own mix and rate are applied** in the order
`expectedReturn()` and `RetirementAxis::courses()` use — `$strategy->mix ?? presetMix(...)`, with a
stated rate written as the account's override. A Custom mix earns a rebalance follow-up like a
preset's, because `RetirementEnactment::rebalance()` keys on whether a mix was resolved; only a
**bare** Custom rate emits nothing, being a restated assumption rather than a stated allocation.

## The milestone rule

A **milestone** is a dated, typed change to the trajectory: shift 40% of the 401(k) into bonds at
60, take Social Security at 67, sell the house in 2038, spend 15% less from 75. One class in
`app/Retirement/Milestones/` plus one line in `MilestoneRegistry::TYPES` — the idiom
`WidgetRegistry`, `GuidanceRegistry`, `ViewPreference` and `ActionRegistry` share, with its two
standing rules: **never remove a key from `TYPES`** (a stored row would fatal on the unguarded
lookup; filter in `available()`), and an unknown type or a missing account **degrades quietly**.

**This is the timed model `App\DebtPlanning` deferred**, not a copy of it: every `DebtPlanAction`
applies at month 0. The registries are siblings — the shape is copied and none of the code, because
a milestone mutates `ProjectionState` while a debt action reshapes a `Collection<DebtAccount>`.

**Ownership is `strategy_id`, and it is the whole design.** Null means the row belongs to the
situation: a *fact*, inherited by **every** course including the current one. Non-null means a
*proposal*, seen only by that strategy's series, layered on the situation's. That is the spend
rule's reasoning applied to a list: a pension you will draw is true whichever way you invest, and
leaving it off the strategies would make the comparison dishonest.

**An allocation shift moves a share, never a dollar figure** — the affine-basis rule. It also means
the same thing wherever it lands, so `Milestone::summary()` takes the *stored* accounts and needs no
`narrate()` walk against running balances, unlike a debt plan's lump sums.

**Applying a strategy re-parents its milestones rather than writing anything** — the one place the
retirement applier diverges from `DebtPlanApplier`. A milestone dated 2040 has no effect to commit
today, and one dated in the past already fires on the first month of every projection. So
`strategy_id` becomes null, every course inherits the row, and there is **no double-application to
warn about**: the strategy sees exactly the timeline it saw before, now by inheritance.

Two boundaries needed a decision. `IncomeStream` and `SpendChange` bite only in the drawdown phase,
because the model tracks contributions and withdrawals rather than income; one dated earlier takes
effect on the retirement date, and `notices()` says so. `AllocationShift` does nothing after
retirement — the accounts have merged — so `ReturnChange` exists to say "I moved to something safer
at 75" on that side of the line, and the shift's `notices()` points at it. Without it a
post-retirement risk change is unsayable.

**Every amount says whose dollars it is in.** An income asks how it rises (`rises`): with prices at the
plan's inflation (what the form opens on), at a rate of its own, or never. The first two are today's
money, the last is that year's. A blank rate used to mean flat for life while the docs said today's
money, so $2,850 of Social Security was still $2,850 twenty-five years on. **Older rows keep their
figures**: one with no `rises` is read by its rate, and a blank one is asked about in the list with a
button per answer (`Milestone::unsettled()`). **Not:** converting them, which would move a projection
nobody touched.

**A contribution change is a multiplier on the slider's figure, never an amount.**
`ContributionChange` ("stop at 60 and coast", "half as much again once the loan is gone") scales the
one quantity the reader moves live, so "$800 a month from 50" would leave half the trajectory deaf to
the slider; a share composes with the handle — drag it to $1,000 and "150% from 50" means $1,500. It
turns `ProjectionState::$contributionFactor`, absolute rather than cumulative like `spendFactor`, and
the walks read it as `b += weight × factor`: the factor does not depend on C, so the identity holds
(`RetirementDrawdownTest`'s oracle carries a raise, a cut and a stop). It scales what each month
**adds**, never `weights` — `credit()` splits an unnamed one-off by those, and a stop that zeroed them
would make a later inheritance vanish. **The employer match follows the contribution both ways, up to
its cap** (`matchSlope()` carries the factor): a cut lowers it, a stop ends it, a raise lifts it until
the cap, and each factor adds a break point to the piecewise basis. It bites only before
retirement, and `notices()` says so of one dated after. `project()` scores from `outlook()`'s walk
over the situation's milestones, so the health score sees a stop just as the pot figure does.

`RetirementStrategy::postRetirementReturn()` and `RetirementAssumptions::forCurrentCourse()` still
decline to invent a glide nobody stated; a milestone is how the statement gets made.

## The timeline rule

When a milestone happens is `anchor` + `anchor_offset` (`App\Enums\MilestoneAnchor`), resolved by
`MilestoneContext::resolveMonth()` and ordered by `MilestoneTimeline`. Three anchors, and the third
is why the other two are not enough:

- `age` — the everyday spelling, and what most milestones use.
- `year` — for genuine calendar facts. A house sale is not rescheduled by retiring early. It means
  that year's **January**. **Not:** whole years from today, which put "in 2030" in December 2030 for a
  reader looking in December. The chart's tick is labelled with the year named, since 37 months out
  rounds to the year before.
- `retirement` — an offset in years either side of the retirement date. **A strategy may move
  `retirement_age`**, so "shift to bonds when I retire" has to move with the course that says when
  that is. A stored year could not.

That anchor is why **a timeline is built per series, not once per page**: the same row lands on a
different month for a course retiring at 62 than at 67, and building it once would pin every
strategy to the situation's date. `RetirementAxis::series()` does it, and it is also why the x-axis
ticks dedupe on *(milestone, year)*: a fact every course agrees about collapses to one neutral tick,
while a retirement-anchored one keeps a tick per course, tinted to that course's slot.

Resolution is floored at zero and dropped past the horizon. A date already behind the reader fires
on the **first month**, so the trajectory reflects a shift they have already made; a date past the
chart's last year changes nothing on it and is not carried. Ties within one month break on
`sort_order` then id — "sell the house" and "move the proceeds into bonds" share a date, and the
other order moves nothing.

The column is `anchor_offset`, not `offset`, because `OFFSET` is reserved in MySQL 8, which CI runs.

## The spend rule

The situation's facts are edited on `/situation` and from this page's *Your situation* line, both through
`SituationController` (`docs/situation-rules.md`).

What retirement costs is **one figure on the situation, never one per strategy**. It is a fact about
the person; a per-strategy figure would make two strategies differing only in spend look like a
comparison of investment approaches — the error the payment-axis rule guards against on the debt
side.

**The figure is in today's money.** `RetirementProjector` inflates it by `spend_growth_pct` to the
retirement date (`$toRetirement = (1+g)^(retireAt/12)`, folded into `basis()`'s `d[]` and
`simulate()`'s walk) and keeps compounding through retirement. While that was unsaid, a
retirement-year marker landed on the today's-dollars slider and one Save stored an already-inflated
figure the projector inflated again — a 1.85× overstatement reaching the required pot, the score and
the depletion nudge. The unit is now named on the control, the readout, the confirm modal and the
nudge; `RetirementAxisTest::test_the_spend_handle_defaults_to_todays_budget_when_unset` pins it.

**Not:** storing a retirement-date figure. Strategies retire at **different ages**, and a
today's-dollars figure re-inflates to each course's own date, so one figure compares honestly across
courses that stop at 62 and 67. A nominal figure also goes stale when the age or the rate is edited,
and would not take inflation out of the model anyway, since growth continues through retirement.

Two ways to *arrive at* it, and **one writer** — `PUT /retirement/model`:

- **The vertical slider** is the fast answer. Committing from it *clears* any stored derivation: a
  derivation that no longer explains the number beside it is worse than none. That clearing is why
  the model commit writes only the halves that moved.
- **The guided worksheet** answers it well and stores its working. It **stages rather than saves**:
  "Use this figure" pushes the planned column's sum onto the spend handle and parks the rows on the
  model form, and the same "Save these settings" commits them with the contribution. **Not:** its own
  endpoint. One existed and redirected, which reset the contribution handle and discarded whatever
  the reader had placed there — the defect the unified commit exists to fix, in a third door.

**Pending and unsaved are two tests** (`retirement-model.js`). A spend that was never stored is
*pending* as the page opens, since saving would write the default, so Save is lit. It is not
*unsaved* until a handle moves, so leaving an untouched page raises no warning.

The staged rows arrive under the worksheet's own field names and are validated with its rules. Two
things follow, both pinned:

- **A staged worksheet is a change to the spend half whatever the total does.** It rewrites the
  rows, the `built_at` date `retirement-spend-stale` reads, and the inflation rate — so a reader who
  only retyped the rate must not be told there is nothing to save.
- **A worksheet replaces the working; a bare handle move clears it.** Two branches of one write, so
  the derivation never describes a figure it no longer explains, and the confirm modal's "that
  working is not kept" warning is suppressed on the branch writing better working.

**The figure and its working are one write.** A bare $4,200 can only be replaced, never revised or
aged — and aging is what `retirement-spend-stale` needs. `spend_derivation` holds the rows, the
source and the source year behind `App\Support\RetirementSpendDerivation`, which is read-tolerant in
the manner of `GuidanceSnapshot::fromArray()`: unknown keys dropped, an old row's `monthly` key read
as `planned` (it is what the row cost when the user last looked), and a malformed blob reading as
empty. **The stored total is not trusted** — `total()` recomputes from the rows and the endpoint
ignores any posted total, so a page that miscounts cannot write a figure its rows disagree with. That
is why the staged handle figure and the rows can safely arrive as the same number twice.

`RetirementSpendEstimator` seeds the worksheet from **three sources tried in order, and the order is
the point**: tracked actuals, then the budget, then the bare category groups at zero. Tracked beats
budgeted because retirement has to be planned against what really happens. No data at all is **not a
failure state** — the groups still carry the shape of a life's spending.

Three details that were wrong once each:

- **A partial year is scaled, not summed.** Three months read as a year understates the need
  fourfold. It is scaled by the months the **year** has tracked, any cash flow, the year-end
  projection's count, so a group with no entry in a tracked month spent nothing in it. **Not:** each
  group's own months, which read three $3,000 trips as $3,000 a month and planned retirement at four
  times what Travel costs (`RetirementSpendTest::test_a_group_that_spends_in_a_few_months_is_spread_over_the_tracked_year`).
  The month under way counts as at least the group's rate over the finished months, as in the year-end
  projection. **Not:** as a whole month, which planned for too little until it ended, nor left out,
  which drops a premium paid this week.
- **A source has to carry money, not merely be non-empty.** `BudgetSummaryService` `COALESCE`s a
  missing budget to zero and answers with *every* group, so an untouched budget year was briefly the
  source of an estimate of nothing. A group losing that fight is dropped from `rows` rather than shown
  at zero; `seed()`'s `other_groups` names what was left out, and the worksheet's "+ Add other
  spending group(s)" link (`retirement-spend.js`) brings it back on request.
- **A row's suggestion is a "?" badge with a popover**, present only on a row that carries a reason —
  native Bootstrap `Popover`, not the note-popover machinery, whose Edit button has nothing to point
  at here.

**Every row is one number: what to plan for, in today's dollars.** There is no per-row treatment;
inflation is the single `spend_growth_pct`, entered once at the top and applied to every row's
"Then" preview. That box is a second door onto the plan's field, not a second field, so committing
the worksheet writes it back. $0 says a category goes away; a bigger number says it grows beyond
inflation. Three pre-fills rest on data rather than guesses: income tax comes out of its group's figure
when the plan takes a tax rate off withdrawals, since keeping it taxed the same money twice (which
categories count is the income-tax rule in `docs/savings-goal-rules.md`, and the row's reason names
them), and tax the reader marked as taken out of a paycheck comes out at any rate, since it stops with
the pay; a **debt that clears before the retirement year** takes its linked category's spending out, and
only that; and a `Discretionary` group keeps today's figure with a reason
to reconsider it.

That reason says "this" only when every category in the group is discretionary, and otherwise names the
ones that are.

**`spend_growth_pct` is cost-of-living inflation only, never lifestyle change.** A deliberate shift
in spending level is a `spend_change` milestone: inflation runs continuously from today, a milestone
is a dated step layered on top. Both forms label the field "Inflation". **Not:** "Spending growth",
which was tried and read as an invitation to describe lifestyle growth here.

The debt pre-fill uses `DebtPayoffCalculator::yearStartBalances()` — the **standalone** amortization
on the debt's own minimum, deliberately *not* the portfolio simulation. Tying it to the debt
advisor's monthly amount would let one setting move a retirement suggestion two screens away; and on
its own minimum a debt clears at its latest plausible date, so the date is one the real plan can only
beat. **Not:** zeroing the category's whole group, which dropped the property tax filed beside a
mortgage and made retirement look cheaper than it is. A category that an outliving debt is also paid
from stays. The reasons state the fact and not the pre-fill, because a stored answer outranks it.
**Read that series with care:** it records a January balance for every year a debt survives
and then *stops*, so a payoff shows as a recorded zero only when it lands in December. Looking for
the zero misses almost every payoff; treating a missing year as cleared clears every debt once the
calculator's month cap runs out. Both cases are handled explicitly, and the cap is checked.

## The model-commit rule

**The two sliders are one commit, because they draw one curve.** `PUT /retirement/model` writes the
contribution and the spend together, behind `#modelConfirmModal`. The two forms it replaced each
committed half the picture: saving one reloaded the page and reset the other handle, discarding the
exploration the reader had just made. Committing has to mean *that curve*.

**Each half is written only if it actually changed — a correctness rule, not an optimization.**
Committing a spend clears `spend_derivation` (the spend rule), so re-writing an unchanged spend would
destroy the worksheet's working whenever somebody nudged only the contribution;
`RetirementSpendTest::test_a_commit_that_does_not_move_the_spend_keeps_the_derivation` pins it. The
contribution half is skipped because `spreadContribution()` hands its rounding remainder to the last
account, so re-splitting an unchanged total shuffles a cent. `modelChanges()` is the **one**
definition of "changed", read by the write and its preview.

**The confirm modal shows an unchanged half rather than hiding it.** The reader is confirming a pair,
and a half that silently vanished would leave them guessing which one they committed. The spend
section also *names* the derivation it is about to clear. Confirm stays disabled until the preview
says something would change.

`GET /retirement/model/preview` is fetched on every `show.bs.modal` rather than rendered with the
page, since both handles move client-side and a value baked in at load is stale the moment either is
dragged. Its contribution rows come from the same `spreadContribution()` call the write makes. The
write is an ordinary redirect/flash POST: Confirm is a `form="modelForm"` submit, so there is one
writer for the pair. The modal is **not** gated on having accounts, though the contribution field
is: a user with no retirement accounts still has a spend to commit, and `monthly_contribution` is
`nullable` for that case.

### Pending, Reset, and the tag

The Overview **holds unsaved work** — two handle positions and a dozen staged worksheet rows — and
three controls say so, all from one flag:

- **Save and Reset are disabled together** whenever nothing is pending. Both are `disabled` in the
  markup and enabled from the browser, the honest default: with JavaScript dead the sliders do not
  move either.
- **Reset** puts both handles back to `curve.contribution.selected` / `curve.spend.selected` — the
  committed positions — and empties the staged container *first*, because the chart answers
  `retirement:reset` by applying, which dispatches `retirement:change` straight back.
- **`beforeunload`** is armed while pending and stood down on submit.

**Pending is decided by the same test `modelChanges()` applies**, so the button, the modal and the
write cannot disagree. The committed figures are server-rendered onto `#modelForm` through
`Money::plain()` rather than read off the handles' opening positions, because the two differ when no
spend has ever been saved, and that case has to read as pending. The attribute is **empty for null**,
and `Number('')` is `0`, so the string is tested before conversion. That null baseline is
**promoted the first time Reset runs** — the handle is then at `curve.spend.selected`, the figure a
Save would write — or Reset could never settle the pair and `beforeunload`.

**The "Not saved yet" tag is shown by the staged worksheet, not by the spend differing from what is
stored**, and sits under the spend slider beside the link that fills it. Dragging plainly moves a
handle; a modal with a submit button *feels* like a save and is not one, and that is the only gap
worth a tag.

### The four-event contract

`retirement-chart.js` owns the sliders, `retirement-model.js` the form, `retirement-spend.js` the
worksheet, and `retirement-simulation.js` the Run button. They meet at four `CustomEvent`s on
`document` and never reach into each other:

| Event | Dispatched by | Effect |
|---|---|---|
| `retirement:change` | chart, at the end of every `apply()` | model recomputes pending; simulation clears its fan |
| `retirement:set-spend` | worksheet | chart moves the spend handle |
| `retirement:reset` | model's Reset button | chart restores both handles; worksheet forgets its rows; simulation clears |
| `retirement:simulation` | the Run button | chart draws or clears the Monte Carlo fan |

The fourth carries **values** rather than a figure to compose, because a percentile fan is the one
thing on this chart the browser cannot work out for itself (the Monte Carlo rule).

The chart answers `retirement:simulation` with `draw()` and **not** `apply()`: `apply()` ends by
dispatching `retirement:change`, which the simulation module reads as "a handle moved, clear the
fan", so redrawing through it would clear the fan mid-draw. `retirement:change` also fires once
during the chart's setup at the opening positions, which is how the simulation module learns them; it
records that first one without treating it as movement, or the button would open already stale.

`retirement:change` is **undebounced**, unlike the `aria-live` readout beside it: the Save button's
enabled state hangs off it, and a button gray for 400ms after a drag reads as broken.

A pushed figure is **inserted as an exact sample** rather than snapped, as `RetirementAxis::grid()`
does with every printed figure. The rows are what gets stored, so snapping $4,237.11 to $4,250 would
make the modal quote a figure the commit does not write; and a total above the axis top is reachable
by anyone already retired (`top` is 1.4× today's budget), where snapping would clamp it. `slider.max`
moves with the grid. Composing is exact at any value, so widening the grid costs nothing.

### The one thing the chart cannot show

`spend_growth_pct` lives **inside** the coefficients — `d[]` carries the growth to each year — so a
rate changed in the worksheet but not yet committed cannot be recomposed in the browser. Between "Use
this figure" and "Save these settings" the handle holds the new total while **the curve is drawn at
the saved rate**, until the redirect after saving. The pushed figure is unaffected (rows are today's
dollars), and the confirm modal *names* the rate change. Fixing it properly needs an endpoint
returning a fresh curve, which is a bigger thing than the wart.

## The stage rule

`App\Enums\LifeStage` — `Accumulating`, `Approaching` (≤ 60 months out), `Retired` — **changes
emphasis, never structure**. The Overview keeps the same chart, sliders and cards in the same order;
the stage decides which figure leads the Outlook row and how the drawdown nudge is worded. **Not:** a
mode switch, which is a second layout nobody tests and makes one trajectory look like two.

Sixty months is roughly where the questions change hands: further out, a bad year is recoverable by
carrying on; inside it, the balance on the day matters more than the contribution, and the spend
slider stops being hypothetical.

**The stage also picks how much of the chart is drawn, and that is still emphasis.** The axis spans
today to life expectancy, so a thirty-year-old's chart spent most of its width on a drawdown forty
years off. `retirement.chart_span` (`App\Enums\RetirementChartSpan`, a view preference) is *For my
stage*, *Saving years* or *Whole plan*; the default resolves in the browser from the stage the
payload carries — the saving years (latest retirement across the drawn courses plus five, with a
ten-year floor) until retired, then the whole plan. It is a **zoom, not a layout**: every figure on
the page — the course table, the readout, both "makes it last" ticks, the screen reader's sentence
about when each course runs out — still reads the whole horizon; only `draw()` is clipped
(`visibleEnd()`). The control is not rendered once retired. It redraws with `draw()` rather than
`apply()`, for the four-event contract's reason.

**The y scale follows the lines and the target over the span drawn — never the Monte Carlo fan.** A
high percentile over fifty years is a different order of magnitude, and letting it set the scale
flattens every curve into one line along the axis; the fan is clipped to the plot instead, which reads
as "outcomes run off the top of this chart", and is true. *Over the span drawn* because a course
still growing after retirement would otherwise set the top from a year not on screen.

The stage is derived from `RetirementProjector::monthsToRetirement()` **and nowhere else**: the
insurance needs analysis shares that derivation, and a second is how two screens disagree about the
same birthday.

## The retirement-axis rule

`RetirementAxis` is the counterpart of `PaymentAxis` and named to match. Three of that class's
decisions carry over unchanged:

- **Every course is drawn at the same monthly figure.** A strategy's suggested contribution is a
  *marker*, never a lock on its series — curves at different contributions compare contributions,
  not strategies.
- **Figures that get printed are inserted as exact samples**, so the slider only picks points that
  were really computed.
- **The funding bands come from `PaymentCapacity`**, whose `blind()` state draws no bands at all
  rather than guessing.

One differs: the contribution **floor is zero**, where a debt payment's is a contractual minimum.
Contributing nothing is always available, and is what a great many people are doing.

### The live markers

**Two markers are live; every other tick is a standing figure the server placed.** "Makes the money
last" appears on both sliders, and each is a fact about the **opposing** handle. Substituting
`ending` into `RetirementOutlook::from()`:

```
requiredContribution    = max(0, (W·d[last] − a[last]) / b[last])      ← C cancels entirely
sustainableSpendMonthly = max(0, (a[last] + C·b[last]) / d[last]) / 12 ← W cancels entirely
```

Both are closed forms over coefficients the payload carries, so `retirement-chart.js` repositions
them on every `apply()` — the tick chases the handle instead of vanishing. This is a **third
evaluator** of `RetirementOutlook`'s arithmetic, on `compose()`'s terms, licensed by the two
independence tests in `RetirementDrawdownTest`.

**Each is a threshold, so it is drawn as a region and not just a line** — a tick says nothing about
which side the handle is on, which is all the reader wants. The losing side is shaded (above the line
on the spend axis, below on the contribution axis) and slides with the opposing handle. Line and
region are **two elements**: `placeMark()` writes `style.left`, which is the element's position, so a
merged box could not extend leftward, and `layoutMarks()` sorts on that `left` and measures
`firstElementChild`. The spend axis uses the same structure for one code path. The percentage is
written to both in the same call, which keeps edge and fill together.

**The two axes shade differently, and that is not a style choice.** The spend track is a bare
groove, so a flat red fill means one thing. The contribution track already carries the funding bands,
and `unfunded` *is* `--viz-bad`, so a wash would make red mean two things and turn the green band
olive. Diagonal stripes let the band read through. They span the marker scale's full height, the
coordinate system already inset by half a thumb, so the region's edge lands on the tick.

**Off the axis, the two ends invert between the sliders:**

| | boundary past the top | boundary at or below the floor |
|---|---|---|
| spend (`sustainable`) | no drawn spend drains the pot — region **empty** | nothing is sustainable — region **fills the axis** |
| contribution (`required`) | no drawn contribution suffices — region **fills the axis** | you need contribute nothing — region **empty** |

The *line* goes in all four, since there is no boundary on the axis; the region carries the answer
alone. **Not:** hiding both, which got the two "fills the axis" cells wrong in the reader's favor.

Both marks and regions are therefore rendered **unconditionally**, `hidden` when the server has no
figure. `spendAxis()` and `contributionAxis()` decide the opening state; from the first `apply()` the
browser owns visibility. Otherwise a required contribution of $0 at load — the ordinary case — is an
element never rendered, which no drag brings back. `layoutMarks()` **excludes** hidden marks: one
measures zero, which its zero-width guard reads as "not laid out yet" and abandons the packing over.

The server places them through a **second outlook taken at the handles' opening positions** rather
than the stored course. The two agree whenever a spend is stored; when none is, the handle still sits
somewhere, so there is a real requirement to state.

**The Outlook card's deficit line is deliberately not live.** It describes the course *as saved*, so
mid-drag it can name a different figure than the tick, and the card says so in one muted line.
**Not:** syncing it — the range-input rule's fix for two things naming one figure was to stop saying
it twice.

**Everything on the spend axis is in today's money**, markers included (the spend rule). Today's
budget grown to the retirement year ships as `inflation_factor`, feeding a readout beside the handle;
it is a statement about the plan, never a position on the axis.

### The funding-bands rule

**The lowest band means *budgeted*, and it starts at $0.** A retirement account names the budget
line that funds it (`retirement_accounts.category_id`, the twin of `debt_accounts.category_id`), and
the dark band spans zero to what those lines carry. **Not:** zero to the current contribution, which
repeated the `current` marker and made `fundedCeiling()` climb with whatever was committed, so saving
$200 more reported $200 more headroom. Both band edges are facts about the budget, so committing
moves the handle *within* them (the shared-capacity rule has the arithmetic).

With the floor at zero, `PaymentCapacity::committed` is **0.0** on this axis, so `budgetCeiling()`
reduces to the budgeted figure. `tierAt(0.0)` therefore answers the budgeted tier even when nothing
is linked, which would draw a zero-width band and a "Budgeted for retirement" key row for a line the
reader does not have; `RetirementAxis::zones()` folds that tier into its neighbor, since the chip
reads the same array.

**An account on no budget line is never said to use a pool.** It is usually a payroll deduction,
taken before the income these bands measure. With any account unlinked the second band reads *Fits
within unallocated income* rather than *Uses*; with none linked, the chip reads *Not in your budget*
up to today's contribution (`unbudgeted_to`), matching the Accounts tab. Wording only: no band moves,
since netting out money the budget cannot see would be a guess.

**The bands are painted on the contribution slider's own track**, forced by the axis: `PaymentAxis`'s
x axis *is* the payment, so `payment-curve.js` draws `<rect class="viz-band">`s across the plot; here
the x axis is time, so the track is the only axis those zones have.

- **Every horizontal position is inset by half a thumb.** A handle's center travels from half a
  thumb in to half a thumb short of the far edge, so a boundary at a naive p% sits beside the handle
  it describes and the tier chip disagrees with the band under it. `_retirement-axis.blade.php` maps
  every gradient stop through `calc(var(--range-thumb) / 2 + (100% - var(--range-thumb)) * f)`, the
  marker scale is inset alike in `app.scss`, and `--range-thumb` republishes Bootstrap's
  `$form-range-thumb-width` so both languages read one number.
- **The gradient is server-rendered and the chip is not.** The zones never change on the page, so
  Blade paints them with no script and no flash; the chip follows the handle, so the chart owns it. A
  blind capacity sets no `--contribution-track` at all — one band across the track would claim the
  budget covers every level.
- **The band colors are the chart's at a different strength.** `$payment-bands` in `app.scss` carries
  a hue and *two* alphas per tier, because the chart alpha (0.07–0.16) is invisible against
  `--bs-secondary-bg`; mixing through `color-mix` at run time keeps light and dark fed from one map.
  The key strip under this slider uses the *track* strength (`.retirement-axis-bands`); the debt
  page's strip keeps the chart strength.

**The marker labels are packed by measurement, not by parity.** Blade stripes them across two rows in
position order; `layoutMarks()` then measures each label and greedily takes the first row that has
cleared it, up to three, dropping the words (never the tick) from any that still will not fit.
*What you contribute now* and *what makes the money last* are routinely a few dollars apart, and a
label's width is a fact about rendered text. The track reserves the rows used via `--mark-rows`.
Below `sm` the labels go and the ticks stay, as `geometry()` does with `markerLabels: false`; a
zero-width measurement leaves Blade's stagger untouched.

### Chart details that each fixed a measured failure

- **The root `<svg>` carries a `viewBox`.** Without one, `.viz-chart svg { max-width: 100% }` clips
  rather than scales.
- **The vertical spend slider's track states a definite height.** A range input stood up with
  `writing-mode` has a huge intrinsic block size in Chromium, so a stretched flex row grew to 1000px
  beside a plot a few hundred tall; and `align-items: flex-start` shrink-wraps the horizontal
  fallback below 560px. Both values are commented in `app.scss`.
- **Each year tick carries the plan owner's age under it**, from `curve.birth_year` (in `build()`'s
  return for this alone), as a second, smaller `<text>` line, since beside the year would crowd labels
  `yearTicks()` already thinned. `geometry()`'s `height` and `margin.bottom` grew by 14px for it, and
  `$retirement-chart-height`/`-sm` in `app.scss` must move with them. `yearTicks()` picks round steps
  without knowing the width and always adds the last year, which can sit one year past the step before
  it, so `packTicks()` in `viz.js` measures both lines and drops what does not fit, never the first or
  last, and holds the end labels inside the drawing. **Not:** trusting the count alone, which printed
  "Age: 70Age: 71" on a phone and cut the last one off.
- **Every mark is named, on the chart or in the key.** Below 560px `geometry()` turns the marker labels
  off, and `buildKey()` names each retirement date, milestone, target and *needs* line in
  `#retirementChartKey` under the plot instead, as wide charts name them on the drawing. The year is in
  the name, since every retirement line is the same dashed rule. The swatches use the chart's own
  classes (`.retirement-chart, .retirement-chart-key` in `app.scss`), so they cannot drift from it.
  *Money runs out* keeps its place while no course runs out, or the key would change height mid-drag
  and move the slider under the thumb. **Not:** labels off and nothing in their place, which left a
  phone with five unexplained marks; and **not** labels on the narrow plot, whose top margin holds one
  row of them.
- **A milestone's fill is stated only where it carries none.** A strategy's own notch has its line's
  color as a `fill` attribute, which any CSS fill overrides. The rule once sat under `.payment-curve`,
  where nothing draws a notch, so the neutral ones were black on a dark background.
- **The course table's age sits beside *Money lasts until*, not Retires** — how old the owner is when
  a course runs dry. That cell is live-patched on every drag (`updateCourseTable()`), so the age is
  computed there from `curve.birth_year`. **Not:** a per-series `retirementAge`, which cannot follow a
  figure that moves with the sliders.

## The Monte Carlo rule

The Overview's chart can be asked, for one course at a time, *how often does this actually work?*
A run walks a thousand simulated markets and draws a 10th–90th percentile fan with a dashed median,
plus one sentence: **"Current course — 57% of 1,000 simulated futures still had money at age 92."**
**Not:** the best/worst band at `expected ± spread` it replaced, which drew forty consecutive bad
years — about a tenfold spread in terminal wealth for an outcome with essentially no probability.

### The button has a budget

A run is a thousand full-horizon walks, so the endpoint has its own `retirement-simulation` limiter
(6/min per user), under the throttle rule in `docs/architecture.md`. The refusal carries a sentence:
`resources/js/api.js` reads `body.message` off any sub-500 response and `retirement-simulation.js`
prints it under the chart, so a busy server does not read as a broken feature.

**Both handles are quantized before the engine sees them** ($25 contribution, $50 spend). The UI
already snaps and memoizes; the reason is that `simulation()` validates both as bare `numeric`, so a
caller walking cents was a fresh recompute **and** a fresh `cache` row per value. The rounding applies
to the **input, not the cache key** — quantizing the key would answer a question not asked — so "what
was asked" and "what was answered" stay one figure, and because the seed derives from the same
fingerprint the fan is stable across a small drag.

### Why it is a button and not a toggle

Every other series here is **affine in both sliders**, so the browser composes it on every drag. A
percentile of a distribution of paths is **not a path** and not affine in anything: the fan belongs
to exactly the contribution and spend it was run at, so it cannot follow a handle.

That rules out both shapes a display option normally takes. It is not a preference that hides data
already on the page, and not `debt.axis_plans`'s kind that gates work at page render — paying a
second on every visit for an answer most readers have not asked for is the trade `debt.axis_plans`
exists to refuse. It is a third thing: **work done on demand, whose answer expires**. Hence a button,
and hence the fan clearing the moment any input that produced it moves: a stale fan answers a
question nobody asked, in the same ink as the one they did.

### The engine is not a second engine

Each path is `RetirementProjector::simulate()` — the walk `RetirementDrawdownTest` pins `basis()`
against — handed an optional `ReturnSequence`. Nothing reimplements any arithmetic.

The shock is an **additive monthly delta applied after `$timeline->applyAt()`**, and that order is
load-bearing: a `ReturnChange` milestone sets the base rate and the market moves around it. Every
handler works unchanged, because it only sees `ProjectionState`. The floor is `-1.0` — a month cannot
lose more than everything — not `max(0.0, …)`, since a losing year is the point.

`$sequence = null` is byte-for-byte the deterministic walk, which leaves the oracle property
untouched. **Protect `simulate()`'s readability.** A fast path through it for simulation speed would
stop it being a reference anyone can check `basis()` against, and `RetirementDrawdownTest` would
quietly stop proving anything. Tune `trials` instead.

### The statistics, and what the fan does not say

- **Monthly iid normal draws** at σ/√12, not annual. Sequence-of-returns damage depends on *when* a
  bad stretch lands relative to withdrawals, and 720 draws resolve the first years of retirement far
  better than 60.
- **Two σs**, spliced at the retirement month.
- **Antithetic variates**: each sequence is run twice, once negated, so the pair's mean shock is
  exactly zero and sampling error cancels rather than shifting the fan. `trials` is rounded down to an
  even number.
- **The draws are centered so the *median* grows at the stated rate**, via a σ²/2 monthly drift in
  `ReturnSequence`. A multiplicative walk drawn with arithmetic mean μ has a median compounding at
  roughly μ − σ²/2, while every other number on the page (the line, the score, the required pot)
  takes "7%" as the rate the money actually grows at. Drawn at μ, the fan's median sat at 0.853 of
  the line over 40 years at σ = 10% (the mean landed on it, which says the shock was sound), and a
  drawdown case's success rate read 10% instead of 15%. Two traps. **The drift is its own array**,
  because `antithesis()` negates everything it is given and a mirrored path must carry the opposite
  *noise* around the *same* drift. And it is a **first-order** correction: drawing the log return
  exactly would replace the rate rather than ride on it, and riding on it keeps milestones meaning
  what they said; the residual is about +2% at forty years.
  `RetirementMonteCarloTest::test_the_median_future_grows_at_the_stated_rate` fails by 14% without it.
- **Inflation stays deterministic.** A second source of randomness would roughly double the copy the
  page owes the reader for a modest change in the answer.
- **Deterministic seeding.** `App\Support\RandomSource`, never `mt_srand()` (global RNG state is not
  this service's to move), seeded from a hash of the inputs. A reader told 84% and then 86% has
  learned the number is noise.

> **A percentile series is not a path.** `p10[$k]` is the tenth-percentile balance in year `$k`
> taken on its own; the run worst in year 10 is usually not the run worst in year 30. That is the
> ordinary fan-chart convention, but "this is the bad case" is the natural misreading, so the copy
> says: *"the middle 80% of those futures in each year, not a best and a worst path."*

`successRate` is the figure that *does* describe whole paths, which is why it leads. It is
deliberately **chart-local**: the health score still comes from the deterministic drawdown, and
rewiring it to a probability would put the dashboard widget and five guidance rules behind a run the
reader may never make.

### σ comes from the mix

**A stated mix is the answer wherever there is one**, blended by `MarketAssumptions::volatilityFor()`.
Otherwise the fallback is `RiskProfile::volatilityForReturn()`, the solve (the allocation rule).

| Course | σ (accumulation) | σ (drawdown) |
|---|---|---|
| Preset strategy | the glide path at its own retirement age | the glide path's landing point |
| Custom strategy | its own `allocation`, else the solve at its rate | its drawdown mix, else the solve |
| **Current course** | the portfolio's blended mix, else the solve at the blended return | the situation's drawdown mix, else the solve |

Both halves of each pair follow from one mix, so a rate and its σ can never disagree about which way
risk went. Only a course stating no mix reaches the solve: the current course before anyone fills in
an allocation, and a Custom strategy with a bare rate.

**The drawdown half is stated, never inferred from the accounts.** The curve cannot tell a bond-heavy
pot from a stock-heavy one assumed at the same rate, and the accounts' mixes describe how the money
is invested *now*, not what it moves to. Hence `post_retirement_allocation` on the situation and on a
strategy; null means *no change at retirement*.

**One risk vocabulary: a mix.** Strategies used to carry a `return_spread_pct` turned into σ by ×3.3;
it went with the band, because it derived the σ the simulation drew against from a number the form
described as something else. Existing Custom strategies kept their rate and fall to the solve until
they state a mix (a σ cannot be inverted to a unique mix).

**The current course is fanned too.** A real 7% account is exposed to market variance whether or not
its owner expressed it, and the current course is the one line drawn from their actual money.

### σ does not follow a milestone

`ReturnSequence::draw()` fixes **one σ per phase** before the walk starts, so a `ReturnChange`
milestone at 75 lowers the rate the money compounds at and leaves the fan's width where it was. A
reader who says "I move to something safer at 75" gets half of what they asked for. It is a known
limitation: the fix is σ becoming a *series* driven by the timeline and carried on
`ProjectionState`, as the rate already is — a change to the engine's shape, not a copy fix.

### What the reader is told the fan assumed

The readout names, for its run: the mix both σs were read off (or that none was stated and the σ
came from the curve), both σs when they differ, that inflation is steady rather than random, and
`MarketAssumptions::asOf()`. It lives **inside the readout** rather than beside the Run button,
because it is true of one fan and the fan clears when an input moves; a panel that outlived its run
would describe σs that no longer applied.

Deliberately **not** controls: the trial count (it changes how steady the answer is, never what it
is), the stock/bond correlation and the asset-class table (the allocation rule's bundled-and-cited
stance, which a per-user override would turn off along with `MarketAssumptionsTest`'s calibration),
and a σ stress multiplier. The reader's lever is the mix.

### Two more decisions

**The dashed median stays, though it now sits nearly on the solid line.** It is the on-screen
evidence that the fan is centered where the copy claims — the property that was silently wrong before
— and the two part company where it matters: deep into a depleting drawdown, and on a high-σ course.

**The cache is keyed by a fingerprint, not by a TTL.** It follows `GuidanceEvaluator`'s precedent
(read-through, `CACHE_VERSION` in the key, plain scalars, deploy flushes nothing), and the key
carries a digest of the resolved assumptions, the timeline, the account tuples and both slider
figures, so an edit makes a stale entry *unfindable*; the hour-long TTL is not a freshness mechanism.
A `MilestoneTimeline` fingerprints its **resolved months**, since two courses retiring at different
ages put the same row in different places. The browser keeps its own memo in front of all of it.

## The ledger link rule

An investment account is often in Finuoso twice: as a ledger, and as a retirement account.
`retirement_accounts.account_id` (nullable, unique, `nullOnDelete`) says they are the same account.
It is the debt account link rule in `docs/debt-rules.md` on the asset side, and the reasoning there
holds here:

- **The reader links; the app never does.** The picker, and the list on an empty Accounts tab, offer
  each unlinked Investment ledger with its name and balance. **Not:** linking automatically, or
  matching by name or amount. Two accounts can hold the same figure, and a brokerage account may not
  be retirement money at all.
- **Investment ledgers only** (`Account::scopeInvestment()`), narrower than the debt side's
  `canBeOwed()`. An account's own current ledger stays acceptable if it is retyped later, or saving
  any other field would drop the link.
- **While linked, a posted balance is ignored.** `RetirementAccountController` stores
  `Account::heldBalance()`, floored at 0, on store and update, and the field is `readonly`. Every
  projection keeps reading `retirement_accounts.balance`, so the engine is untouched, and the balance
  is **as fresh as the last save, not continuously live**. Opening Edit shows the ledger's figure now.
- **Net worth counts the pair once, under Retirement, at what the ledger reads now**
  (`NetWorthWidget::data()`), and leaves it out of Accounts. **Not:** the retirement account's stored
  balance, which would drop net worth by every contribution moved in from checking until the next
  save. So the widget can be newer than the planner. `SuggestNetWorthWidgetRule` counts the pair as
  one kind of thing.
- **The life insurance setup counts the pair once too.** `InsuranceNeedsStarter::assets()` leaves a linked
  ledger out, since its *Retirement savings* row already holds the money. **Not:** both rows ticked, which
  understated the need by the whole account.
- **Losing the ledger keeps the account at its last balance.** Deleting the ledger writes its final
  balance first (`Account::deleting`), and turning Accounts off does the same through
  `AccountLinkReleaser`.
- **A reader who entered both before linking is told so.** While a retirement account and an Investment
  ledger both stand unlinked, `retirement-ledger-unlinked` says that an account entered in both places
  counts twice, and the Accounts tab lists those ledgers, each with a picker of the unlinked retirement
  accounts (`POST /retirement-accounts/link`). The nudge, the list and the write all read
  `App\Support\UnlinkedInvestments`. Every picker opens on its placeholder: **not** a likely match
  preselected, sorted first or marked, which is matching by another name.
- **Each ledger on that list has three answers**: it is already in the planner (*Link*), it belongs there
  and is not (*Add*, the ordinary form with the ledger picked), or it is *Not for retirement*. Each says
  beside it which side of net worth the money counts on and whether projections include it. Whichever is
  chosen, the money counts once.
- **Only the "no" is stored**, as `accounts.not_for_retirement_at`. "Yes" is the link itself. **Not:** an
  account type for retirement, or a yes/no tag: a brokerage can be retirement money (`Taxable` is a tax
  treatment here), a bank feed would have to guess, and a tag could say yes about a ledger the planner
  does not hold. Linking takes the "no" back (`RetirementAccount::booted()`), whichever form did it, and
  it is not fillable, so no other save can answer for the reader.
- **The "no" moves no figure.** It stops the planner asking (`Account::scopeMaybeRetirement()`: the nudge,
  the list, the empty tab's offers and `retirement-unplanned`), and stands until changed on the ledger's
  own Edit form. The account modal's picker still lists such a ledger. Dismissing the nudge is different:
  it hides one message for the year and settles no ledger, so the list stays.
- **`retirement-balances-stale` asks about a linked account only when its ledger has moved on** since
  the last save, and then asks for a save rather than a statement.

## The shared-capacity rule

`PaymentCapacityService` is a **budget-layer** service. The retirement axis is its second consumer,
so **the same unallocated surplus is visible to the debt advisor and the retirement planner at
once**, and both can truthfully report the same dollars.

`forContributions()` deliberately does **not** subtract what debt already spends. The overlap is real
but softer than a double-count, and ordering the two is guidance's job (the headroom deference under
Guidance). Nor does it net out **unbudgeted debt minimums**, which `for()` does, so the two axes can
quote different `unallocated` figures for one year. That netting keeps the *debt* axis's
`fundedCeiling()` still while a debt is tagged to a category (the payment-capacity rule in
`docs/debt-rules.md`); on the debt screen the money is going to the debts, and this axis has no
opinion about it.

**The savings split arrives for free.** `savingsSplit()` serves both axes, so the contribution axis
bands past-target money apart from money still funding a goal exactly as the debt axis does (the
payment-capacity rule). The axis's `tier_labels` map gains the second savings row like any other tier.

**A retirement account names the budget line that funds it**, so the lowest tier is a real figure.
`retirement_accounts.category_id` is nullable and `nullOnDelete`, as `debt_accounts.category_id` is,
and `RetirementBudgetReconciler` is the twin of `DebtBudgetReconciler` down to its two standing rules:
sum the budget over **distinct** categories, because one "To Retirement" transfer routinely funds two
accounts; and the link is only an input to a derived figure and a label on a row, never a per-account
contribution override. The picker offers Transfer and Expense categories and refuses Cash In —
`BudgetRemaining::of()` subtracts the first two alike, and an income line would count the same dollars
on both sides of the ceiling. The default category set ships `To Retirement` as a Transfer, so for
most users this is a pick rather than a setup step.

With `B` the budgeted figure, `fundedCeiling()` is **`B + BudgetRemaining/12`**, and two invariants
follow:

- **Committing a bigger contribution moves no band.** Both terms are facts about the budget; only the
  handle's place inside them changes.
- **Budgeting a contribution moves no band either.** Raising the line by a dollar raises `B` by a
  dollar and lowers `BudgetRemaining` by the same, since transfers are subtracted there — the money
  moves from the pale band to the dark one and the total holds. `PaymentCapacityServiceTest` pins
  both.

**There is deliberately no netting here — the sharpest difference from `for()`.** The debt side
subtracts uncovered minimums because they are the axis *floor*, paid at every point on it. A
contribution is the variable the axis chooses, so subtracting the unbudgeted part of today's
contribution would charge the same dollars twice and make the axis's reach depend on where the reader
sits. Netting was written first, by analogy, and
`test_budgeting_a_contribution_moves_it_between_bands_not_the_ceiling` caught it.

**An unlinked account is not assumed to be funded out of budgeted income** — the one place the two
reconcilers differ in kind. A pre-tax payroll deduction never touches take-home pay, so the budget
cannot see it by construction. A budget that holds pay before deductions can: when a line marked
*Another deduction* reads as retirement by name and funds no account, the Accounts tab says so and asks
(`unlinkedDeductions()`), and links nothing itself. Null means *the budget does not fund this*, not *not filled in yet*,
which is why `Unlinked` is the mildest of the four `FundingGap` states on this surface.

The tier is **null with a reason** in the two states that earn it — nothing linked, and linked to a
category carrying no budget — never a confident `0.00` (the payment-capacity rule); `blind()` keeps
the second out. `FundingGap` carries a **second complete set of copy** for this surface, picked by
`App\Enums\FundingSurface`: the thing linked is an account, the fix lands on the Accounts tab, and
Unlinked is a note rather than a nudge. **Not:** one sentence taking a noun — composing copy from a
fragment plus a flag is what let two call sites drift before. The axis ships its own `tier_labels`,
because the lowest band here is *budgeted for retirement*, not "your debt budget".

## Guidance

Thirteen rules, registered in `GuidanceRegistry::TYPES` in the order a user meets them.

`retirement-at-risk` was **deliberately not built as its own key** — it is folded into
`retirement-off-track` as branching copy and severity. A user who dismisses "you are off track" has
answered the at-risk version too. That rule quotes a **dollars-per-month gap** rather than the health
score: a score is a fact about a formula, and a gap is what anyone can act on.

`retirement-off-track` **stands down once the retirement date has passed**: the required contribution
is null there (the required-pot rule), and `retirement-age-reached` owns that case.

`retirement-pot-depletes` **stays a rule of its own** although the score reads the drawdown too. The
score says how far short the pot lands; the rule names the year the money is gone and the reader's age
then, which is what makes anyone act. They are one finding at two volumes and cannot contradict each
other. It waits on a spend figure rather than assuming one, which is what makes
`retirement-spend-unset` worth firing.

`no-employer-match` is **phrased as a question and must stay one**. A zero match may be true, and
the app cannot claim money is being left on the table for an account whose match it has never been
told without inventing the user's benefits package. Where a match is recorded, the match rule
shows what a lower contribution leaves unclaimed; that is a statement about the user's own figures,
not a guess about their job.
**One recorded match answers it for every account**, as long as that account is still being paid
into: whoever entered a match knows where theirs is, and the account beside a matched 401(k) is
usually an IRA, which no employer matches.

**`RetirementReturnOptimisticRule` is a ceiling argument, made twice.** It mirrors
`retirement-return-unset`: a zero makes every figure too low, an unreachable rate makes every figure
too high, and the second is worse because nothing looks wrong. The claim is not "that seems high",
which is taste, but that **no mix of the three classes reaches it**, since stocks are the highest.
**Not:** a rule judging implausible history with no such footing, or one firing where the user is
not looking at the number — `resources/js/return-check.js` says the same thing live in the account
modal. One key with branching severity rather than two: above the ceiling is a Warning, between the
Aggressive preset and the ceiling is Info, because holding nothing but shares for forty years is a
real position.

**`retirement-contribution-headroom` defers to high-interest debt.** It stands down entirely while a
debt at the reader's high-interest rate or more exists (one kept to its regular payment aside), following the order buffer → high-APR debt → retirement gap → goals,
so it and `debt-budget-surplus` never claim the same dollar. It is expressed as **dormancy rather
than a silent null**, so the guidance page says *why* it stands aside. The rate is
`EmergencyLadder::highRate()`, the one every savings and debt rule reads (the finished-payments rule in
`docs/debt-rules.md`).
