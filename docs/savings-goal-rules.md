# Savings goal rules

The load-bearing reasoning behind savings goals (`/savings-goals`, `App\Enums\SavingsGoalStatus`,
`SavingsGoal::progressSegments()`, `<x-goal-progress>`). Moved out of `docs/architecture.md` verbatim.
Read this before changing a goal's status, ordering or progress bar.

- **Savings-goal status rule**: `App\Enums\SavingsGoalStatus` is the one definition of what a goal
  is doing — `FullyFunded`, `OnTrack`, `Behind` — and it carries `label()`, `badgeClass()`,
  `textClass()` and `barClass()` so **no Blade holds a copy of the mapping**. It replaced an
  `isOnTrack() ? 'On track' : 'Behind'` ternary pasted across four surfaces, one of which (the goal
  spotlight) already contradicted the other three with its own "Goal fully funded" branch printed
  under an "On track" badge; `isOnTrack()` is **gone** rather than kept as a wrapper, since it
  cannot express the third state and returned true forever past 100%, which was the bug. A goal is
  a target amount plus a `started_on` and **optionally** a `target_date`: with one it is *timed* and
  `expectedProgress()` is the share of the window elapsed, which `status()` compares the funded
  share against within `TOLERANCE`; without one it is **ongoing** — the mode is `target_date IS
  NULL`, the `insurance_policies.end_year` shape, never an `is_ongoing` boolean — and has no trend
  at all, so `expectedProgress()` answers **null** (not 0.0 or 1.0, both of which are real answers a
  dated goal gives) and an ongoing goal is `FullyFunded` or `Behind`, never `On track`. `started_on`
  stays NOT NULL and is **preserved while a goal is ongoing**, so flipping back to a dated goal
  restores the anchor it was started from; the modal's ongoing checkbox therefore hides *both* date
  inputs, carries **no `name`** (the mode is the absence of `target_date`, not a second flag that
  could disagree with it) and **disables** them rather than only hiding them, or a `required`
  control that is hidden but enabled makes the form permanently un-submittable and Save reads as
  dead. `SavingsGoalController::resolveStartedOn()` is the one place the posted-else-stored-else-today
  ladder lives, and it runs **before** validation so `target_date`'s `after_or_equal:started_on`
  always has a real date on the other side — the mirror rule (`before:target_date` on `started_on`)
  reads a null other-field as timestamp 0 and rejects every start date on exactly the ongoing goals.
  Fully funded is decided on **rounded cents**, not a float `>=`: `currentAmount()` is a sum of
  account balances and `target_amount` arrives from a `decimal:2` cast, so a goal saved to exactly
  its target lands a hair under and used to print *Behind* over a bar reading 100% — the
  round-both-sides rule the live-totals rule states. `textClass()` takes the `-emphasis` token for
  Behind for the reason the Budget Remaining rule gives (`#ffc107` is unreadable as type on a light
  surface) while badges stay on plain `text-bg-*`, which computes its own foreground; FullyFunded
  and OnTrack **share green** and the label carries the difference, because teal is reserved for
  "past the target" in the bar and one color must keep one meaning. Past the target the bar
  **fills and splits**: `SavingsGoal::progressSegments()` returns the two widths as shares of *what
  has been saved* (127% funded is 10000/127 = 78.7% `bg-success` and 21.3% `bg-info`, the overage
  computed as the remainder so the pair sums to exactly 100 and never leaves a sliver of empty
  track), while the label keeps printing the real 127%. The split appears only once the rounded
  percentage *exceeds* 100, so a goal a fraction over draws one full bar labeled 100% and the
  number and the paint agree. All three surfaces draw it through
  `resources/views/components/goal-progress.blade.php` on Bootstrap's `.progress-stacked`, whose 8px
  widget variant is a **class**, not an inline height — Bootstrap redeclares `--bs-progress-height`
  on each inner `.progress`, so an inherited value never reaches the segments — and the roll-up
  sentence is `goal-status-summary.blade.php`, written once because "N of M goals on track" stopped
  being sayable the moment *on track* was one of three states rather than the true half of a boolean
  (a page of three finished goals read "0 of 3 goals on track"). Ordering is
  `SavingsGoal::scopeOrdered()` and **not** `orderBy('target_date')`, which sorts NULLs *first* in
  both SQLite and MySQL and so floated every deadline-less goal above the ones with a deadline.
  `currentAmount()` memoizes **only** its linked-accounts branch — that one is a `SUM` per account
  and a card now asks four to six times — and never the manual branch, which is a cast attribute
  read and whose memo would hide an in-memory write. `RevisitSavingsGoalRule` is the guidance half:
  an ongoing goal is the only kind nothing else will ever ask about, so a target untouched for a
  year earns a nudge, read off `savings_goals.updated_at` — which moves when the user edits the goal
  and not when a linked balance changes, and which `update()` therefore **touches deliberately** even
  when nothing was dirty, since pressing Save *is* a review. Two accepted caveats in its docblock:
  `AccountLinkReleaser` and the `Account::deleting` hook both write `current_amount` and so reset the
  clock.
