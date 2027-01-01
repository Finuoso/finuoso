# Savings goal rules

The reasoning behind savings goals (`/savings-goals`, `App\Enums\SavingsGoalStatus`,
`SavingsGoal::progressSegments()`, `<x-goal-progress>`). Read this before changing a goal's status,
ordering, progress bar, target or close-out.

One reason recurs below and is stated once here: **a stored total can disagree with its own
working**, so a figure that can be recomputed from what is stored beside it is recomputed, never
stored a second time (`GoalTargetDerivation::amount()`, `closedLeftover()`, and outside this feature
`ChargeDerivation::figure()` and `RetirementSpendDerivation::total()`).

## Status and the bar

- **Savings-goal status rule**: `App\Enums\SavingsGoalStatus` is the one definition of what a goal is
  doing (`FullyFunded`, `OnTrack`, `Behind`, `NotFullyFunded`), and it carries `label()`,
  `badgeClass()`, `textClass()` and `barClass()` so **no Blade holds a copy of the mapping**. **Not:** an `isOnTrack()` boolean,
  which was pasted as a ternary across four surfaces, cannot express the third state, and returned
  true for ever past 100%. It is gone rather than kept as a wrapper.
- **Dated and ongoing goals.** A goal is a target amount plus a `started_on` and **optionally** a
  `target_date`. With one it is *timed*: `expectedProgress()` is the share of the window elapsed, and
  `status()` compares the funded share against it within `TOLERANCE`. Without one it is **ongoing**,
  and the mode is `target_date IS NULL` (the `insurance_policies.end_year` shape), never an
  `is_ongoing` boolean that could disagree with it. An ongoing goal has no trend, so
  `expectedProgress()` answers **null** (not 0.0 or 1.0, both real answers a dated goal gives), and it
  is `FullyFunded` or `NotFullyFunded`, never `OnTrack` or `Behind`. The second reads *Not fully
  funded* with the amount still needed (`remainingAmount()`) beside it, on the goal card and both
  dashboard widgets. **Not:** `Behind`, which it once was, beside help text saying an ongoing goal has
  no deadline to be behind; and **not** a second label on `Behind`, since the client API and MCP send
  the value as well as the label. `not_fully_funded` was added to `/api/v1` as a new enum
  value, which the compatibility rule in `docs/api-rules.md` allows.
  - `started_on` stays NOT NULL and is **preserved while a goal is ongoing**, so flipping back to a
    dated goal restores its anchor.
  - The modal's ongoing checkbox carries **no `name`** and **disables** both date inputs rather than
    only hiding them: a `required` control that is hidden but enabled makes the form permanently
    un-submittable, and Save reads as dead.
  - `SavingsGoalController::resolveStartedOn()` is the one posted-else-stored-else-today ladder, and
    runs **before** validation so `target_date`'s `after_or_equal:started_on` always has a real date
    on the other side. **Not:** the mirror rule (`before:target_date` on `started_on`), which reads a
    null other-field as timestamp 0 and rejects every start date on exactly the ongoing goals.
- **Fully funded is decided on rounded cents**, not a float `>=`: `currentAmount()` sums account
  balances and `target_amount` arrives from a `decimal:2` cast, so a goal saved to exactly its target
  lands a hair under and printed *Behind* over a bar reading 100% (the live-totals rule's
  round-both-sides reasoning).
- **Colors.** `textClass()` takes the `-emphasis` token for Behind and NotFullyFunded, for the Budget
  Remaining rule's reason (`#ffc107` is unreadable as type on a light surface); badges stay on plain `text-bg-*`, which
  computes its own foreground. FullyFunded and OnTrack **share green** and the label carries the
  difference, because teal means "past the target" in the bar and one color keeps one meaning.