- **The pace rule**: what a dated goal costs from here — the remainder spread evenly over the
  months left, rounded up so three weeks is one month — is `App\Support\GoalPace`, read by the goal
  card and the goal spotlight widget alike, which had its own copy until 2026-10. It is **not** a
  `GoalTargetSource`: those answer what the target should be, this answers what it costs. The
  `goal-behind` nudge quotes the same figure for a dated goal behind its trend. It answers
  **null** for an ongoing goal (nothing to divide by), a funded one, and one whose date has passed —
  the spotlight used to divide an overdue goal's remainder by one month and print it as a monthly
  figure, which is arithmetic rather than advice; the Behind badge is what speaks for that goal.
- **Manual goals appear on the balance review**, the debt-side screen at `/balances` — a manual
  goal's `current_amount` is a hand-typed figure nothing ages, exactly as a debt's balance is. A
  **linked** goal is excluded outright rather than shown read-only: `currentAmount()` is a live SUM
  over its accounts and ignores the column, so there is nothing there to be stale. No suggestion is
  offered beside a goal and the absence is the honest part — the balance sits in an account Finuoso
  cannot see, so anything it proposed would be invented.
  Only **ticked** rows are saved (the balance freshness rule in `docs/debt-rules.md`). **A ticked
  goal is touched when unchanged only if it has a target date**, and the split follows who reads the
  column. `RevisitSavingsGoalRule` reads an **ongoing** goal's `updated_at` to mean *has the reader
  revisited this target*, which confirming a balance does not answer, so an ongoing goal moves only
  when its figure does. A **dated manual** goal's figure is watched by `goal-balance-stale`
  (`App\Guidance\Rules\GoalBalanceStaleRule`, catalog §5.8, built 2026-11-19), which reads the same
  column as *is this balance still right*, so the tick is its answer. Until then a dated goal's
  `current_amount` was watched by nobody. The rule is disjoint from the other three by construction:
  `revisit-savings-goal` owns ongoing goals, `goal-reached` the funded ones, and
  `goal-target-drifted` any goal with a `target_source`. It is a fourth savings rule rather than a
  rider on `debt-balances-stale`, which is dormant for a reader who holds no debts at all. Six months
  (`finuoso.savings.balance_stale_months`) rather than the debts' three. `/savings-goals` carries it
  through `<x-guidance-nudge>` beside `high-apr-vs-savings`, since the banner reaches only the
  landing page.
  That page is a **co-location of the two features, not a sixth debt–savings contact** — the
  constraint that keeps it one is written into the contact rule in `docs/debt-rules.md`.