- **Past the target the bar fills and splits.** `SavingsGoal::progressSegments()` returns two widths
  as shares of *what has been saved*: 127% funded is 78.7% `bg-success` and 21.3% `bg-info`, the
  overage computed as the remainder so the pair sums to exactly 100 with no sliver of empty track,
  while the label prints the real 127%. The split appears only once the rounded percentage *exceeds*
  100, so the number and the paint agree. Every surface draws it through
  `components/goal-progress.blade.php` on Bootstrap's `.progress-stacked`, whose 8px widget variant is
  a **class**, not an inline height: Bootstrap redeclares `--bs-progress-height` on each inner
  `.progress`, so an inherited value never reaches the segments.
- **The roll-up sentence** is `goal-status-summary.blade.php`, written once, because "N of M goals on
  track" stopped being sayable once *on track* was one of several states (three finished goals read "0
  of 3 goals on track").
- **Ordering** is `SavingsGoal::scopeOrdered()`. **Not:** `orderBy('target_date')`, which sorts NULLs
  *first* in both SQLite and MySQL and floats every ongoing goal above the dated ones.
- **`currentAmount()` memoizes only its linked-accounts branch**, a `SUM` per account that a card asks
  four to six times, never the manual branch, a cast attribute read whose memo would hide an
  in-memory write.
- **Revisiting an ongoing goal.** `RevisitSavingsGoalRule` is the guidance half: an ongoing goal is
  the only kind nothing else will ever ask about, so a target untouched for a year earns a nudge,
  read off `savings_goals.updated_at`. That moves when the user edits the goal and not when a linked
  balance changes, and `update()` **touches it deliberately** even when nothing was dirty, since
  pressing Save *is* a review. Accepted caveat (in its docblock): `AccountLinkReleaser` and the
  `Account::deleting` hook both write `current_amount` and so reset the clock.

## What a goal costs, and what it leaves spare

- **The pace rule**: what a dated goal costs from here (the remainder spread evenly over the months
  left, rounded up so three weeks is one month) is `App\Support\GoalPace`, read by the goal card, the
  goal spotlight widget and the `goal-behind` nudge. It is **not** a `GoalTargetSource`: those answer
  what the target should be, this answers what it costs. It answers **null** for an ongoing goal
  (nothing to divide by), a funded one, and one whose date has passed. **Not:** dividing an overdue
  remainder by one month, which is arithmetic rather than advice; the Behind badge speaks for that
  goal. The monthly figure is **rounded up to the next cent**, in integer cents. **Not:** to the
  nearest, which left $10,000 over 13 months a cent short after thirteen payments of $769.23.
- **A goal links only to accounts that can hold money** (`AccountType::canBeAsset()`), so never a credit
  card, whose balance is what is owed. `SavingsGoalController::linkableAccounts()` serves the picker and
  the validation. An account some goal already reads stays offered, or editing that goal would unlink it.
- **The funding-line rule**: a goal may name the budget line that pays into it
  (`savings_goals.category_id`, the third twin of `debt_accounts.category_id` and
  `retirement_accounts.category_id`), and `App\Services\GoalBudgetReconciler` sets that line's
  monthly budget against what the goals on it need, which is `GoalPace`'s figure. **Not:** a
  silent disagreement, which the persona test found as an emergency fund needing $346.15 a month
  beside a $300 transfer. The twins' two standing rules hold: the budget is read per **distinct**
  line, so a line funding two goals is weighed against both and each card names the other; and the
  link is only an input and a label, never an override of what the goal needs.
  - **The copy is `App\Support\GoalFunding`'s**, read by the goal card and the dashboard spotlight,
    so one gap is worded once. The card always says what the line budgets (a warning when short, a
    muted line when it covers the goal); the spotlight speaks only when short, since a covered line
    is no news on a summary.
  - **A goal on the line with no monthly figure** (ongoing, funded, overdue) is named rather than
    counted, and turns the shortfall into a floor ("at least"): nobody can say how much of the line it
    takes. Its own card says what the line budgets and nothing more.
  - **Under a dollar is rounding** (`GoalFunding::MIN_SHORTFALL`): lines are typed in round dollars
    and a pace comes out in cents.
  - Money-out lines only, as for the twins, and **distinct from `target_derivation.params.category_id`**,
    the line a sinking fund is *sized from*, not the one paying into it. An unlinked goal is not
    guessed at: nothing in a category's name says which goal it pays.
- **The balance review.** Manual goals appear on `/balances`, the debt-side screen, because a manual
  goal's `current_amount` is a hand-typed figure nothing ages, exactly as a debt's balance is.
  - A **linked** goal is excluded rather than shown read-only: `currentAmount()` is a live SUM that
    ignores the column, so there is nothing to be stale. No suggestion is offered beside a goal: the
    balance sits in an account Finuoso cannot see, so anything it proposed would be invented.
  - Only **ticked** rows are saved (the balance freshness rule in `docs/debt-rules.md`). **A ticked
    goal is touched when unchanged only if it has a target date**, and the split follows who reads
    the column. `RevisitSavingsGoalRule` reads an **ongoing** goal's `updated_at` as *has the reader
    revisited this target*, which confirming a balance does not answer. A **dated manual** goal's
    figure is watched by `goal-balance-stale` (`GoalBalanceStaleRule`), which reads the same column as
    *is this balance still right*, so the tick is its answer.
  - `goal-balance-stale` is disjoint from the other savings rules by construction:
    `revisit-savings-goal` owns ongoing goals, `goal-reached` funded ones, and `goal-target-drifted`
    any goal with a `target_source`. It is its own rule rather than a rider on `debt-balances-stale`,
    which is dormant for a reader with no debts, and waits six months
    (`finuoso.savings.balance_stale_months`) rather than the debts' three. `/savings-goals` carries it
    through `<x-guidance-nudge>` beside `high-apr-vs-savings`, since the banner reaches only the
    landing page.
  - The page is a **co-location of the two features, not a sixth debt–savings contact**; the
    constraint that keeps it one is in the contact rule in `docs/debt-rules.md`.
- **The past-target line**: `pastTargetAmount()` and `committedAmount()` split one goal's balance at
  its target, and **they sum to `currentAmount()` exactly, in cents**, for every goal. They exist for
  the debt and retirement payment axes (the payment-capacity rule in `docs/debt-rules.md`), and the
  arithmetic lives here so the capacity service and `HighAprVersusSavingsRule` cannot disagree on
  what "spare" means.
  - A goal with **no target amount** holds nothing past its target. **Not:** `max(0, current - 0)`,
    which calls the whole balance spare and contradicts `actualProgress()` and `isFullyFunded()`.
  - An **ongoing** goal splits like any other ("ongoing" is about the deadline, not the target), with
    only a test saying so.
  - **Not built on `status()`**: `FullyFunded` is a boundary at the target and this is a quantity past
    it, and a goal 0.4% over reads as funded while holding almost nothing spare.

## The derived-target rule

A goal's target amount may be *worked out* from the user's own figures rather than typed.
`App\Enums\GoalTargetSource` names the recipes, `App\Services\GoalTargetEstimator` runs them,
`App\Support\GoalTargetDerivation` is the working stored beside the figure, and
`GoalTargetDriftedRule` notices when the world has moved away from it.

- **`savings_goals.target_amount` stays NOT NULL and authoritative**: a source is a *recipe stored
  beside* the figure, never a resolver in front of it. That is deliberately the **opposite call from
  `retirement_plans.target_amount`**, where null means "work it out for me", and the difference is
  not taste. A retirement target has one canonical derivation (`requiredPot`) and one consumer; a
  savings target has five derivations and eight consumers, including `PaymentCapacityService` by way
  of the past-target line. A live target would move `status()`, `progressSegments()`, the cents-exact
  split and the debt payment axis every time the user had an expensive month, and as a third
  cross-feature live link it would owe `AccountLinkReleaser` a freeze path. As a recipe, **no existing
  reader of a goal changed at all**: if a change here ever requires editing
  `PaymentCapacityServiceTest` or `DebtGuidanceTest`, this rule has been broken somewhere.