- **The past-target line**: `pastTargetAmount()` and `committedAmount()` split one goal's balance at
  its target, and the pair is defined so that **they sum to `currentAmount()` exactly, in cents**,
  for every goal. They exist for the debt and retirement payment axes, which band money no goal is
  counting on apart from money that is still funding one — the full reasoning is the payment-capacity
  rule in `docs/debt-rules.md`, and the arithmetic lives *here* rather than there so the capacity
  service and `HighAprVersusSavingsRule` cannot end up with different ideas of what "spare" means.
  Two cases are decided rather than fallen into. A goal with **no target amount** holds nothing
  past its target: the naive `max(0, current - 0)` would call its whole balance spare, which is
  backwards for money set aside with no stated finish line, and would contradict `actualProgress()`
  and `isFullyFunded()`, which both already treat that goal as having nothing to measure against.
  An **ongoing** goal (no target *date*) splits like any other — it carries a target amount, and
  "ongoing" is about the deadline, not the target — so it needs no special case, only a test saying
  so. Note the split is deliberately *not* built on `status()`: `FullyFunded` is a boundary at the
  target and this is a quantity past it, and a goal 0.4% over reads as funded while holding
  essentially nothing spare.
- **Derived-target rule**: a goal's target amount may be *worked out* from the user's own figures
  rather than typed — `App\Enums\GoalTargetSource` names the recipes, `App\Services\GoalTargetEstimator`
  runs them, `App\Support\GoalTargetDerivation` is the working stored beside the figure, and
  `GoalTargetDriftedRule` is what notices when the world has moved away from it. The one decision
  everything else follows from is that **`savings_goals.target_amount` stays NOT NULL and stays
  authoritative**: a source is a *recipe stored beside* the figure, never a resolver in front of it.
  That is deliberately the **opposite call from `retirement_plans.target_amount`**, where null means
  "work it out for me" — and the difference is not taste. A retirement target has one canonical
  derivation (`requiredPot`) and one consumer; a savings target has four derivations and eight
  consumers, one of which is `PaymentCapacityService` by way of `pastTargetAmount()`/
  `committedAmount()`, which bands the debt advisor's payment axis. A live target would move
  `status()`, `progressSegments()`, the cents-exact split invariant and that axis every time the
  user had an expensive month, and — being the app's third cross-feature live link — it would owe
  `AccountLinkReleaser` a freeze path as goals→accounts and insurance→accounts/debts both do. As a
  recipe it owes none, and **no existing reader of a goal changed at all**; if a change here ever
  requires editing `PaymentCapacityServiceTest` or `DebtGuidanceTest`, this rule has been broken
  somewhere.
  **The basis is stored with the figure it was taken of, and re-basing is an explicit act** — the
  charge-basis rule from `docs/debt-rules.md`, one level up. `GoalTargetDerivation::amount()` is
  recomputed from `basis` and `params` rather than stored a second time (the reason
  `ChargeDerivation::figure()` and `RetirementSpendDerivation::total()` both recompute: a stored
  total can disagree with its own working). Re-opening a goal and pressing Save writes the number it
  read; `PUT /savings-goals/{goal}/target` is the *only* thing that moves a derived target, and the
  user presses it.
  **Drift is measured against `derivation.amount()`, not against `target_amount`.** The two are
  allowed to differ and usually do by a little: someone who rounds a suggested $18,402 up to $19,000
  has not made their goal stale, and comparing a fresh recommendation against the stored target
  would nag them about their own rounding for ever. Drift means *the world moved*, which is the only
  thing worth a nudge. `GoalTargetEstimator::meaningful()` is the shared test — a dollar floor **and**
  a percentage, because a percentage alone nags about $40 on a small sinking fund and a floor alone
  stays silent on a $600 move in a $60,000 buffer — and the goal card and the guidance rule both
  read it, so a nudge can never land on a page with nothing to press
  (`DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS`'s own reasoning).
  **`target_source` is a column and `target_derivation` is JSON, and the split is the point.** The
  column is queryable, which is what answers the gap `docs/guidance-catalog.md` §8 wrote down —
  *"Which goal is the emergency fund. 3.8 and 7.6 have to infer the buffer from account types rather
  than intent."* A `MonthsOfExpenses` goal **is** the buffer, so `thin-cash-buffer` and
  `buffer-before-everything` can read intent when they are built. `isDerived()` therefore reads the
  column, never the blob; the controller writes the pair together, and a blob gone bad leaves a goal
  that is still derived and offers a recalculation rather than pretending the user typed the number.
  **A recommendation is null-with-a-reason, never zero** (`GoalTargetRecommendation`, the
  `PaymentCapacity::$missing` convention folded into one object so the reason travels with the
  absence). The distinction carries the whole feature at the emergency fund, where the two states
  look identical in a number and are opposite in meaning: "you have not tracked or budgeted any
  spending" is not "you need a $0 buffer". A source the app cannot currently answer for is
  **refused on save** rather than stored, or the goal would sit there looking derived and behaving
  typed, producing no recommendation and no drift for ever.
  **The monthly-expense basis is `RetirementSpendEstimator::groupSpend()`, promoted to public** —
  not a second implementation. It already had the tracked-actuals → budget → nothing ladder, the
  carries-money test, and the months-that-carry-a-figure denominator, and two surfaces answering
  "what does this person spend in a month" differently out of one dataset is the failure
  `HighAprVersusSavingsRule`'s docblock warns about. `GoalTargetEstimatorTest` pins that the
  retirement worksheet and an emergency-fund goal quote the same figure.
  Two smaller things. `multiplied()` is true for `MonthsOfExpenses` alone and every other source's
  target *is* its basis, which is what `amount()`'s default arm rests on — a source added later
  inherits that reading, and `GoalTargetDerivationTest` is the test that has to fail if one should
  not. And a parameter naming something that has since gone — a renamed expense group, a deleted
  debt — **degrades to a smaller basis and a drift nudge** rather than throwing; only a *named*
  owner that is not the user's (a category, a scenario) is refused, and that refusal is a validation
  rule in the controller rather than in the enum, since ownership needs `CurrentUser` and an enum
  method must not throw for a console command or a guest.
  **`RevisitSavingsGoalRule` skips a goal carrying a source**, and the two rules are disjoint by
  construction the way `debt-charges-unmodelled` and `debt-charges-drifted` are. That rule asks "is
  this number still right?" and can only answer by sending the reader to go and look;
  `goal-target-drifted` asks the same question of a derived goal and answers it with a figure and a
  button. Two nudges about one goal, one strictly weaker, is the volume problem
  `docs/guidance-catalog.md` §9 warns about, and here it was one `whereNull` away.
  `InsuranceGap` is the one **expensive** basis: it runs a full needs projection, so it is computed
  on the savings page and in guidance and **never in a dashboard widget**. Its pools come from
  `App\Support\InsuranceProjectionPools`, shared with `BuildsInsuranceContext` so a second copy of
  that list cannot quietly reach past the accounts-off rule `Account::visible()` enforces there.

- **Close-out rule**: a goal that has served its purpose is **finished**, not deleted and not left
  sitting at *Fully funded* for ever. `savings_goals.closed_at` is the flag —
  `App\Services\CloseoutService` writes it, `scopeOpen()`/`scopeClosed()` read it, and a closed goal
  renders in a collapsed **Finished** section at the foot of `/savings-goals` carrying what it spent,
  what it left over and a **Reopen**. Before it, the only terminal action in the feature was
  `destroy()`, so the two available endings were *keep a finished goal in every live figure for ever*
  and *throw the record away*.
  **It is `closed_at` and emphatically not a fourth `SavingsGoalStatus` case.** That enum is derived
  arithmetic — the funded share against the elapsed share — and this is a stored fact about the
  world; a `Finished` case would be a value no comparison in `status()` can produce, and
  `barClass()` would have to answer for a goal that no longer draws a bar. Nor is it a boolean:
  `enactment_items.completed_at`'s own reasoning, one column and one truth, and the date is most of
  what the Finished row says.
  **A closing goal is frozen and detached, never zeroed in place.** `currentAmount()` is a live SUM
  over linked accounts, so there is no writing a closing balance onto a linked goal while it is
  still reading one — and a finished goal left linked would go on re-reporting itself as funded from
  a ledger it has no claim on. The move is `AccountLinkReleaser::releaseGoal()`, **promoted to
  public rather than copied** (the `RetirementSpendEstimator::groupSpend()` precedent): the clamp at
  0 is now the third instance of one rule, beside `Account::deleting` and the accounts-off release,
  and a negative "saved so far" is meaningless the moment it stops tracking a real balance, however
  it stopped. Reopen deliberately does **not** re-link — neither does re-enabling Accounts, and
  guessing which accounts a goal used to read would be inventing a fact the app threw away on
  purpose. The confirm says so before the close-out, not after.
  **The leftover stays in `current_amount` and `closed_spent` records what left.** The two halves
  still describe the balance the goal closed at, and `closedLeftover()` is only a *name* for the
  first — derived rather than stored, for the reason `GoalTargetDerivation::amount()` recomputes: a
  stored total can disagree with its own working. A leftover may be moved into another goal at
  close-out, and that picker is restricted to **manual** goals for a reason that is not arbitrary —
  a linked goal's `currentAmount()` ignores `current_amount` entirely, so writing it there would
  change a column nothing reads and show the reader nothing at all.
  **`closed_note` is frozen at write time**, the `enactment_items.source_label` reasoning one level
  along: it records what the money went to *as it was named that day*, with no foreign key, so a
  goal closed against a debt that is later deleted still reads correctly a year on. It defaults to
  the debt's name **in the service, not the controller**, so a request built any other way gets the
  same default.
  **A closed goal leaves every live query**, which is the whole feature and most of the work — the
  roll-up sentence, `PaymentCapacityService`'s savings stock, `GoalSeeds`, all three savings
  guidance rules, the spotlight widget's `configOptions()` **and** its `settingsRules()`. It is not
  editable (`authorizeGoal()` 404s) but it is still **deletable**: closing is *this is finished* and
  deleting is *I do not want the record*, and a reader doing the second should not have to undo the
  first on the way. `CloseoutTest` and `CloseoutServiceTest` pin it.
  **The guidance half is `goal-reached`** (catalog §5.3), and it settles an open question rather
  than answering it. The catalog said that rule *"needs `done` state to retire it, since the
  condition stays true forever"*, and `EnactmentStaleRule`'s docblock nominates it as the app's
  first user of a `done` answer that is built, routed, tested and never sent. With a close-out it is
  not: finishing the goal makes the condition false and `evaluate()` returns null, which is exactly
  what `GuidanceRule`'s docblock says the ordinary path is. `done` stays unreached, and the general
  lesson is the one follow-ups already learned at a different grain — **the answer to "the condition
  stays true for ever" is usually a missing verb in the domain, not a missing state in the
  registry.** `GoalTargetDriftedRule` steps aside for a fully funded **dated** goal so the two do
  not both speak; the qualifier is load-bearing, since a fully funded *ongoing* derived goal is
  watched by nothing else and must keep drifting.

- **The cross-feature sources rule**: a source reaching into another feature has to be checked
  against that feature's *own* advice, and the two that shipped alongside `InsuranceGap` in
  2026-09-07 were not. This is what the 0.1.8 review concluded, and it landed as one removal and
  one gate rather than a caveat on each.
  **`RetirementShortfall` was removed, not gated.** It restated a figure the retirement planner
  already owns and *maintains* — `outlook()`'s required pot, with its own commit path and its own
  sliders — so a savings goal holding a copy of it was stale by construction, and the money it named
  belongs in a tax-advantaged account rather than a cash goal. Nothing about it was arithmetically
  wrong; it was simply the wrong container for a figure with a better home, and a six-digit one.
  `2026_09_08_000001_drop_retirement_shortfall_goal_targets` is the release, and it **has to be a
  data migration**: `target_source` is an Eloquent enum cast, which *throws* on a value the enum no
  longer declares, so a surviving row fatals the savings page on read rather than degrading the way
  a vanished expense group does. It writes through the query builder for that reason — constructing
  the model to repair the model's own cast is the failure being repaired — and nulls the blob with
  the column, since `isDerived()` reads the column and a stranded recipe is worse than none.
  `target_amount` is untouched, so a released goal keeps its figure and becomes a typed goal, which
  is what it would have been had the source never existed.
  **`DebtBalances` was kept and gated, because the app already argues the other side.**
  `HighAprVersusSavingsRule` tells a reader holding savings beside an expensive balance that
  *"almost no savings account pays more than that costs"*, and `PaymentTier` records the same stance
  from the other direction — *a drawdown is shown and described, never recommended*. An ungated
  `DebtBalances` invites exactly what both refuse: it sizes a savings target to a 22% card, and
  funding it then trips the nudge saying that was the wrong call. Two shipped features arguing over
  one goal is worse than either being absent.
  It is kept because there **is** a case, and the app holds the facts to recognize it: a
  promotional rate below what cash earns, most sharply a **deferred-interest** card where a balance
  left on the end date is charged interest back to the start, and having the whole sum ready on the
  day is worth more than the carry. `App\Support\SavingsVersusDebt` is the verdict — adverse with
  the yearly cost of holding the money, favorable with the date the goal has to beat, and **null for
  everything else**, because a cheap fixed-rate loan is neither losing the reader money nor racing a
  deadline and a neutral verdict would be a paragraph saying "carry on". The figure is produced
  either way; this states the condition rather than withholding the answer, which is the advisory
  footing every notice here keeps.
  **The threshold is `AssetClass::Cash` (~3%) and it is deliberately not `HighAprVersusSavingsRule`'s
  15%.** The two answer different questions and unifying them would break whichever lost. That rule
  interrupts a reader who did not ask, so its bar is *is this worth a nudge at all*, set high enough
  that an arguable case stays quiet; this one answers a reader mid-decision who has already pointed
  at a debt, where the bar is simply *does this lose money* — the cash rate, which is the app's own
  bundled figure, so nothing new is assumed. `SavingsVersusDebt`'s docblock says so too, in the hope
  that whoever notices the two constants reads one of them.
  **A favorable verdict looks past the selection.** A 0% card that reverts to 19.99% is no reason
  to hold cash while a 27.99% card runs — that card would be paid first with no promotion at all —
  so another open debt charging more *today* than the selection will charge *after* its promotion
  turns the verdict adverse. Two neighbours are left favorable on purpose, having no confident
  answer: a **deferred-interest** selection (the charge-back can outweigh the other card's interest)
  and a promotion reverting *above* the other debt's rate (it turns on how soon each could be
  cleared). Separately, the savings page draws the `high-apr-vs-savings` nudge itself, read off the
  guidance snapshot and **only while it is Showing** — so the off switch and a dismissal silence it
  here too, and its own Dismiss works from this page. No copy of its own: one sentence, two places.
  Two smaller consequences. The verdict rides on `GoalTargetRecommendation` but is **not** in
  `derivation()`: it is a statement about the debts *today*, not about how the figure was arrived
  at, and storing it would make it a second recorded number able to disagree with its own working —
  the trap `amount()` recomputes to avoid. And the rate rule itself moved to
  `DebtAccount::currentApr()`, with `PlanContext::currentApr()` delegating: a savings service has no
  business constructing a debt-planning context, and two surfaces answering *what does this debt
  cost right now* differently out of one row is the failure the promotion makes impossible.
  One copy bug this review caught and fixed: the goal card's *"when you set it"* line printed the
  literal **"a year"** for every unmultiplied source, which is the sinking fund's phrase and reads as
  nonsense against a card balance (*"$10,000.00 a year"*). `GoalTargetSource::basisSuffix()` is where
  each source now says what its own basis is, and it is **not** `GoalTargetRecommendation::$basisNoun`
  — that one describes a figure the estimator just computed and names the debts it counted, while
  this describes a *stored* basis with no live reading in hand. The multiplied case declares null,
  since the card spells its working out in full instead.
  **Drift is left alone for a debt goal, deliberately.** Its basis is the one that falls *by design*
  — every month the reader pays the balance down — so `goal-target-drifted` will fire on it in a way
  it will not for a budget line, and the temptation is to exempt it. That would be wrong: a smaller
  balance genuinely *is* a smaller target, the downward notice already says so in its own words
  ("could come down … frees that much for something else"), and the cadence is annual. What would be
  wrong is the *upward* nudge treating a grown balance as the world moving rather than as the plan
  failing — which is `goal-behind`'s observation (built 2026-12-08), not a reason to silence this
  one.

- **Emergency-fund ladder rule** (added 2026-12-04): the balanced approach to expensive debt, read
  off the reader's own goals and debts by `App\Support\EmergencyLadder`. **A modest cushion first,
  then the debt, then the full reserve.** The emergency fund is the goal whose `target_source` is
  `MonthsOfExpenses`, the column made queryable for exactly this. The ladder places the reader in
  one of five `App\Enums\LadderStage`s, derived on every read and never stored: *NoFund* (no such
  goal), *Reserve* (no open debt whose **promo-aware** `currentApr()` is at or above
  `EmergencyLadder::HIGH_RATE`, 15%), *Unsized* (a fund with no cushion chosen), *Cushion* (below
  it) and *Payoff* (at or above it). Three rules read it, and they are disjoint by stage:
  `emergency-cushion` speaks in NoFund, Unsized and Cushion, `high-apr-vs-savings` in Payoff (and,
  for the money past other goals' targets, in NoFund and Unsized), and neither in Reserve.
  **What it changes is one line, for one goal.** Before it, money inside a target was never offered
  to a debt. In the Payoff stage the line protecting the *fund* moves down from its full target to
  its **floor**, the cushion, so the money between the two becomes a suggestion; every other goal
  keeps the past-target line. `PaymentTier` and the offer analyzer are deliberately **not** changed:
  they still band that money as savings a goal is counting on, which stays true, and still never
  recommend a drawdown. A dismissible nudge suggests and says the fund is rebuilt afterwards; the
  analyzer recommends only what income funds. Unifying the two would put a drawdown into "best
  affordable move", the thing the debt–savings contact rule withholds.
  **The cushion is the reader's figure, never the app's** (seed-never-invent). It lives in the
  fund's recipe, `target_derivation.params.cushion`, beside `months` and `groups`, because it is a
  choice about this fund and retargeting must not lose it: `GoalTargetEstimator::monthsOfExpenses()`
  carries it through untouched. Blank means *not decided* and places the reader in Unsized, whose
  nudge opens that fund's edit modal on the field (the arrival focus `cushion`) and offers no
  number. **Level 2 is `params.hold_month`**: hold a month of the fund's own basis instead, when
  that is larger, never more than the target. The reader decides; the modal lists the facts from
  their own figures that argue for it (`App\Support\EmergencyFundFactors`: income that has dipped
  well below its average, expensive debt worth several months of these expenses, little cash
  outside any goal), each absent when the data to say it is absent, and never ticks the box.
  **It fires on surplus, not totals.** `high-apr-vs-savings` used to need savings at least equal to
  the whole balance and then often said none of it was spare. Now it speaks once the spare reaches
  $100, quotes `min(spare, balance)`, and is silent when nothing is spare. **And a dismissal
  re-arms** (`GuidanceRule::rearms()`, the re-arm rule in `docs/guidance-framework.md`) on a new
  debt, a new stage, or spare grown past both $250 and a quarter of what was dismissed.
  **A goal saving to clear a debt has its own rung**: `debt-goal-deadline` watches a
  `DebtBalances` goal as its debts' promotional rate comes within 60 days of ending, offers the
  goal's Finish modal (the close-out) once the goal covers the balance, and names the shortfall
  while it does not. It re-arms at 30, 14 and 7 days, and when a short goal becomes covered.
  **Known limits, on purpose for now**: a fund typed as a flat figure is invisible and reads as
  NoFund (whose nudge says how to mark one, rather than guessing from a name); the reader's
  preferred approach (debt-first, balanced, saving-first) and their own high-rate line are not yet
  settings; and there is no calculator for the cushion. All three are in `ROADMAP.md`.