- **The basis is stored with the figure, and re-basing is an explicit act** (the charge-basis rule in
  `docs/debt-rules.md`, one level up). `GoalTargetDerivation::amount()` is recomputed from `basis` and
  `params`. Re-opening a goal and pressing Save writes the number it read; `PUT
  /savings-goals/{goal}/target` is the *only* thing that moves a derived target, and the user presses
  it.
- **Drift is measured against `derivation.amount()`, not `target_amount`.** The two may differ:
  someone who rounds a suggested $18,402 up to $19,000 has not made their goal stale, and comparing
  against the stored target would nag them about their own rounding for ever. Drift means *the world
  moved*. `GoalTargetEstimator::meaningful()` is the shared test, a dollar floor **and** a percentage
  (a percentage alone nags about $40 on a small sinking fund; a floor alone ignores $600 on a $60,000
  buffer), read by both the goal card and the guidance rule, so a nudge never lands on a page with
  nothing to press (`DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS`'s reasoning).
- **`target_source` is a column and `target_derivation` is JSON, and the split is the point.** The
  column is queryable, which answers "which goal is the emergency fund" by intent rather than by
  account type (a `MonthsOfExpenses` goal **is** the buffer, which the emergency-fund ladder reads).
  `isDerived()` reads the column, never the blob; the controller writes the pair together, and a blob
  gone bad leaves a goal that is still derived and offers a recalculation rather than pretending the
  user typed the number.
- **A recommendation is null-with-a-reason, never zero** (`GoalTargetRecommendation`, the
  `PaymentCapacity::$missing` convention in one object). At the emergency fund the two look identical
  in a number and are opposite in meaning: "you have not tracked or budgeted any spending" is not "you
  need a $0 buffer". A source the app cannot currently answer for is **refused on save**, or the goal
  would look derived, behave typed, and produce no recommendation and no drift for ever.
- **The monthly-expense basis is `RetirementSpendEstimator::groupSpend()`, promoted to public**, not a
  second implementation: it already had the tracked → budget → nothing ladder and the
  months-that-carry-a-figure denominator, and two answers to "what does this person spend in a month"
  out of one dataset is the failure `HighAprVersusSavingsRule`'s docblock warns about.
  `GoalTargetEstimatorTest` pins that the retirement worksheet and an emergency-fund goal quote the
  same figure.
- **Income tax can be left out of a month of expenses** (`skip_income_tax` in the recipe), because it
  stops when the pay does. Someone self-employed who sets $1,000 of a $3,426 month aside was told to
  save six months of tax on income they would not have.
  - `RetirementSpendEstimator::incomeTax()` reads it from the same tier and denominators as
    `groupSpend()`, by the line's own mark (the paycheck rule in `docs/budget-planner-rules.md`), and
    where it has none by category **name** against a strict list (`CategorySynonyms::isIncomeTax()`).
    Property tax is not on it, since it is owed either way.
  - **The reader's choice, with the amount and the categories shown beside it.** A category called Taxes
    can hold property tax. The box is ticked for them only on a new goal, by someone self-employed or
    with a line marked as paycheck tax, and is hidden and disabled when the figure holds no income tax. **Not:** leaving it out of
    `groupSpend()`, which would move every saved target with it.
- **`multiplied()` is true for `MonthsOfExpenses` alone**, and every other source's target *is* its
  basis, which `amount()`'s default arm rests on; `GoalTargetDerivationTest` must fail if a new source
  should not inherit that.
- **`NextBill` takes a date as well as a target**, from the next payment of a bill that comes less often than
  monthly. The dialog fills in both.
  - The due date is kept in the recipe (`due_on`), so the goal can tell when the bill has moved on. Paying it
    makes next year's payment the drift, and *Update* takes the amount and the date. The start date moves to
    today then, because the goal is starting over and last year's start would read as far behind.
  - **Any change of a dollar counts**, with none of `meaningful()`'s floors. They are for estimates, and a
    price is exact.
  - An ongoing goal keeps having no date.
- **A parameter naming something gone** (a renamed expense group, a deleted debt) **degrades to a
  smaller basis and a drift nudge** rather than throwing. Only a *named* owner that is not the user's
  (a category, a scenario) is refused, by a validation rule in the controller rather than the enum,
  since ownership needs `CurrentUser` and an enum method must not throw for a console command or a
  guest.
- **`RevisitSavingsGoalRule` skips a goal carrying a source**, disjoint by construction as
  `debt-charges-unmodelled` and `debt-charges-drifted` are. It can only send the reader to go and
  look; `goal-target-drifted` answers the same question with a figure and a button. Two nudges about
  one goal, one strictly weaker, is the volume problem `docs/guidance-framework.md` warns about.
- **`basisSuffix()`.** The goal card's *"when you set it"* line asks `GoalTargetSource::basisSuffix()`
  what its own basis is (the multiplied case declares null, since the card spells its working out).
  **Not:** one phrase for every unmultiplied source, which printed the sinking fund's "a year" against
  a card balance. **Not** `GoalTargetRecommendation::$basisNoun` either, which describes a figure just
  computed, while this describes a *stored* basis with no live reading in hand.
- **`InsuranceGap` is the one expensive basis**: a full needs projection, so it is computed on the
  savings page and in guidance and **never in a dashboard widget**. Its pools come from
  `App\Support\InsuranceProjectionPools`, shared with `BuildsInsuranceContext` so a second copy cannot
  reach past the accounts-off rule `Account::visible()` enforces there.

## The cross-feature sources rule

A source reaching into another feature has to be checked against that feature's *own* advice. That
check produced one removal and one gate rather than a caveat on each.

- **`RetirementShortfall` was removed, not gated.** It restated a figure the retirement planner owns
  and maintains (`outlook()`'s required pot, with its own commit path and sliders), so a goal holding
  a copy was stale by construction, and the money belongs in a tax-advantaged account rather than a
  cash goal. `2026_09_08_000001_drop_retirement_shortfall_goal_targets` **has to be a data
  migration**: `target_source` is an Eloquent enum cast, which *throws* on a value the enum no longer
  declares, so a surviving row would fatal the savings page. It writes through the query builder
  (constructing the model to repair the model's own cast is the failure being repaired), nulls the
  blob with the column, and leaves `target_amount`, so a released goal becomes a typed goal.
- **`DebtBalances` was kept and gated, because the app already argues the other side.**
  `HighAprVersusSavingsRule` says *"almost no savings account pays more than that costs"*, and
  `PaymentTier` holds that *a drawdown is shown and described, never recommended*. An ungated
  `DebtBalances` sizes a savings target to a 22% card, and funding it trips the nudge saying that was
  the wrong call.
- **The case it keeps** is a promotional rate below what cash earns, most sharply a
  **deferred-interest** card, where having the whole sum ready on the end date is worth more than the
  carry. `App\Support\SavingsVersusDebt` is the verdict: adverse with the yearly cost of holding the
  money, favorable with the date the goal has to beat, and **null for everything else** (a cheap
  fixed-rate loan neither loses money nor races a deadline). The figure is produced either way; the
  verdict states the condition rather than withholding the answer.
- **The threshold is `AssetClass::Cash` (~3%), deliberately not the high-interest rate
  `HighAprVersusSavingsRule` uses.**
  That rule interrupts a reader who did not ask, so its bar is *is this worth a nudge at all*; this one
  answers a reader mid-decision who has pointed at a debt, so its bar is *does this lose money*, the
  app's own bundled cash rate. Unifying them would break whichever lost; `SavingsVersusDebt`'s
  docblock says so too.
- **A favorable verdict looks past the selection.** Another open debt charging more *today* than the
  selection will charge *after* its promotion turns it adverse (a 0% card reverting to 19.99% is no
  reason to hold cash while a 27.99% card runs). Two neighbours stay favorable for want of a confident
  answer: a **deferred-interest** selection, and a promotion reverting *above* the other debt's rate.
- **The savings page draws `high-apr-vs-savings` itself**, read off the guidance snapshot and **only
  while it is Showing**, so the off switch and a dismissal silence it here too and its own Dismiss
  works from this page. One sentence, two places.
- **The verdict rides on `GoalTargetRecommendation` but is not in `derivation()`**: it is a statement
  about the debts *today*, not about how the figure was reached, and storing it would be a second
  recorded number able to disagree with its working.
- **The rate rule is `DebtAccount::currentApr()`**, with `PlanContext::currentApr()` delegating: a
  savings service has no business constructing a debt-planning context, and two answers to *what does
  this debt cost right now* out of one row is the failure the promotion makes possible.
- **Drift is left alone for a debt goal, deliberately.** Its basis falls *by design* as the reader
  pays it down, so `goal-target-drifted` fires on it where it would not for a budget line. Exempting it
  would be wrong: a smaller balance genuinely is a smaller target, the downward notice says so ("could
  come down … frees that much for something else"), and the cadence is annual. A *grown* balance is the
  plan failing, which is `goal-behind`'s observation, not a reason to silence this one.

## The close-out rule

A goal that has served its purpose is **finished**, not deleted and not left at *Fully funded* for
ever. `savings_goals.closed_at` is the flag: `App\Services\CloseoutService` writes it,
`scopeOpen()`/`scopeClosed()` read it, and a closed goal renders in a collapsed **Finished** section
at the foot of `/savings-goals` with what it spent, what it left over and a **Reopen**.

- **`closed_at`, not another `SavingsGoalStatus` case.** That enum is derived arithmetic; this is a
  stored fact about the world, a `Finished` case would be a value `status()` can never produce, and
  `barClass()` would have to answer for a goal that draws no bar. **Not** a boolean either
  (`enactment_items.completed_at`'s reasoning): the date is most of what the Finished row says.
- **A closing goal is frozen and detached, never zeroed in place.** A linked goal's `currentAmount()`
  is a live SUM, so it cannot hold a closing balance while still reading one, and left linked it would
  go on reporting itself funded from a ledger it has no claim on. The move is
  `AccountLinkReleaser::releaseGoal()`, **promoted to public rather than copied**: the clamp at 0 is
  the third instance of one rule, beside `Account::deleting` and the accounts-off release. Reopen does
  **not** re-link (neither does re-enabling Accounts): guessing which accounts a goal used to read
  would invent a fact the app threw away on purpose. The confirm says so before the close-out.
- **The leftover stays in `current_amount` and `closed_spent` records what left.** `closedLeftover()`
  is only a derived *name* for the first. A leftover may be moved into another goal at close-out, and
  that picker offers **manual** goals only: a linked goal's `currentAmount()` ignores `current_amount`,
  so writing there would change a column nothing reads.
- **`closed_note` is frozen at write time** (`enactment_items.source_label`'s reasoning): what the
  money went to *as named that day*, with no foreign key, so a goal closed against a debt later
  deleted still reads correctly. It defaults to the debt's name **in the service, not the
  controller**, so any caller gets the same default.
- **A closed goal leaves every live query**, which is most of the work: the roll-up sentence,
  `PaymentCapacityService`'s savings stock, `GoalSeeds`, all three savings guidance rules, and the
  spotlight widget's `configOptions()` **and** `settingsRules()`. It is not editable
  (`authorizeGoal()` 404s) but is still **deletable**: closing is *this is finished*, deleting is *I do
  not want the record*, and the second should not require undoing the first. `CloseoutTest` and
  `CloseoutServiceTest` pin it.
- **The guidance half is `goal-reached`**, which a close-out settles: finishing the goal makes the
  condition false and `evaluate()` returns null, the ordinary path `GuidanceRule`'s docblock
  describes, so `done` stays unreached. **The answer to "the condition stays true for ever" is usually
  a missing verb in the domain, not a missing state in the registry.** `GoalTargetDriftedRule` steps
  aside for a fully funded **dated** goal so the two do not both speak; the qualifier is load-bearing,
  since a fully funded *ongoing* derived goal is watched by nothing else and must keep drifting.

## The emergency-fund ladder rule

The balanced approach to expensive debt, read off the reader's own goals and debts by
`App\Support\EmergencyLadder`: **a modest cushion first, then the debt, then the full reserve.** The
emergency fund is the goal whose `target_source` is `MonthsOfExpenses`.

- **Five stages** (`App\Enums\LadderStage`), derived on every read and never stored: *NoFund* (no
  such goal), *Reserve* (no open debt whose **promo-aware** `currentApr()` is at or above
  the reader's high-interest rate, `EmergencyLadder::highRate()`, 8% unless they change it, leaving out
  loans kept to their regular payment), *Unsized* (no cushion chosen), *Cushion* (below it) and *Payoff*
  (at or above it). The rules reading it are disjoint by stage: `emergency-cushion` speaks in NoFund,
  Unsized and Cushion; `high-apr-vs-savings` in Payoff (and, for money past other goals' targets, in
  NoFund and Unsized); neither in Reserve.
- **What it changes is one line, for one goal.** In Payoff the line protecting the *fund* moves down
  from its full target to its **floor**, the cushion, so the money between the two becomes a
  suggestion; every other goal keeps the past-target line. `PaymentTier` and the offer analyzer are
  deliberately **not** changed: they still band that money as savings a goal counts on, and never
  recommend a drawdown. A dismissible nudge suggests and says the fund is rebuilt afterwards; the
  analyzer recommends only what income funds. Unifying them would put a drawdown into "best affordable
  move", which the debt–savings contact rule withholds.
- **The cushion is the reader's figure, never the app's** (the seed-never-invent rule in
  `docs/help-rules.md`). It lives in the fund's recipe, `target_derivation.params.cushion`, beside
  `months` and `groups`, because retargeting must not lose it (`GoalTargetEstimator::monthsOfExpenses()`
  carries it through). Blank means *not decided* and places the reader in Unsized, whose nudge opens
  the fund's edit modal on the field (arrival focus `cushion`) and offers no number.
- **Level 2 is `params.hold_month`**: hold a month of the fund's own basis instead, when larger, never
  more than the target. The reader decides; the modal lists the facts from their own figures that
  argue for it (`App\Support\EmergencyFundFactors`: income well below its average, expensive debt
  worth several months of these expenses, little cash outside any goal), each absent when its data is,
  and never ticks the box.
- **It fires on surplus, not totals.** `high-apr-vs-savings` speaks once the spare reaches $100,
  quotes `min(spare, balance)`, and is silent when nothing is spare. **Not:** requiring savings at
  least equal to the whole balance, which then often said none of it was spare. **A dismissal
  re-arms** (the re-arm rule in `docs/guidance-framework.md`) on a new debt, a new stage, or spare
  grown past both $250 and a quarter of what was dismissed.
- **A goal saving to clear a debt has its own rung**: `debt-goal-deadline` watches a `DebtBalances`
  goal as its debts' promotional rate comes within 60 days of ending, offers the goal's Finish modal
  (the close-out) once the goal covers the balance, and names the shortfall while it does not. It
  re-arms at 30, 14 and 7 days, and when a short goal becomes covered.
- **Known limits, on purpose for now** (all in `ROADMAP.md`): a fund typed as a flat figure reads as
  NoFund (whose nudge says how to mark one, rather than guessing from a name); the reader's preferred
  approach is not a setting; and there is no cushion calculator.
