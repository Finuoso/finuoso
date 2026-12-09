# Debt advisor rules

The load-bearing reasoning behind the debt advisor (`/debt-advisor/*`, `app/DebtPlanning/`,
`DebtPayoffCalculator`, `DebtPlanProjector`).
Read this before changing anything on those screens or in that service layer.

- **Payoff engine**: `DebtPayoffCalculator` is a query-free month-by-month avalanche/snowball walk.
  A promotional APR steps up when the promo ends, and avalanche re-ranks every month. A balance
  target is the debt's plan endpoint, and its payment stays reserved unless the target is $0. A
  pay-by date commits `max(minimum, required)`. `$rollover` (on by default) cascades freed payments
  in strategy order; off, they leave the plan. `$minCascadeApr` keeps extra and freed payments off
  any debt whose current promo-aware rate is below it. Results carry a per-month `schedule`.
  `promoPayByRelief()` reports how much a promo lowers a pay-by payment, and that drop shrinks the
  pool, which is why adding a promo can *raise* plan-wide interest. `yearStartBalances()`, a
  standalone Jan-1 series for one debt, feeds linked insurance rows.

- **Debt plans rule**: the debt advisor has **one level, not two**, and that is the deliberate
  difference from the insurance planner. Insurance needs *scenario × plan* because a household
  carries several deaths at once, each permanently real; debt has exactly **one situation and many
  possible responses**, so only the middle layer transplants. `debt_plans` is the analogue of
  `insurance_policy_plans` — named, reusable, N compared at once — and there is **no
  `debt_scenarios` table**; do not add one. `debt_plan_settings` (already `user_id` unique) is the
  one implicit scenario: it *is* the **current course**, today's debts run at its own monthly pool,
  extra payment, rollover and cascade gate. (Its `strategy` column is still there and still
  transplanted, but nothing reads it to project any more — see the strategy rule below.) `slot` is assigned positionally from the
  user's **full** name-ordered plan list (baseline owns slot 1, plans take 2…8) so a plan keeps its
  color whichever subset is on screen.
  There is **no "active plan" pointer, and adding one back would be a regression.**
  `debt_plan_settings.active_plan_id` existed for a release: "Make active" wrote it, and it changed
  no figure anywhere — the Overview highlighted a row whose numbers were already in the comparison
  table beside it. A verb whose whole effect is to bold one line of a table it shares a page with
  is not worth the button. What a reader actually wants after choosing a plan is for the plan to
  have **happened**, which is a write to the debts, not to a pointer. Hence
  `App\Services\DebtPlanApplier` and `POST /debt-plans/{plan}/apply`. Four things about it.
  It reads the projector's **own** action walk (`derivedDebts(..., dropPaidOff: false)`) rather
  than re-running the actions, so what is written is exactly what the page projected; the
  unfiltered flag is load-bearing, because `applyActions()` normally drops a debt an action
  cleared and those are precisely the rows the apply has to write a zero onto.
  It **transplants the settings too** — strategy and `monthly_pool` are columns on
  `debt_plan_settings` for this reason alone; without them the current course could only ever be
  expressed as extra-over-minimums and half of an applied plan would silently evaporate. (Strategy
  is now inert on both sides, and the transplant carries it only so the shape stays whole.)
  A cleared debt is **frozen at its `balance_target ?? 0`, never deleted**, the clamp the
  `Account::deleting` hook and `AccountLinkReleaser` both use: whether to remove a paid-off card is
  the user's call. And it is **one-way** — no snapshot, no undo. The safety is
  `preview()`, rendered line by line into a confirm modal **up front** (the General settings tab's
  `AccountLinkReleaser` precedent), which costs nothing because the projector is query-free.
  An applied plan **stays live, editable and in the comparison table**, marked with `applied_at`
  and a dated badge. That is a deliberate choice with a known cost: its actions are still in the
  plan *and* now in the debts, so its row projects them a second time. The card says so in one
  caution line rather than the projection pretending otherwise; if that ever stops being the
  preference, hiding applied rows from `compare()` is the change, not silently dropping actions.

  Applying also writes **follow-ups** — what the reader has to go and do in the world before those
  debt rows are actually true, since a `rate_change` puts a rate on a card the issuer has not
  agreed to yet. They come from `PlanAction::enactment()` rather than from `preview()`'s diff rows,
  because an action knows *why* a balance moved and a diff row does not. Nothing computes from
  them. See `docs/enactment-rules.md` before adding an action kind or touching that method.
  The one place debt is *harder* than insurance: an insurance plan is a passive bag of policies,
  while a debt plan must **change the debts themselves** — a transfer moves balance onto a new card
  and charges a fee for it. So a plan carries **actions**: `debt_plan_actions(type, sort_order,
  params JSON)` typed by a class in `app/DebtPlanning/Actions/`, the `WidgetRegistry` /
  `GuidanceRegistry` idiom's fourth occupant, so a new kind is one class plus one `ActionRegistry`
  line and no migration. **Never remove a key from `TYPES`** — a stored row would fatal on the
  unguarded lookup; filter in `available()`. An unknown type and a missing target both **degrade
  quietly** (skipped, and the plan simply does less), the morph-lite-link rule the insurance
  projector follows — and note that *quietly* beats *helpfully*: a lump sum aimed at a deleted debt
  spends nothing rather than spilling onto a debt the plan never named, which would be a surprise
  rather than a degradation. Every action applies at **month 0**: that covers the
  moves people make against an offer in front of them and needs nothing from the simulation loop;
  timed events want an `$events` parameter and are on ROADMAP.
  `App\Services\DebtPlanProjector` is the whole of the orchestration — it clones the debts, runs
  the actions, then hands the result to an **untouched** `DebtPayoffCalculator`, which knows
  nothing about plans and keeps its own hand-checked arithmetic. Two consequences: the baseline is
  the same method with no plan at all, and **fees never enter `total_interest`** — they are carried
  separately to `total_cost`, because a one-time transfer fee appears in no payment schedule and a
  total that quietly omitted it would flatter every offer this feature exists to question.
  The calculator's `$pool` is the other half: an *absolute* monthly figure, floored at the
  committed total, as an alternative to `$extra` and never summed with it. The default pool is
  **derived** from the committed payments, so a promo that lowers a pay-by requirement shrinks the
  whole plan and hands the saving back — the defect `promoPayByRelief()` exists to report. A pool
  is the user's own budget and does not move when a rate does.
  **Deferred interest** (`debt_accounts.deferred_interest`) is a different product from a 0% APR
  and the one consumers most often mistake for it: interest shadow-accrues at the *regular* rate
  throughout the promo and is charged in full the month after unless the balance cleared in time
  (a debt paid off during the promo is already `done` and never reaches the charge). The
  never-pays-off test reads the **recurring** accrual only — a one-off retroactive posting is not a
  permanent condition, and abandoning a plan that recovers would be wrong.
  `deferredInterestAtRisk()` accrues **from today forward only**: exact for an offer being
  evaluated, a floor for a promo already running, because no promo *start* date is stored. Say so
  wherever it is printed.
- **Plan-payment inheritance rule**: a plan's **Monthly amount for debt** inherits the current
  course when blank and overrides it when set, and the default is shown as a **placeholder, never
  as a prefilled value**. `App\Models\DebtPlan::effectivePool(DebtPlanSetting)` is the one
  definition — `$this->pool() ?? $settings->pool()`, the `DebtPlanSetting::effectivePool()`
  precedent and its reasoning, since the sites agree only until one of them is edited. It stays
  **nullable**: a blank plan over a blank course names no figure at all and the calculator's
  committed floor is the right answer there.
  Blank used to mean *pay the minimums*, and nothing on any screen said so. `project()` resolved
  `$plan !== null ? $plan->pool() : $settings->pool()` — a plan never consulted the course at all —
  so null fell through to `DebtPayoffCalculator`'s `$committedTotal + $extra`, which was the
  extra-over-minimums model **retired on 2026-08-20** when `extra_payment` lost its last control.
  What survived was residue: `debt_plans.monthly_pool`'s migration comment still reads *"Null keeps
  the plan on the older extra-over-minimums model"* for a model that no longer exists. The cost was
  visible and unexplained — a $600/mo course over $210 of minimums printed *"Your current course …
  $600/mo"* on the Plans tab with a plan card reading **Monthly $210** directly beneath it, and the
  Overview's comparison table ranked the two side by side. The plan lost on a payment its owner had
  never chosen, for a reason that had nothing to do with its actions, which is the one thing that
  table exists to isolate.
  **A placeholder rather than a prefilled value is the whole mechanic, in both places it appears.**
  A placeholder posts nothing, so blank survives the round trip and the inheritance stays *live* —
  a course raised later carries its plans with it. A `value` would post back and freeze the default
  into a stored choice, indistinguishable on re-open from one the user typed. That is not
  hypothetical: it is exactly what the balance-transfer action's **planned payment** did.
  `MinimumRule::resolve()` has always fallen back to what the ticked sources cost each month
  (`BalanceTransfer`'s `$m['debt']->minimum_payment` sum), computed at projection time — and
  `seedPlannedPayment()` wrote that same sum into `field.value` on every tick, so the fallback was
  unreachable in practice and the field's own help text (*"leave it blank to keep paying exactly
  that"*) named a state the form would not let you reach. It writes `placeholder` now, and the
  `dataset.touched` bookkeeping went with the value: a placeholder cannot overwrite typing, which
  is all that guard ever did. An *edit* still renders a stored figure as a value, because a stored
  figure is a real choice. `resources/js/debt-advisor.test.js` pins both halves — the module's first
  test file. Note the seed has to be called from `show.bs.modal` as well as from the `change`
  listener: `fillActionFields()` ticks rows programmatically, which fires no `change`.
  **`DebtPlanApplier` must transplant the effective pool, not the column.** This is the trap the
  inheritance creates and it is silent: a plan following the course carries a null, and handing that
  to `debt_plan_settings` would null the very figure it was following and drop the reader to bare
  minimums — an apply that lowers a payment nobody asked to lower. `settingsDiff()` reads the same
  expression, so the existing `array_filter` on `from !== to` drops the row rather than announcing a
  move to *"not set"*. `DebtPlanApplierTest::test_applying_a_plan_that_names_no_amount_leaves_the_course_alone`
  is the pin. `DebtPlanEnactment::payment()` needed nothing: its `$to === null` guard predates this
  and an inheriting plan is exactly that case, so it emits no follow-up — pinned so it stays true.
  **The payment axis is not part of this and must not be taught to honour a plan's pool.** It sweeps
  every course at one payment by construction (`PaymentAxis::project()` builds a transient plan whose
  `monthly_pool` *is* the grid point); a course that ignored the slider would be a point, not a
  series. A plan's own intended payment belongs there as the **marker** the payment-axis rule already
  describes — and only for a plan that *names* one. An inheriting plan's marker would land on the
  course's own payment, so several of them stacked N identical dashed lines on one x, each labeled
  with a different plan name. `$row['pool_inherited']` gates it, which is why `project()` returns
  that flag rather than callers reaching for the model: it also feeds the *"from your current
  course"* / *"this plan's own amount"* line under both Monthly figures, without which a plan
  following the course and a plan that happens to name the same amount read identically. The pool
  is the *only* thing the axis withholds from a course, and reading this as "a plan's settings do
  not reach the axis" is what left its rollover switch and cascade gate dropped for a release —
  see "a course carries its own behaviour" in the payment axis rule.
- **Multi-debt action rule**: a balance transfer takes a **list** of sources and a lump sum a list
  of targets, because that is how the products are used — one 0% offer clears three cards, one
  windfall is split across two. Spelling it as N separate actions was wrong in three separate ways
  and each was invisible on screen: it pushed N hypothetical cards instead of one, charged the
  fee's floor and cap N times, and committed N copies of the same monthly payment, so a plan's
  committed total came out treble what the user would owe. The old scalar `from_debt_id` /
  `debt_id` spelling is **still read** and still valid input — rows stored before the list landed
  carry it, and a one-source transfer typed by hand should not have to be spelt as a list.
  `App\Services\OfferAnalyzer` used to write it into the transient plans behind the analyzer's
  figures, which was the sharper reason to keep reading it; it writes `sources` now (see the
  transfer-analyzer rule), so what is left is stored rows and hand input.
  Normalization lives in one private `requested()` per action and every other method reads through
  it. The markup is a **checkbox per debt whose own `name` carries the id**, with its amount input
  disabled alongside — an unchecked row then submits nothing at all, which is the whole of the
  multi-target machinery: no fieldset cloner, no array bookkeeping, and rows keep their markup
  index because the rules are `*` wildcards and a gap costs nothing.
  **A transfer's promo is optional**, both halves or neither (`required_with`), and the action
  modal opts into it with the Edit Debt modal's "Add promotional APR" block, a nested disabled
  fieldset so a closed promo neither posts nor blocks the save. Plenty of transfers are a plain
  move to a cheaper card; the analyzer, which exists to weigh a promo offer, always posts one.
  The analyzer's go-to-rate warning rides along in the modal as a popover beside the rate, shown
  only while there is a promo for that rate to come after.
  **Overrun spills, and says so.** Money that outruns its named targets used to clamp and vanish,
  which is a lie about a figure the reader still holds; it now cascades over the debts the action
  did **not** name, in the plan's own strategy order — the order the simulation would have sent it
  the following month, so spilling finds nothing the projection would not have. That is why
  `apply()` takes an `App\DebtPlanning\PlanContext` (today + strategy) instead of a bare `Carbon`;
  a context object rather than a fourth argument because the ROADMAP'd timed events want
  `start_month` in the same slot. A **named** target is never topped up by a spill: it was named
  with an amount, and quietly paying it more would make the typed figure a lie.
  `PlanAction::notices()` reports every such divergence in plain sentences. It is **advisory and
  nothing else** — the arithmetic clamps and spills on its own and a notice never blocks a save,
  the footing `account-number-hint.js` stands on.
- **Action narration rule**: the plan card renders each action through
  `DebtPlanProjector::narrate()`, which walks the plan's actions **in order over one running
  collection** and asks each for its `summary()` and `notices()` *before* applying it. The card
  used to call `summary()` with the page's untouched `$debts` for every action, so three $2,000
  lump sums on a $2,000 card all read *"Pay $2,000.00 against X"* — and the natural reading of that
  is that the engine ignored the second and third. It never did: `applyActions()` has always
  compounded them, and only the copy was wrong. This is the regression to protect; the pin is
  `PlanActionMultiTargetTest::test_stacked_actions_describe_themselves_against_the_running_balances`.
  Narrating must never move anything the caller owns, which is why it clones first and why
  `notices()` asks a copy when it wants to name where a spill lands.
- **Planned-payment rule**: the new card's monthly figure is **what you plan to pay**, not the
  issuer's minimum. The field was required and called "minimum payment on the new card", which
  asked for a number nobody has — the card does not exist yet and its minimum is a formula rather
  than a figure. `App\DebtPlanning\MinimumRule` now owns three answers in one place: an optional
  *planned* payment, an optional *required* minimum in the two shapes issuers actually quote (a
  fixed amount, the deferred-interest store-card product; or a percentage of the balance with a
  dollar floor), and the resolution `max(planned, required)` — a plan that pays less than the card
  demands is not one the issuer would allow, so it is raised rather than modeled. With neither, it
  falls back to **what the ticked sources already cost each month**, which is the rule the offer
  analyzer has always used for its new card, so the two surfaces finally agree instead of
  disagreeing about where the number comes from. "Cost" is **asked of the payoff engine**, never
  read off `minimum_payment`: `DebtPayoffCalculator::committedPayment()` is the `max(minimum,
  required)` that `simulate()` commits — so a source on a pay-by deadline is carried at what its
  deadline needs — clamped at the balance as `effectiveMinimumPayment()` clamps a stale minimum.
  `BalanceTransfer` reads it **before** moving any money (a full move leaves a source at zero, and a
  requirement solved on zero is zero), and the action modal and the analyzer render the same figure
  as `data-committed`, which is what the placeholder and the "these balances cost" readout sum. The
  bare-minimum sum it replaced was the payment axis floor's old second-definition defect again
  (`PlanActionMultiTargetTest::test_a_blank_payment_carries_a_sources_pay_by_requirement`). A
  *partial* move still counts the whole source's cost; ROADMAP carries that residue. The percentage
  is evaluated **once, at month 0**,
  against the opening balance: `DebtPayoffCalculator` has no notion of a minimum that shrinks with
  the balance, and giving it one belongs in its own hand-checked arithmetic or nowhere.
- **Debt tabs rule**: three tabs over one subject — Overview (`/debt-advisor`: the current course
  and the controls that *are* it — led by the **total owed**, the one figure the dashboard's debt
  widget always carried and the Overview did not — the "How you've been doing" history card (see
  the progress rule), the payment axis, the comparison table, the
  never-pays-off and over-budget alerts), Debts (`/debt-advisor/debts`, the inputs, the budget reconciliation, the
  promo-relief alert, and the closing avalanche-vs-snowball advice with its collapsed schedule) and
  Plans (`/debt-advisor/plans`, the named plans and their actions, over a one-line course summary).
  The Overview is **no longer read-only**, and that is the correction rather than a drift: the
  current course was rendered as a card on *both* the Overview and Plans, from the same
  `$comparison['baseline']` with the same `_capacity-warning` under it, and only the Plans copy
  carried the settings form. So the outcome was on one tab and the input that moves it on
  another — and `updateSettings` already redirected to the Overview, so Recalculate threw you off
  the Plans tab anyway. The form was functionally an Overview control rendered in the wrong place.
  Both halves now live in `debts/partials/_course-settings.blade.php` inside the Overview's card,
  and Plans keeps the yardstick as a sentence linking back, since its plan cards are still
  measured against it. `_plan-stats`'s `is_baseline` branch survives (`compare()` still omits
  `saved`/`months_saved` from the baseline row) but nothing renders it now.
  Real routes and `.active` from `routeIs()`, never Bootstrap's tab plugin, and
  `debts/partials/_tabs.blade.php` is the one place the list is declared — the insurance tabs rule,
  including **width as a property of the surface**: all three take
  `container-fluid container-cards` and a fourth would join them. There is **no switcher**, which
  is the whole point of the one-level model. Only Plans is gated, and on *debts* rather than on a
  plan. The balance-transfer analyzer is a sub-page of Plans and keeps that tab lit via the tab's
  `also` list.
  The plan **comparison is a table, not a chart** — unlike insurance, where each plan is a coverage
  *series*, a debt plan compares on scalars (months, interest, fees, total) and a chart would spend
  the page's width saying less. The analyzer's payment curve does **not** contradict this and is not
  a precedent against it: that plots one variable against a continuum, which is the case this
  reasoning does not cover. The month-by-month schedule stays **collapsed under Debts**
  rather than becoming a fourth tab, the budget report's year-by-year pattern (ship `.collapsed`
  alongside `aria-expanded="false"` for `.collapse-toggle`'s CSS label switch). It takes
  `<x-grid-zoom>` and the frozen-column treatment (`.debt-schedule` joined the `.sticky-col` block)
  because its column count is one per debt, which no breakpoint can know.
  Avalanche-vs-snowball survives as `DebtPlanProjector::strategies()`, asked of the debts the
  active plan *leaves* rather than of the raw list — a transfer changes which is cheaper. It is
  **advice at the foot of the Debts tab and nothing else**; see the strategy rule below. The
  Overview carries **one line pointing at it** — "Put anything extra toward *A*, then *B*. Payoff
  order →" — and that is a pointer, not a second copy: it names two debts and links to
  `#payoff-plan`, with no reason, no schedule and no mention of the other order. It reads the
  course's **`focus`** — `simulate()`'s month-one ranking, the order the extra is actually paid in
  — and **not `payoffs`**, the order the debts *clear*. The first build read `payoffs`, and a
  browser check caught it: on minimums alone a $250/mo car loan at 6% clears before a $90/mo card
  at 22%, so the line said "toward Car Loan" while every extra dollar went to the card
  (`test_focus_is_the_ranking_the_extra_goes_to_not_the_finishing_order` pins it). `focus` comes off
  `project(null)`, which *is* the Debts tab comparison's avalanche run with the same settings. It
  is absent with one debt and on a course that never converges (where the Debts tab draws no order
  either and *Fix this* is the next step). The Debts tab's card says the same thing at length —
  "put everything left over against whichever is top of this list" — so its two lists, and the
  payoff-order explainer's rows, are in `focus` order too, through
  `DebtPayoffCalculator::ranked()`: `payoffs` re-sorted, each debt keeping its own clearing date
  and payment, so the dates down the list need not run in order. Snowball needs it as much as
  avalanche, since a $1,200 loan at $600/mo clears ahead of the $1,000 card that its fixed
  smallest-balance order pays first. A freed payment rolls into the highest debt on the list *still
  open*, not "the next one on the list", which with a list in this order may already be gone; and
  the order is month one's, so while any promotion runs the avalanche column says it can change
  when the rate does. The Overview's *Your monthly payments* table stays in clearing order, since
  it is labelled as when each debt finishes and makes no claim about where the extra goes.
- **Strategy rule**: every projection runs **avalanche**, and **no screen asks the user to choose**.
  The picker was a `<select>` on two forms — the Plans tab's current-course settings and the plan
  add/edit modal — and it asked the reader to settle an optimization question *before they had seen
  a single number*, which is the one thing this whole feature exists to do for them. The answer was
  also almost always the same, since paying the highest rate first is the order that cannot cost
  more.
  Three consequences worth not undoing. `DebtPlanProjector::project()` passes
  `PayoffStrategy::Avalanche->value` rather than `($plan?->strategy ?? $settings->strategy)`, and
  `context()` hands the same case to `PlanContext`, so a lump sum's **spill lands where the next
  month's cascade would have sent it** — the multi-debt action rule's guarantee, which holds only
  while the two name one order. The `strategy` **columns stay** on `debt_plans` and
  `debt_plan_settings` and stay in `DebtPlanApplier`'s transplant: dropping them is a migration
  that buys nothing, and both default to `'avalanche'` already, so the validation rule simply went
  (`strategy` is no longer `required` on a plan, and `updateSettings` assigns it only if posted,
  which nothing does). And the two orders are still **computed and compared** — that is what the
  Debts tab's closing block spends itself on, reframed from a choice into an instruction: the payoff
  order to follow, then *why this order*, with the smallest-balance-first column beside it as the
  alternative rather than as an option. `PayoffStrategy::description()` is still the copy for that
  half. The pins are `DebtPlanTest::test_no_screen_asks_the_user_to_pick_a_strategy` and
  `test_a_plan_saves_without_a_posted_strategy`.
- **Promo charge-date rule**: a simulation month *m* is **charged at `today + m` months**, and every
  date-to-month conversion in `DebtPayoffCalculator` must agree on that. Interest accrues over the
  whole month on the opening balance and the payment lands at the end of it, and the schedule
  labels month *m* with `today->addMonths($month)` — so the charge date is the month's *end*, and a
  promo covers month *m* exactly while `today + m ≤ promo_ends_on`.
  `promoMonths()` used to read `1 + floor(...)` on the opposite convention while `requiredPayment()`
  floored the pay-by window with no such `+1`. The two disagreed by a month, and the disagreement
  was visible on screen: whenever `promo_ends_on` fell on or after `pay_by_date` the promo covered
  the entire pay-by window **plus a spare month**, so a debt whose payments ran past its promo end
  still reported **$0 interest**. `BalanceTransfer` holds the inverse — N months of offered promo is
  an end date N months out — and the two **must move together**, which is what keeps the analyzer's
  pinned worked example unchanged across the correction. The pin is
  `DebtPayoffCalculatorTest::test_a_payment_past_the_promo_end_accrues_the_regular_rate`, which
  fails with $0 interest on the old conversion.
  There is deliberately **no payment day-of-month**, per debt or per user, and adding one would be
  a false precision. The engine is month-grain throughout: simple monthly interest (`apr_pct / 1200`),
  no daily periodic rate, no day-count convention, and every payment already modeled at month end.
  A day selector could only ever shift a `promo_ends_on` or a `pay_by_date` across a month boundary
  — which is precisely what the convention above now decides — while implying an accuracy the
  arithmetic cannot deliver. If sub-month timing ever genuinely matters, it wants a daily balance
  loop, not a column.
- **Transfer analyzer rule**: `/debt-advisor/transfer-analyzer` answers "is this offer worth it?"
  without making anybody create a plan, by running the same projector over a **transient** plan —
  one engine, so the quick answer cannot drift from the saved one. Scoped to **the balances the
  offer would move** and nothing else: the rest of the portfolio would move every figure for reasons
  unrelated to the offer. It prints a 2×2 — stay or transfer, at today's payment or at one high
  enough to clear the promotional period — and both courses are paid the **same** each month, so the
  columns compare the offer and the rows compare the payment. The new card's minimum is therefore
  what the ticked balances already cost rather than a posted field, or a saved plan would disagree
  with the analysis that produced it — and the analyzer no longer names that figure at all, it lets
  `MinimumRule`'s own fallback derive it, which is the same answer the Plans tab's modal reaches by
  its own route (the planned-payment rule).
  That scope **used to be a single debt**, and so did the wording of this rule, which is the trap.
  The guarantee was never "one": it is that the *untouched remainder* stays out, and simulating the
  debts the offer moves **is** the offer. Both products are multi-debt in practice — a consolidation
  loan is several debts becoming one by definition, and one 0% offer routinely clears three cards —
  and the plan-action layer had taken a list of sources since the multi-debt action rule landed, so
  a plan built by hand could express an offer the page that exists to *evaluate* offers could not.
  The selection is therefore a list (`sources`, capped at `OfferAnalyzer::MAX_SOURCES` to match
  `BalanceTransfer`'s own cap), one fee is charged once on the aggregate, and one new card is
  pushed. What made this cheap is that the invariant which had leaned on a single debt was already
  gone: the payment rides on the plan's `monthly_pool` precisely because *a partial transfer leaves
  two*. A **lump sum is apportioned** across the ticked balances through `PlanContext::order()`
  rather than aimed at one — invisible on the offer course, which moves the same total however the
  cash was split, and decisive on the stay column, where paying the cheapest debt down first would
  quietly flatter the offer the reader is being asked to weigh.
  `App\Support\TransferOfferVerdict` owns the copy and is advisory only (`HistoryPlausibilityService`'s
  footing). Its ordering is load-bearing: **deferred interest outranks everything**, then **"paying
  more beats this offer"**, and only then the saving. Across realistic terms the payment level moves
  the total further than the fee does, so a tool that only compared the first row would keep
  recommending transfers to people whose actual problem is the payment. The regression pin is the
  worked example in `DebtPlanProjectorTest` and `TransferAnalyzerTest`: $6,000 at 10.4%, $150/mo,
  0% for 12 months, 5% fee — saves $365 against a 10.4% go-to rate, **loses $1,534 against 24.99%**,
  and is beaten outright by paying $525/mo and staying put. The go-to rate is the field no offer
  advertises and it swings the answer by ~$1,900; keep it required and keep it flagged in the UI.
  Two products now, not one: `App\Enums\OfferKind` adds a **consolidation loan**, which is a
  `NewDebt` paired with the `LumpSum` that spends its proceeds — the pair ROADMAP's "consolidation
  as one action" would be sugar over. The enum supplies **nouns only**; a polymorphic hierarchy
  would carry nothing else, because everything that differs between the products is already
  expressed as plan actions. The page is titled *Offer analyzer*; the route and the PHP class names
  keep the older word, which is churn without benefit.
- **Payoff constraint rule**: `balance_target` and `pay_by_date` are **not a pair**, and the modal
  block exists to say so. A target is a **floor** — it only ever *lowers* what gets paid, capping
  each payment at the distance to the target (`DebtPayoffCalculator::simulate()`), marking the
  debt `done` on arrival and withholding its payment from the cascade thereafter. A date is a
  **deadline**, and the one input in the app that *raises* a payment: `requiredPayment()` solves
  for the constant payment reaching the target by then, and `max(minimum, required)` is committed.
  Both are optional and they compose, so all four combinations are reachable — which is why this
  is a **disclosure over two independent fields and never a mode selector**. A radio group would
  have to fake an exclusivity that does not exist, or grow a fourth "both" option that admits it.
  The shell is the promotional-APR block's, already in that modal.
  Two of the four used to be **silent no-ops**: a target with no date changes no payment at all,
  and a date whose requirement lands under the minimum does nothing. The live sentence is what
  closes that, and it is **fetched, not computed in the browser** —
  `DebtPayoffCalculator::payByRequirement()` composes the same `max(minimum, required)` the
  simulation commits, so the modal cannot quote a figure the engine would not honour, and the
  promo rate step keeps one home. `POST /debts/requirement` answers about an **unsaved**
  `DebtAccount` built from whatever is typed, so it serves a debt that does not exist yet;
  validation there is deliberately lenient (a half-filled form gets an answer or a quiet null,
  never a 422) and a target above the balance reads as *absent* rather than as the error the save
  rules make of it. This is **not** a counter-example to the analyzer's unbuilt recompute
  endpoint: that one was refused for fetching a 64-point sweep per drag; this is one closed-form
  solve behind a debounce. `App\Support\PayoffConstraintNotice` owns the copy
  (`TransferOfferVerdict`'s precedent) and carries the **balance-target caveat separately**,
  because that one is not about what the fields demand. **What the date is called** follows from
  the floor: a run in which a targeted debt holds a balance ends the month the last *target* was
  met, while that balance is still owed and still being paid. So the calculator reports
  `held_balance` beside `debt_free_date`, and every screen naming the date — the Overview's tile
  and comparison table, the plan cards, the Plans tab summary, the Debts tab's order advice, the
  payment axis, the analyzer's best move and the dashboard widget — goes through
  `<x-debt-free-label>`, which says **"Targets met"** with the amount still owed instead of
  "Debt-free". The arithmetic was deliberately left alone: carrying targeted debts to $0 would
  have made the date honest by changing what every existing plan's total cost means, while the
  word was the only thing that was wrong.
- **Payment axis rule**: the payment is a **continuous input**, not two fixed levels, because the
  2×2's second column recommended a payment without ever asking whether the reader could make it —
  the defect the whole affordability layer exists to close. The machinery is
  `App\Services\PaymentAxis`, and it serves **two surfaces**: the offer analyzer (the ticked
  balances, two courses, an offer) and the Overview's **"What would paying more buy me?"** card
  (every debt, one course, no offer).
  That shared class is the transfer-analyzer rule's "the quick answer cannot drift from the saved
  one" made literal instead of maintained by hand — everything in it was already generic, and only
  `collect([clone $debt])` and one grid anchor tied it to a single debt — which is why widening the
  analyzer to a selection later cost one argument here and nothing at all in the axis. What stays behind in
  `OfferAnalyzer` is the offer: `courses()`, the fee and payment arithmetic, `bestMove()`, the 2×2
  and the verdict. The clearing payment is passed **in** as an anchor and a marker, and the
  crossover marker is **opted into with its label**, since with N plan series on one axis there is
  no single pair to swap.
  **The sweep is the most expensive ordinary page in the app, and it has a ceiling.** Every point
  on the grid is a real whole-portfolio simulation rather than a sample off a curve, which is what
  makes the answer trustworthy and also what makes the debt Overview cost more to draw than any
  other page here — and `debt.axis_plans` multiplies it by the plan count. Since 2026-09-21 the
  Overview, the retirement Overview and the analyzer's `analyze` post share one
  `expensive-page` limiter at 20/min per user (`config/finuoso.php`'s `limits` block).
  It is **a ceiling on a script, not on a reader**: nobody loads a page twenty times a minute,
  and that sentence is what picked the number. Deliberately *not* a cooldown, which is the right
  instrument for a button and the wrong one for a page — it would break the back button and break
  "change a setting and look again", which is most of what this page is for. And deliberately not
  lowered when `debt.axis_plans` is on, because reading a view preference inside a limiter is a
  database read *before* the throttle and spends part of what the throttle saves; the real answer
  for that case is caching the sweep or lowering `MAX_POINTS`. See the same split from the other
  side in the Monte Carlo rule in `docs/retirement-rules.md`.
  **A course carries its own behaviour; the axis owns only the payment.** `PaymentAxis::project()`
  builds a transient `DebtPlan` per sampled point, and for a release it hardcoded four of that
  plan's five fields — so `rollover` and `min_cascade_apr` were forced on for *every* course, and
  the only thing that crossed from a real plan was its actions list. Two plans differing solely in
  their rollover switch drew byte-identical lines, while their rows in the comparison table
  directly below diverged. The **baseline** course was the sharper half of it: series 0 ignored
  `debt_plan_settings` too, so the reader's own switches on that very page moved the current-course
  card and not the chart under it — and the impact row exists precisely to be read against that
  card, in that card's order. A course therefore takes an optional `settings` bag
  (`{rollover?, min_cascade_apr?}`), defaulted to the calculator's own defaults so the analyzer's
  two courses say nothing and get what they always got. Three fields stay out and each for its own
  reason: `monthly_pool`, because the axis *is* the pool (see the plan-payment inheritance rule —
  a plan's own figure belongs there as the marker); `extra_payment`, because the calculator ignores
  `$extra` whenever `$pool` is non-null and this always passes one, so a course honouring it would
  be honouring nothing; and `strategy`, because every projection in the app runs avalanche and a
  course naming one would be a second answer nothing reads. The gate needs no `$rollover ? … : 0`
  guard here — `DebtPlanProjector::project()` already zeroes it when the cascade it rides on is
  off. Pins: `PaymentAxisTest::test_a_course_carries_its_own_rollover_switch` and
  `test_a_course_that_says_nothing_still_rolls_payments_over`,
  `PortfolioPaymentAxisTest::test_the_baseline_line_honours_the_courses_own_rollover_switch` and
  `test_a_plans_rollover_switch_moves_its_own_line`.
  The **floor is the engine's own committed figure**, discovered by probing each course at $0.01
  and reading `monthly_total` back, then taking the lowest across courses. It used to be the
  debt's `minimum_payment` column, which ignores a pay-by date — so a debt carrying one was drawn
  from a payment the calculator silently raises and the leftmost points on its curve were
  unreachable in practice. Asking the engine removes the second definition rather than teaching it
  the same rule twice. `PortfolioPaymentAxisTest::test_the_floor_honours_a_pay_by_date_the_minimum_does_not_meet`
  is the pin.
  **The reach is not the cap**, and conflating them is what made this chart unreadable for a
  release. The cap is arithmetic — paying more than the balance in one month buys nothing — which
  makes it a fine backstop and a terrible ceiling: a portfolio carrying a mortgage caps at six
  figures a month. The top used to be whatever anchor happened to be largest, and one of those
  anchors was *clear every balance within a year*; on real data that drew an axis from $3,145 to
  **$29,500** against a funded ceiling of $2,455, so every payment the reader could conceivably
  make sat in the leftmost tenth and the rest of the chart asked what $20,000 a month would buy.
  So `reach()` sets the top from **what the reader could plausibly pay** — a little past
  `fundedCeiling()`, past what they pay today, and past anything the caller must be able to point
  at (`'reach' => [$clearingPayment]` on the analyzer, or the marker naming the offer falls off the
  edge) — floored at a **doubling of the entry payment** so a budget with no headroom still gets a
  curve with somewhere to go. That floor is deliberate: the bands are what say a region is
  unfunded, and *you cannot fund this* is a different statement from *this is not worth drawing*.
  Anchors are exact samples and are no longer a second way to set the top, which is the seam that
  let a sampling detail resize the chart.
  **The reach guarantees a taste of "can't cover", not just a graze past the ceiling.** The
  candidates term multiplies whichever is largest by 1.15, and when every candidate is small — a
  thin committed payment, a modest budget — that 15% can round away to nothing once the grid
  quantizes to its `$25`/`$50`/`$100`… step, leaving a chart that never shows a red band even
  though the budget can plainly see one. So once `capacity->blind()` is false, `reach()` also pushes
  the top to at least `fundedCeiling() + a third of the committed-to-funded span past it`, win or
  lose against the candidates term — a stretch toward red, not a claim that it is affordable.
  **The one thing that still overrides that push is the debt clearing first**: `$cap` — the
  arithmetic backstop, paying more than the balance in one month buys nothing — stays the outer
  bound, so a portfolio small enough to pay off before the reach into red would even start is never
  dragged out past its own payoff just to manufacture a red band. `PortfolioPaymentAxisTest`'s
  `test_the_axis_dips_into_the_red_once_the_budget_can_speak_to_it` and
  `test_the_axis_never_reaches_past_where_the_debt_already_clears` are the two pins, one per side of
  that trade.
  A **log axis** was the alternative — keep the reach, spend the width on the busy end. Rejected
  because once the top is honest the busy end already fills the chart, and a log scale costs the
  two things this chart reads by: round money ticks, and funding bands whose width is the size of
  the payment range they fund.
  **Which series the bands are computed over is an option, `band_series`.** `zones()` feeds
  `tierAt()` the *longest* payoff among the courses it bands over, because one background painted
  once should read conservatively — and that is right for the analyzer, whose two courses are the
  two answers the reader is choosing between. It is wrong for the Overview, where the extra series
  are the **opt-in plan lines** behind `debt.axis_plans`: a slower plan pushed the month count up,
  which pushed `draw × months` past the savings balance, which repainted the savings band red. A
  *display* toggle that appears to change what the reader can afford is the same class of confident
  wrong answer the bands exist to stop, so `DebtAdvisorController::paymentCurve()` passes
  `'band_series' => [0]` and the bands describe the course the reader is actually on. The default is
  every series, so the analyzer is untouched; `PaymentAxisTest::test_an_opt_in_plan_series_does_not_repaint_the_bands`
  is the pin.
  On the Overview the axis is the **third payment mode** and the only one that is not a property
  of a single debt: a target and a deadline constrain one debt, while how much to put toward the
  debts at all is a budget question. It was `monthly_pool`, a bare text box with nothing showing
  what the number bought; the curve is that, and **"Set as my monthly amount"** posts the chosen
  level to the same settings endpoint so there is one writer for the figure.
  **Plan series are opt-in** behind `debt.axis_plans`, and that key is the first in
  `ViewPreference::KEYS` to gate *work* rather than styling — each series is a full sweep of
  whole-portfolio simulations. Hence `data-view-pref-reload` on its control: the value decides
  what the server computes, which no amount of CSS can express. Plans reuse their
  comparison-table `slot`, so a plan is one color on both surfaces. Each plan course also
  contributes a **marker** — its own committed `monthly_total`, the comparison table's "Monthly"
  column, drawn as a dashed vertical line tinted to that same `slot` — because the axis otherwise
  only answers "what if you paid $X" uniformly across every course, and a plan's own intended
  payment is nowhere on the chart without one. A plan whose `slot` came back null (past the
  8-series palette) is skipped, the same degrade-quietly a colourless line already gets. Each such
  payment is also fed into `reach`, the analyzer's own `'reach' => [$clearingPayment]` precedent —
  a marker the caller needs to point at has to say so, or the axis has no reason to stretch past
  what today's payment and the funded ceiling already ask for and the marker falls off the edge.
  It is **its own card**, not a section inside "Your current course", because the two answer
  different questions — that card reports where today's payments land, this one asks what a payment
  you are not making yet would buy — and folded in under a rule it read as an appendix to the
  course's own figures.
  Five things hold the axis together.
  The axis is **precomputed server-side** and the slider is quantized to the sampled grid, so
  nothing printed is interpolated between two projections; `simulate()` does no queries, so ~64
  points × the courses is pure float work and one page load beats a fetch per handle position.
  The payments whose figures actually get printed — today's payment, the offer's asking payment,
  **both** ceilings — are inserted as **exact samples**, since a band edge or a quoted total landing
  on a neighboring step misstates the thing it names. The chosen payment reaches the simulation as
  the plan's **`monthly_pool`**, never by overwriting each debt's minimum — overwriting satisfied
  *both courses are paid the same each month* only while a course could hold one debt, and a partial
  transfer leaves two, which would have compared a $340/mo course against a $680/mo one. A course
  can be **unavailable without never paying off** (a loan has a contractual payment); `available_from`
  is what tells those apart, and both render as a null value. And the 2×2's two server-rendered
  columns are the ones the verdict paragraph talks about — `TransferAnalyzerTest` pins that
  agreement — so the slider drives a **third** column and never repaints those two.
- **Affordability rule**: `App\Support\PaymentAffordability` **qualifies the copy inside a verdict
  branch and never reorders branches**. The order is load-bearing and was tuned to stop the tool
  recommending transfers to people whose real problem is the payment; affordability is the other
  half of that same concern, since "pay more" advice the budget cannot fund is no more useful than
  the transfer advice it replaced. So the paying-more branch gains two forms — a savings drawdown
  named in one appended sentence, and an unfundable payment that changes the headline and drops the
  "edges back ahead" clause, which describes a payment the reader cannot make. A **null or blind**
  affordability must produce **byte-identical** copy to what the class produced before it existed;
  `TransferOfferVerdictTest` asserts that by comparing the two results *to each other* rather than
  to a literal, and that equivalence is why every pinned verdict assertion still passes unchanged.
  The **best affordable move** considers only `funded()` tiers — showing a savings drawdown is
  description, calling one *best* is the instruction the debt–savings contact rule declines to
  issue — and is null when the capacity is blind, since every payment at or below the minimums
  reads as covered and a confident "the most your budget covers is $150/mo" from a budget that said
  nothing is exactly this feature's own failure mode, inverted.
- **Offer-against-each-debt rule**: the per-debt table is N **independent** single-debt analyzes
  placed side by side, and that is *not* a breach of the scoping rule. That rule exists because
  simulating the rest of the portfolio *alongside* would move every figure for reasons unrelated to
  the offer; these introduce no cross-debt interaction at all, and an offer arrives attached to a
  card rather than to a debt, so "which of mine should I move?" is a question the reader actually
  has. The copy says the rows do not add up. Do not "fix" it into a joint simulation.
  Once the offer took a **selection**, the table's subject became the debts the reader did *not*
  tick, and the obvious next want — "would adding this one help?" — is exactly the joint figure the
  paragraph above forbids assembling. So each row carries **Add to this offer** instead, which ticks
  the box and re-submits: the same analysis with a bigger selection, computed by the same engine on
  the server. The joint question gets a real answer and the table still never adds up its own rows.
  That is the shape to reach for if any other cross-row question turns up here — re-run the
  analysis, never combine the rows.
- **Lump-sum rule (analyzer)**: a lump sum applies to **every course, not just the offer** — money
  the reader holds can be spent either way, and charging it only to the alternative would flatter
  the offer exactly as omitting the fee would; the fee rule's reasoning, applied to the other side
  of the ledger. It applies **before** the transfer, because the fee is a percentage of what moves,
  so paying down first is the cheaper ordering and the tool models the cheaper one. And it
  **reserves** the same money out of the savings band (`PaymentCapacity::withSavingsReserved`), or
  the page would spend one balance twice. A lump sum that clears the debt outright is refused with
  a sentence rather than analyzed: it is a real answer, just not one this page can draw.
- **Debt budget link rule**: `debt_accounts.category_id` (nullable, `nullOnDelete`) names the budget
  line that pays a debt, and `App\Services\DebtBudgetReconciler` turns it into the one sentence that
  makes "extra" a derived figure rather than an invented one — *you budget $600/mo, minimums
  total $210, $390 is available as extra*, with a button on the Debts tab that commits it. That
  button posts `monthly_pool` (`max(budgeted, committed_total)`), not `extra_payment` — the field
  was retired everywhere 2026-08-20 (see the ROADMAP entry on stacking it with the monthly amount
  instead of being overridden by it), so a click that used to write the reconciler's bare surplus
  now writes the whole budgeted amount, floored at what the debts actually require. It sums over
  **distinct** categories, because one "Credit Cards" line routinely pays three cards and counting
  it per debt would treble the budget, and it reads `BudgetSummaryService::ytdComparison()` rather
  than reimplementing the join. The link is an input to that figure and a label on a row — **never a
  per-debt payment override**, which would become a second competing definition of a minimum. The
  answer is *this year's* budget spread flat (budgets are annual, payoffs run for years), so the UI
  says so and it is a seed to type over, the `BackfillEstimator` precedent. It needs **no
  `AccountLinkReleaser` entry**: nothing here is a live value, so a deleted category costs the
  reconciliation its input and nothing else — which is exactly the test for whether a new link owes
  a release path.
  The reconciler also answers a sharper question than the surplus: whether the budgeted amount
  covers the linked debts' **interest** at all (`'interest'`, `DebtPayoffCalculator::
  currentMonthInterest()` summed over the same linked debts, mirroring `rateFor()`'s own month-1
  promo case). That fact is alerted on the **Overview**, not the Debts tab — the Debts tab's card
  stays the informational budgeted/minimums/surplus/actual report it always was, but a fact this
  urgent belongs beside the plan's other warnings (`_capacity-warning`, deferred-interest), which is
  where every other "is this actually going to work" signal already lives.
  **`surplus`'s `max(0, …)` has a reported other side, `shortfall`.** A line budgeted *below* its
  debts' minimums and a line with no room left are different states, and the surplus alone renders
  them identically as `0.00` — while several debts sharing one category is precisely how a user
  reaches the first, since tagging the second and third leaves the budget where it is and adds
  their minimums to the total. So the reconciler reports both, the Debts tab card names the gap
  instead of saying *"does not currently cover more than the minimums"*, and the Overview alerts on
  it beside the interest-coverage alert — same kind of fact, something about the budget itself
  rather than about a plan. A **`budgeted` of exactly 0** is a third state again and is not the
  shortfall's business: the categories carry no budget for the year at all, so the card says that
  rather than reporting a gap against a number that does not exist, and `PaymentCapacityService`
  turns it into a missing tier (see the payment-capacity rule).
  The card also renders the **per-line breakdown** the reconciler always computed and nothing
  displayed: one row per linked category with its monthly budget, the debts drawing on it, their
  minimums and the headroom. The totals above it are the sum of those rows and are unverifiable
  without them — a "Credit Cards" line paying three cards moves the surplus every time a debt is
  tagged, and no other screen says which line moved.
  **Every funding figure on that card comes from `$capacity`, never from arithmetic of its own.**
  Computing its own reach is what made it stop at the debt-budget tier and print *"$250.00/mo is
  available as extra"* one tab away from a chart banding *"Uses unallocated income — $800 to
  $6,000"* for the same budget: two answers to one question, and the chart's was right. It now
  names `unallocated` and `fundedCeiling()` — the very edge the band is drawn to — so the two
  surfaces agree by construction. The shortfall branch is the same defect from the other side: it
  asserted *"the difference is already coming out of income you have not budgeted anywhere"*
  without ever asking whether that income exists, which on an over-budgeted year is a confident
  wrong answer. `PaymentCapacityService::for()` has already netted the shortfall out of
  `unallocated` (`uncoveredMinimums()`), so what remains there *is* the answer, and it is read
  rather than assumed. And the `budgeted <= 0` branch is worded by `App\Enums\FundingGap` through
  the shared `x-funding-gap` component rather than inline — the two states reaching it need
  opposite instructions ("set up a budget" vs "budget for that category") and the hand-written copy
  gave them the same one, which is the exact drift that enum's docblock says it exists to stop.
- **Budget-adoption rule**: the Debts tab's *"Raise it to your $800.00/mo budget"* button was
  commented out of the card for a release, and the three reasons are what it now has to satisfy.
  It **asked for an action already taken** — nothing compared the budget against what the course
  actually spends, so it stood there at full strength on a course already set to the budgeted
  figure. It **never said what the current allocation was**, so pressing it was a guess. And it was
  **potentially destructive**: one click overwrote a monthly amount the user may have chosen
  deliberately with what is essentially a default.
  So: the **state line renders unconditionally** (*"Your current course puts $650.00/mo toward
  these debts"*, linking to the Overview field that owns it) and only the **button** is gated, on
  `budgetedPool - currentPool >= DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS`. That constant moved
  out of `DebtBudgetSurplusRule` and onto the reconciler so the nudge and the button share one
  cutoff — the rule's CTA lands on this very card, and a card hiding its button at a threshold the
  nudge has not reached sends the reader somewhere with nothing to do. They can still disagree at
  the margin, because a guidance rule cannot afford to run the projector and so approximates the
  floor with the linked minimums; the always-rendered state line is what makes that survivable.
  **There is deliberately no button in the other direction.** A course spending *more* than its
  budget gets the sentence (*"$50.00/mo more than you budget for them, out of income you have not
  budgeted anywhere"* — the payment axis's own wording for that tier) and no control, because
  lowering a figure the user typed on purpose to one this page derived is the destructive case the
  button was disabled over. And it names both figures inline rather than confirming: nothing here
  touches a debt, and the Overview field retypes in one go, so the confirm-modal pattern stays
  reserved for writes that change the debts themselves.
  **What the course spends is `DebtPlanSetting::effectivePool($committedTotal)`, in one place.**
  `DebtPayoffCalculator::simulate()` silently floors a pool below what the debts require, so a
  screen printing the stored value un-corrected shows a number that is not the one being run. Two
  screens print it — the Overview's *Monthly amount for debt* field, where the rule was written,
  and this card, which has to compare it against the budget — and a second ternary would agree with
  the first only until one of them was edited.
- **Debt account link rule**: `debt_accounts.account_id` (nullable, unique, `nullOnDelete`) is a
  debt's own credit card, when the user already tracks it in the ledger — the migration comment on
  `category_id` (the rule above) anticipated exactly this: "there is no live value to freeze, which
  is why *that* link needs no `AccountLinkReleaser` entry the way a ledger-account link would." This
  is that ledger-account link. Unique because two debts pointing at one card would double-count a
  single real balance; `nullOnDelete` rather than cascading, because deleting the account should
  not delete the debt it was only ever describing — the debt keeps its last-known balance, the
  ordinary behavior of a stored column whose source of truth just went away.
  Unlike the budget-category link, this one **is** a live value, so it takes the insurance
  line-item link's shape rather than the category one: the picker offers only accounts whose type
  `canBeOwed()` (`AccountType::CreditCard`/`Other`) — a checking or savings balance would read as
  "owed" as a flat zero — and `Account::owedBalance()` (`max(0, -currentBalance())`) is the
  negated, floored reading a liability needs, mirroring the non-asset branch of
  `InsuranceLineItem::accountValue()` without merging the two, since the callers differ (a `float`
  return, not `accountValue(Account)`'s kind-branching signature) and neither predates the other by
  enough to justify a shared abstraction over two call sites.
  The debt engine is **not** touched — `DebtPayoffCalculator`, `DebtPlanProjector` and every other
  consumer keep reading `debt_accounts.balance` exactly as before, because that column is what stays
  authoritative. What changes is *who is allowed to write it while linked*: `DebtAccountController`
  discards whatever `balance` was posted and substitutes `$account->owedBalance()` the moment
  `account_id` is present, on both store and update — the same trust-boundary reasoning every other
  money field in the app already crosses at the request rather than in the UI, and what keeps a
  locked-but-still-`readonly` field (never `disabled`, since a disabled field posts nothing and this
  one is `required`) from mattering even if a client tampered with it. The balance is therefore as
  fresh as the last save, not continuously live the way a savings goal's linked "saved so far" is —
  a deliberate, smaller-blast-radius choice: threading a live read through every debt projection
  site (all of which clone debts and hand them to an "untouched" `DebtPayoffCalculator` doing its
  own hand-checked arithmetic — see the debt plans rule) would touch the whole engine for a feature
  that is fundamentally a data-entry convenience. The modal itself always shows the truly current
  figure regardless, because the picker's `data-balance` is read fresh off the account on every
  `show.bs.modal`, independent of what the stored `balance` column currently holds — re-opening Edit
  is what surfaces drift, same as it would if the user re-copied the number by hand.
  **Turning Accounts off releases the link**, joining `AccountLinkReleaser`'s existing two: a linked
  debt's `balance` is reset to `$account->owedBalance()` one last time and `account_id` is nulled,
  so a debt never keeps pointing at a ledger the user can no longer see or correct. Validation
  mirrors the savings-goal account-link rule exactly: `account_id` is `prohibited` rather than merely
  hidden when Accounts is off, so a posted id cannot re-link past a hidden picker.
- **Balance freshness rule**: `balance` and `minimum_payment` are typed by hand and nothing in the
  app moves them as payments are made, so every payoff date, plan comparison and *this balance
  costs you* line is only as good as the last time somebody opened the form. **A linked debt is no
  fresher than a manual one**, which is the part that surprises people — including this document's
  own ROADMAP entry, which claimed a ledger-derived balance "is never stale". The rule above says
  what actually happens: `DebtAccountController` substitutes `$account->owedBalance()` *on save*,
  and `owedBalance()` has three callers in the whole app, none of them a projection. A link buys a
  trustworthy suggestion, not a feed.
  The answer is `/balances` (`App\Http\Controllers\BalanceReviewController`), one screen that asks
  about every such figure at once — a debt's balance and minimum, and a manual savings goal's
  saved-so-far — because opening four edit modals in turn is the friction that makes them go stale.
  `App\Services\StaleFigureReview` is what both the page and its nudge ask, so the two can never
  disagree about which records are in question.
  **The app may state what its own model implies; it may not commit it.** A linked debt is offered
  the ledger's figure, an unlinked one the payoff engine walked forward from the day it was last
  touched (`DebtPayoffCalculator::balanceAfterMonths()`, a second entry point onto
  `yearStartBalances()`' own recurrence rather than a second copy of it). Both arrive as an **offer
  behind a button**, never pre-filled and never graded: no badge, no colour on the gap, and the copy
  names the app's assumption rather than the reader's error. Pre-filling was considered and refused
  for a reason worth keeping — accepting a projection moves `updated_at`, so the app would
  manufacture freshness out of a guess, and a stale figure copied off a real statement in March is
  worth more than a confident fiction dated today. The rejected form of this was *"confirm you made
  N payments and we will deduct N × minimum"*, which fails three ways at once: there is no
  last-login signal (`docs/status-reporting.md` declines `users.last_seen_on` on purpose), payments
  are not balance reductions once interest accrues and a card in use posts charges, and
  `docs/enactment-rules.md`'s second hard constraint forbids arithmetic reading a confirmation.
  **Only ticked rows are saved, and a ticked debt is marked as checked even when nothing moved**
  (and, since 2026-10, leaves a dated **balance reading** behind — the progress rule below). Every
  row carries a confirm checkbox that starts **unticked**; editing a row ticks it for the reader,
  and a box they toggle by hand is theirs from then on, so unticking a row they changed their mind
  about survives the next keystroke (`resources/js/balances.js`). Until 2026-11 saving wrote and
  touched every row on screen, so checking two debts of five silently confirmed the other three and
  wrote a reported reading for each — corrupting the very signals this page exists to feed. An
  unticked row is dropped *before* validation, so it can neither be written nor fail the form, and a
  post with nothing ticked writes nothing and says so. A select-all box per table keeps "I looked and
  they are all still right" one click. That confirmation is
  the answer an autosaving grid can never give — `money-cell.js` issues no request for an unchanged
  cell — and it is why this is a submit-once form. `DebtAccountController::update()` now performs
  the same deliberate touch on a no-op save that `SavingsGoalController` has had since the revisit
  nudge shipped; the edit modal is the door people already use, so it matters more than the new page.
  **A ticked goal is touched when unchanged only if it has a target date.** `goal-balance-stale`
  reads a dated goal's `updated_at` as *is this balance still right*, so the tick is its answer,
  while `RevisitSavingsGoalRule` reads an **ongoing** goal's as *has the reader revisited this
  target*, which confirming a balance does not answer. Nothing else reads the column.
  **The nudge is carried where the figures are read.** `debt-balances-stale` used to reach a reader
  only through the banner, which renders on the landing page alone, so somebody who goes straight to
  the Overview never met it. The advisor's shared header now draws it on the Overview, Debts and Plans tabs (not the offer analyzer, whose sweep has a pinned query budget) through
  `<x-guidance-nudge>` and `GuidanceEvaluator::carried()` — only while it is Showing, never twice
  when the banner already has it, and answered everywhere when answered there.
  Two things are deliberately **out of scope**. `monthly_charge` is not reviewable here — the
  charge-basis rule requires re-basing to be an explicit act performed against a fresh reading, and
  a second re-basing door is exactly the bug that rule exists to prevent. And a debt at or under its
  `balance_target` is left off the page entirely: it has stopped moving by the reader's own
  instruction, `debt-paid-off` owns what to do about it, and a balance typed under a stored target
  would break the `lt:balance` invariant the edit form keeps. `App\Support\DebtFigureRules` holds
  both invariants now, because a rule enforced by one of two writers is a rule the other silently
  breaks.
- **Progress rule**: `debt_accounts.balance` is overwritten in place, so until 2026-10 nothing could
  say how far a debt had come. `debt_balance_readings` keeps the balance as it stood on each day it
  was saved — one row per debt per day, a second save replacing the first — and
  `App\Support\DebtProgress` states the gap between the reader's last two readings on the Debts tab:
  *"Since Jun 3, 2026: down $1,240.00, $380.00 more than the minimums alone would have."* Four
  decisions. **Readings are written by explicit callers, not a model hook**, because only the
  writer knows who moved the balance: the edit modal and `/balances` write `reported`, while
  `DebtPlanApplier` and `CloseoutService` (close and reopen) write `baseline` — a balance transfer
  or a close-out moves a balance without a payment, so progress is never measured *across* one,
  only from it. `AccountLinkReleaser` writes nothing, since it only freezes the figure already
  there. **It works without a ledger**, which is the point: a card paid from an account the app
  never sees is still being paid, and the reading catches it. **The comparison is against the
  minimums, not the course.** The course is a cascading whole-portfolio walk under settings that
  may have changed since the earlier reading, and one debt's readings cannot honestly rebuild what
  it promised then; `balanceAfterMonths()` — the walk `/balances` already offers — can be rebuilt,
  and it prices in interest, promotions and modelled charges, so the gap is money paid beyond what
  was required. It uses the debt's *current* rate and minimum, so terms edited between readings
  shift it; the docblock says so. **Stated, never graded** — muted, uncoloured, no badge — the stance
  the balance freshness rule above takes, and null under a whole month apart.
  **A linked card says what its ledger saw instead of what the walk predicts** — instead, never as
  well. `CardChargeObserver::paymentsBetween()` (still the only reader of transactions for a debt)
  sums the payment transfers into the card after the earlier reading's day and through the later
  one's, and the line sets that against the minimums for those months: *"down $400.00. You paid
  $900.00 into it, $600.00 more than its minimums — new charges and interest absorbed $500.00 of
  it."* Three choices keep it from confusing anybody. The **balance movement still comes from the
  readings**, never the live ledger, so "down $X" agrees with the balance printed in the same row
  rather than with a figure nobody saved. **The two clauses never share a debt**: the walk prices in
  modelled charges and observed payments do not, so a card in use can be behind on one and ahead on
  the other, and one line holding both would argue with itself. And **only transfer legs count** —
  a plain inflow is a refund as often as a payment (the gross-vs-net reasoning in the charge
  forecast rule) — with **no payment transfers seen** reading as unknown, not as $0, so the line
  falls back to the walk rather than telling somebody who records payments differently that they
  paid nothing.
  Beside it, the budget card's *"You have actually been paying about $X/mo"* now adds *"against the
  $Y/mo your course plans"* — but only when every open debt draws on a linked line
  (`DebtBudgetReconciler`'s `covers_all`), since that actual covers the linked debts alone and the
  course pays them all, and only past `MIN_MEANINGFUL_SURPLUS`.
  **The Overview's "How you've been doing" card is the same rules over the whole portfolio and
  its whole history** (`App\Support\DebtHistory`, 0.3.7, `debts/partials/_history.blade.php`),
  not a second set. The line is each month's sum of every debt's latest reading on or before
  month-end, carried forward. A debt joins at its first reading, and a finished one leaves through
  the `baseline` 0 its close-out writes, so the class never reads `closed_at` for the series. Only a
  step whose later reading is `reported` counts toward "the balances you reported came down $X".
  A `baseline` step is stated apart as movement "not counted as paid", and a debt's first reading
  is where it joined, not a payment. Finished debts are named. Linked cards add the ledger's payments
  (`paymentsBetween()`) and gross charges (`chargesBetween()`, the same transfers-excluded,
  gross-not-net reasoning) over the same window, each dropped rather than printed as $0 when the
  ledger shows nothing, and never read with accounts off. Stated, never graded: a muted
  `<x-sparkline>`, the sentences, and the two levers named ("what goes toward the debts each month,
  and what goes on the cards"). Null under two reading days or a month of span, when the card
  becomes the pointer to `/balances` that builds one.
- **Charge forecast rule**: a card being paid down is often still being *used*, and until 2026-08-26
  every payoff date in this app assumed otherwise. `debt_accounts.monthly_charge` (nullable decimal)
  is what a linked card takes on each month, and `charge_derivation` (JSON, behind
  `App\Support\ChargeDerivation`) is that figure's working — the `spend`/`spend_derivation` pair on
  `retirement_plans`, applied to the debt side. **Null means not modeled**, which is exactly the old
  behavior, so the migration moved no existing number. This closes ROADMAP's *"Re-borrowing on the
  freed card"*, which asked for precisely this: "a per-month spend figure the ledger could supply".
  **The charge-basis rule: a percentage is stored with the figure it was taken of, and re-basing is
  an explicit act.** The dial offers *Same as recent / Reduced to N% / Frozen*, but what is stored is
  `basis × pct` in dollars — the engine never sees a percentage. Without the stored basis, "reduced
  to 40%" would be re-applied to a **fresh** reading on every save, so a user who set 40% and then
  actually cut their spending would watch the app trim another 40% off the already-reduced figure,
  and again the next time. The dial would eat itself. So re-opening renders the *stored* basis and
  the *stored* percentage, pressing Save writes the number it read, and the only thing that moves a
  basis is clicking one of the two claim buttons on a fresh reading. The one seed that is not a
  click: a dial opened with **no** stored basis takes the claim it draws as chosen (*Typical month*)
  as its basis the moment the reading lands. Until 0.3.4 it drew that claim active and *Same as
  recent* ticked while the basis stayed 0, so Save wrote nothing. Seeding an empty dial moves no
  basis, and the figure is still the observation's own. `DebtChargeForecastTest::test_saving_an_untouched_forecast_is_idempotent`
  and `charge-forecast.test.js` pin the two halves. Nothing recomputes on its own — the ledger
  moving away from the stored basis is what `debt-charges-drifted` exists to mention, the same
  division of labour `retirement-spend-stale` keeps.
  **`App\Services\CardChargeObserver` is the only thing that reads transactions for a debt**, and
  `DebtPayoffCalculator` stays query-free reading a stored column — the account-link rule's
  blast-radius reasoning, unchanged. Three decisions inside it. *Complete months only*: the current
  month is excluded entirely, since three weeks read as a month understates the figure and that is
  the direction of error a debt tool can least afford. *Grouped in PHP, not SQL*, because month
  extraction is `strftime` on SQLite and `DATE_FORMAT` on MySQL and this app runs both. And **gross
  and net are both carried, because they answer different questions**: the forecast wants net (a
  refund really does reduce what the balance takes on), while "is this card being used or paid down"
  wants gross — a card payment is normally a transfer leg and excluded, but nothing makes a user
  record it that way, and a payment entered as a plain inflow nets its own month to zero. On the net
  figure alone, somebody charging $400 and paying $400 every month reads as charging *nothing*.
  **The transactor test is "does the balance clear each cycle", not "is the balance flat".** Flat was
  the first definition and it was wrong in both directions: it called a *growing* balance a
  transactor — the user this feature most needs to model — and it called a static $3,000 revolving
  balance one too, when "these payments never clear this card" is the plain truth about that account.
  So `isTransactor()` compares `closingOwed` against `transactor_cycle_multiple` months of gross
  spending. It **gates the offer, not the column**: the finding renders with its evidence and the
  dollar field stays editable, so it narrows what the app offers without deciding anything the reader
  cannot overrule. `CardChargeObserverTest` pins all three shapes.
  **Interest posted to the ledger is not stripped**, and cannot be — there is no signal separating an
  issuer's interest transaction from any other outflow, and the engine also computes interest from
  `apr_pct`, so the two double-count. The answer is disclosure: `topCategories()` puts the line on
  screen and the copy says so. Stripping it per-row is what the deferred worksheet buys.
  **Five edits in `DebtPayoffCalculator`, each load-bearing.** (1) The charge posts **after interest,
  before the payment** — the month-grain convention the promo charge-date rule already fixes, so a
  charge made during the month earns nothing until the next. (2) The never-pays-off guard reads
  `$recurringInterest + $recurringCharge`; that is a *continuation* of its existing comment rather
  than a contradiction, since the deferred posting is excluded for being one-off and a modeled charge
  is recurring by definition. (3) `never_pays_off` gains **`charge_reduction_needed`**, capped at what
  is actually charged — two levers exist now, and naming only "pay more" to somebody whose problem is
  what they keep charging is naming the harder half. (4) **A cleared card that is still charged
  reserves its charge rather than cascading its whole payment**: it has freed only the part that was
  reducing the balance, and the rest now pays the card in full each month. (5) `requiredPayment()`
  rises by exactly the charge — the algebra collapses to that, since C enters the recurrence where a
  payment does with the opposite sign and the two sums are the same Σ. `yearStartBalances()` and
  `deferredInterestAtRisk()` are separate walks and take the same posting, or a linked insurance line
  item and the advisor would owe two different figures for one card. `total_charged` is reported
  **outside** `total_interest` and `total_cost`, exactly as a transfer fee is.
  A **balance transfer does not move the charging** — the charge is a property of the card, so it
  stays on the source. That is what finally makes the analyzer see the re-borrowing failure mode.
  `PaymentAxis` needed no change: its floor probes the engine and `zones()` already tolerates a
  null-months point, so the low end simply goes null where charges outrun the payment.
  **`AccountLinkReleaser` drops the forecast rather than freezing it** — the one release that does.
  A frozen balance is still a true statement about a moment; a frozen charge is a claim about the
  future drawn from a ledger the user can no longer see or correct, and it would go on lengthening
  every payoff date with nothing on screen to explain why.
- **Payment-capacity rule**: `App\Services\PaymentCapacityService` answers *how much could this
  person actually pay each month*, and it lives in the **budget layer** because this rule's own
  successor sentence said it should — competition for one monthly pool is a budget-level allocation
  question. The debt advisor is its first consumer, not its owner. Four tiers, in a fixed order:
  `committed` (what the debts in scope already cost — a **floor**, not a band, since paying less is
  not a modellable option), `debtBudget` (the reconciler's surplus), `unallocated`
  (`BudgetRemaining::of(...)/12`, **net of the minimums no debt category covers** — see below) and
  `savings`. The two budget tiers are **disjoint and legitimately
  stack**: the debt categories sit inside Expense, so budgeted-to-debt-but-unspent and
  budgeted-to-nothing are different money. `savings` is a **stock** while the rest are flows, which
  is why `tierAt()` takes a month count — $180/mo out of $4,200 is comfortable for a year and
  impossible for four, and no threshold on the payment alone tells those apart.
  **The savings stock is one figure with a line drawn through it, and that makes five tiers rather
  than four.** For a release it was one, and one tier meant a half-funded emergency fund and a
  holiday pot $3,000 over target were the same dollars to `tierAt()`: every dollar saved, for any
  reason, at any stage, equally available to throw at a debt. That is precisely the instruction the
  debt–savings contact rule requires be *withheld*, and the copy beside it was withholding it — so
  the arithmetic and the sentence under it disagreed, and the arithmetic was the one being drawn.
  `PaymentCapacityService::savingsSplit()` returns the stock and the part of it past every target;
  `PaymentTier::SavingsPastTarget` and `SavingsInGoals` are the two bands.
  Three things about the shape. `savings` **still means the whole stock** and `savingsPastTarget` is
  a part of it, with the in-goals half *derived* (`savingsInGoals()`) rather than stored — so the
  two cannot drift, every existing reader of `savings` keeps its meaning, and
  `test_the_two_halves_always_sum_to_the_stock` is one assertion rather than a reconciliation. The
  pair is **null together**, since a null means "no goals at all" and a lone null half would make
  one state into two; a **zero** past-target figure beside a real stock is the ordinary case and a
  true statement of its own ("money is saved, none of it is spare"). And the split is drawn **per
  goal on the model** (`SavingsGoal::pastTargetAmount()`/`committedAmount()`), not summed here,
  because `HighAprVersusSavingsRule` repeats this *query* by design and must not repeat this
  *arithmetic* — two screens with different ideas of what "spare" means is worse than either being
  imperfect, the same argument that duplicated the total by call in the first place.
  A goal with **no target amount** holds nothing spare: `max(0, current - 0)` would call its whole
  balance free, which is backwards for money set aside with no stated finish line, and would also
  contradict `actualProgress()`, which answers 0.0 for exactly that goal.
  **The funded boundary did not move.** Neither savings tier is `funded()`, so
  `OfferAnalyzer`'s best-affordable-move still cannot recommend a drawdown; the split adds a better
  savings tier, it does not promote one out of savings. `PaymentTierTest` pins that as a loop over
  `fromSavings()` rather than as two literals, so a sixth tier inherits it.
  A lump sum **spends the spare half first** (`withSavingsReserved()`), which is both the order a
  reader would spend it in and the only one that keeps the halves consistent — subtracting the
  amount from each and clamping both at zero is exactly that. Leaving the spare figure intact would
  let the axis band the same dollars twice, which is that method's own bug one level down. The reconciler is
  always asked about the **whole portfolio**, never the analyzed debt alone: it sums budget over
  distinct categories, so one card out of three sharing a "Credit Cards" line reports that line's
  entire budget against one minimum.
  **`fundedCeiling()` must not move when a debt is tagged**, and for a release it did. `committed`
  counts every debt's minimum; `unallocated` is income the budget assigns to nothing. A *tagged*
  debt's minimum sits inside a budgeted Expense category and so is already out of `unallocated` — an
  **untagged** one is not, so it was counted twice, and tagging it dropped the ceiling by its own
  minimum for a labeling change that moved no money. The same mechanism is what hid the savings
  band: the ceiling sets the axis reach, the savings tier only exists above it, and a *low* ceiling
  puts the first point past it where the whole-portfolio payoff is still long, so `draw × months`
  overruns savings and the scan goes straight to `Unfunded` and sticks. Both of the shapes that
  provoked the report land there — no debt tagged (`debtBudget` null, ceiling = `committed`) and
  several debts on one line (the budget stays put while the linked minimums add up, so the surplus
  collapses to 0 and the ceiling is `committed` again).
  So every dollar of `committed` is charged to exactly one pool: `min(linked budget, linked
  minimums)` to the debt lines, the remainder netted out of `unallocated`
  (`PaymentCapacityService::uncoveredMinimums()`). `fundedCeiling()` then reduces to
  *income budgeted to nothing + budgeted to debt*, which does not care how the minimums are split
  across categories. `PaymentCapacityServiceTest::test_tagging_a_debt_does_not_move_the_funded_ceiling`
  and `test_piling_debts_onto_one_line_does_not_move_the_ceiling_either` are the two pins. The
  netting is asked of the whole portfolio and never of `$scope`, for the same reason the tier above
  is: a narrowed floor must not narrow the netting, or the analyzer's ceiling starts moving with
  whichever debt it happens to be about. A missing tier is **null with a reason**, never zero — a user
  with no budget and a user who budgets exactly their minimums are in very different situations and
  a silent zero renders them identically. That includes **linked but unbudgeted**: the reconciler
  answers as soon as any debt names a category, budget row or not, so its surplus comes back a
  confident `0.00` — which used to be enough to make `blind()` false, and a user with no budget at
  all who tagged one debt was then told every payment above their minimums was unfunded. This
  feature's own failure mode, reached by one click. `budgeted <= 0` is therefore
  null-with-a-reason, and `DebtAdvisorTest::test_tagging_a_debt_to_an_unbudgeted_category_makes_no_claim_either`
  is the pin beside the untagged one. And `blind()` — no budget tier at all — must draw **no
  bands whatsoever**, because a band built from the minimums alone claims the budget covers exactly
  the minimums. The savings boundary is **scanned over the sampled grid, not solved**: draw × months
  is not monotone in the payment, so the scan takes the first flip and clamps everything above it,
  or the band comes out striped and unactionable. That clamp is now a **rank** rather than a latch
  on `Unfunded` (`PaymentTier::rank()`, read by `PaymentAxis::zones()`), and it had to become one:
  latching Unfunded was sufficient only while savings was a single tier, since the two budget
  ceilings are monotone thresholds on the payment and the only non-monotone step was the savings
  test with nothing but Unfunded below it. Split in two, the same non-monotonicity stripes the
  *pair* — on one real axis $650/mo costs $1,210 of savings and $660/mo costs $1,200, because the
  extra payment buys a whole month off the payoff, so a spare pool of $1,205 reads in-goals,
  past-target, in-goals. `PaymentAxisTest::test_the_savings_pair_never_steps_back_up` pins it at
  those figures.
  Its **second consumer is the over-commitment warning**, built once in
  `BuildsDebtContext::debtContext()` as `capacity` so all three tabs carry it, and rendered by
  `debts/partials/_capacity-warning.blade.php` wherever a monthly figure exceeds `fundedCeiling()`
  — the current-course card, each plan card, and an *Over budget* badge in the Overview comparison
  table's Monthly column, since ranking plans on total cost alone is exactly what that column was
  added to stop. Three things carry over unchanged from the rule above. The capacity is asked about
  the **whole portfolio**, never a subset, or one shared "Credit Cards" line is reported against one
  card's minimum and the surplus comes out roughly treble. It is **advisory only** and never blocks
  a save or a recalculate, the footing `account-number-hint.js` stands on. And a **`blind()`
  capacity renders nothing at all** — not a softened warning, nothing — because a ceiling built from
  `committed` alone would tell a user who has budgeted nothing that every payment they make is
  unfunded, which is this feature's own failure mode inverted.
  `DebtAdvisorTest::test_no_budget_means_no_affordability_claim` is the pin for that half.
  Its **third consumer is the funding-gap notice** above the payment axis, `App\Enums\FundingGap`,
  decided once by `PaymentCapacity::fundingGap()` and rendered by
  `debts/partials/_payment-axis.blade.php` for both surfaces. Two facts cross into **four** states,
  and the reason they are four rather than a boolean is that each needs a different instruction and
  three different severities. `NoBudget` (nothing budgeted, nothing linked) is `alert-info` and asks
  for a **budget**, not a link: the banner used to say *"nothing in your budget is linked to your
  debts yet"* here, which is the wrong first step — a budget alone already bands the chart out of
  unallocated income, while a link alone bands nothing, and the link is optional besides. Following
  that instruction landed the reader in `LinkedNoBudget`, which is strictly worse — they did the
  optional thing and the required thing is still missing — yet rendered in the same muted tone, so
  it is `alert-warning` now. `LinkedUnbudgeted` (a link, a budgeted year, an empty linked category)
  warns for the same reason. `Unlinked` (a budgeted year, no link) is `alert-secondary`, because
  nothing there is wrong.
  The **last two are new surfaces, not recolored ones**: they are not `blind()`, so the banner used
  to vanish the moment the year held any amount and both states said nothing at all. That is also
  the constraint on their copy — **the bands are on screen there**, so neither may say the funding
  bands are missing, which the first two may and do. `FundingGapTest` fences that sentence to the
  two blind cases, since composing all four from one fragment plus a flag is exactly how the wrong
  half would get reused.
  The copy lives on the enum rather than at the call sites because it was at the call sites and had
  **already drifted** — *"The curve is still real"* on the Overview against *"The curve below is
  still real"* in the partial's default — while the Overview re-derived from `DebtBudgetReconciler`
  a fact the capacity was already carrying. Carrying it needs one new field, `debtsLinked`, because
  `debtBudget` is null for *both* "nothing linked" and "linked to an unbudgeted category" and those
  two want opposite instructions; `withSavingsReserved()` rebuilds the object field by field and so
  must thread it through, or the analyzer's banner flips instruction the moment a lump sum is
  entered (`PaymentCapacityServiceTest::test_reserving_savings_keeps_the_link_flag`).
  `forContributions()` sets it too now: a retirement account names the budget line that funds it,
  so **all four states happen on the contribution axis as well**, and the enum carries a second
  complete set of copy for that surface picked by `App\Enums\FundingSurface`. Two sets rather than
  one sentence taking a noun, for the drift reason above — and because Unlinked is genuinely milder
  there, a pre-tax payroll deduction being invisible to the budget by construction. See the
  shared-capacity rule in `docs/retirement-rules.md`.
- **Close-out rule**: a debt that has been paid off is **closed out**, and `debt_accounts.closed_at`
  is what finally answers a decision this app has been deferring. `DebtPlanApplier` freezes a
  cleared debt at its `balance_target ?? 0` and refuses to delete it because *"whether to remove a
  paid-off card is the user's call"*; `docs/enactment-rules.md` lists a `cleared` debt as emitting
  no follow-up on the grounds that *"closing the card is a decision the confirm modal already hands
  back"*. Until now the only call on offer was **Remove**, so a paid-off card sat at the **top** of
  the Debts tab (`orderByDesc('apr_pct')`, so a cleared 22.9% card led the list) keeping its stale
  positive `minimum_payment` — which `DebtBudgetReconciler` (`:80`, `:99`) and
  `PaymentCapacityService` (`:86`, `:164`) both went on summing into `committed`.
  **`open()` on `BuildsDebtContext` is the whole enforcement.** All four of those consumers read the
  *passed collection* rather than querying, so one scope takes a closed debt out of every
  projection, every budget reconciliation and every capacity tier at once. That is the payoff for a
  seam that already existed; the rest of the sweep is pickers and widgets.
  **Life insurance is the deliberate exception and keeps reading closed debts.** A paid-off debt's
  `yearStartBalances()` is all zeros, which is *true* — the liability is gone, and the needs
  projection correctly stops counting it. Hiding it would flip an existing `debt_payoff` line item to
  a **broken link** badge, claiming the row is misconfigured when it is merely finished. This is the
  category-archive entry's *"Reports must keep showing it"* case, and only the link **picker** and
  the needs wizard's liability seeds filter.
  **A closed debt's asset stays in net worth.** `asset_id` names the home or car a loan paid for,
  and the value lives on the asset's own row precisely so that `open()` removing the debt here
  cannot remove it too. The close-out dialog says so in one sentence. See `docs/asset-rules.md`.
  **`closed_balance` is what Reopen restores**, and nothing else is touched: the minimum, the budget
  category and the account link all stay, which is what makes reopening restore the debt rather than
  a husk of it. One bug the sweep found and fixed: `AccountLinkReleaser::linkedDebts()` had no
  `open()`, so turning Accounts off would have written `owedBalance()` back onto a **closed** debt
  and revived it. The goal half needed none — closing a goal detaches its accounts, so a closed goal
  never satisfies `has('accounts')`.
  **A closed debt is not editable and is still deletable.** `authorizeDebt()` 404s (cheaper than
  making `minimum_payment`'s `required|gt:0` and `balance_target`'s `lt:balance` answer for a $0
  row — the cleared-debt exemption beside it already records how awkward that is), while `destroy()`
  goes through a bare `owns()` instead.
  **The guidance half is `debt-paid-off`**, the data-backed core of catalog 1.9 `payoff-freed-payment`
  and 7.5 `debt-freed-payment-idle` — *"the single highest-leverage moment in anyone's plan, and it
  passes unremarked today"*. It needed neither of the things those entries were waiting on (a
  rollover flag, the unbuilt extra-payment stacking redesign): the moment itself is what is worth
  naming. It quotes the **stored** minimum rather than `effectiveMinimumPayment()`, whose clamp
  answers $0 for precisely the debt this rule fires on and would report that finishing it frees
  nothing. `DebtPlanApplier` deliberately gains **no** close-out offer of its own — adding a second
  decision inside a one-way confirm modal muddies it, and this rule picks the moment up on the next
  snapshot, which *is* the hand-back the enactment doc describes.

- **Debt–savings contact rule**: the two features meet in exactly **five** places and none is a
  link. (It said *three* until 2026-09-08 and *four* until the close-out shipped. The count was already wrong when
  `GoalTargetSource::DebtBalances` shipped on 2026-09-07 reading `debt_accounts.balance`, and gating
  that source added the rate columns to what it reads — so the fourth contact is recorded below
  rather than left to be rediscovered.) A lump-sum action may be **seeded** from a goal's `currentAmount()` (`App\Support\GoalSeeds`,
  shared by the Plans tab's action modal and the analyzer's lump-sum field) — the number is captured
  into the params on click and never read again; `HighAprVersusSavingsRule` reads both sides and says
  a sentence; and `PaymentCapacityService` reads a savings **total** to band the payment axis.
  The third is not a debt page reading savings, which is the distinction that keeps this rule
  coherent: the capacity service is a budget-layer service, the surface this rule itself named as
  where the useful version belongs, and it reads the same stock by the **same call** as
  `HighAprVersusSavingsRule` so the two can never quote different totals for "what you have saved".
  **No debt page may read `SavingsGoal` directly** — it asks the capacity service, or `GoalSeeds`.
  Both of those readers now take a **split** rather than a total, and the rule's copy is what the
  split was for. It used to quote one figure and then hedge about all of it — *"keep enough back for
  emergencies"* is the right warning and a useless instruction, because it does not say how much
  *enough* is. `SavingsGoal::pastTargetAmount()` does, so the nudge names that figure as the part no
  goal is counting on. (It used to fire anyway where nothing was past a target, and say so; since
  the emergency-fund ladder it fires on surplus only, and a reader whose savings are all still
  doing a job hears nothing from it.) This is the
  rule finally able to say what it means without issuing the instruction it declines to issue; it
  changes no arithmetic on either side of the contact, only what each side can see.
  **The second contact is now three rules sharing one reading, and still one contact.** Since
  2026-12-04 `emergency-cushion` and `debt-goal-deadline` sit beside `HighAprVersusSavingsRule`,
  and all three read both sides through `App\Support\EmergencyLadder` (or, for the deadline rule,
  the `DebtBalances` pairing the reader configured) and say a sentence. None is a debt page and
  none writes, so the shape is the same as before: guidance reading both sides. What moved is the
  *line*: in the ladder's Payoff stage the emergency fund's money above its cushion is offered,
  where before only money past a target was. The capacity service and `PaymentTier` deliberately
  keep the old split, so the analyzer still never recommends a drawdown. See the emergency-fund
  ladder rule in `docs/savings-goal-rules.md`.
  The **fourth** is the newest and runs the other way round: `App\Support\SavingsVersusDebt` reads
  `debt_accounts`' balance and rate columns to answer whether saving cash *beside* those debts loses
  money, and gates `GoalTargetSource::DebtBalances` on the answer. It is a **savings** surface
  reading debt, which is what leaves this rule's real constraint intact — *no debt page may read
  `SavingsGoal` directly* is untouched, and nothing here reads a goal at all. It exists because the
  alternative was the app arguing with itself: an ungated debt-payoff savings target invites exactly
  what `HighAprVersusSavingsRule` warns against, and funding the goal the app suggested would trip
  the nudge telling the reader to spend it. The rate it reads is `DebtAccount::currentApr()`, which
  moved off `PlanContext` for this caller — a savings service has no business building a
  debt-planning context to ask what a debt costs today. Note its threshold is the cash rate rather
  than this rule's neighboring 15%, and the two must **not** be unified: the reasoning is the
  cross-feature sources rule in `docs/savings-goal-rules.md`, which is also where the removal of
  `RetirementShortfall` is recorded.
  The **fifth** is the close-out, and it is the one that looks most like the link this rule
  refuses and is not. `App\Support\CloseoutPartners` offers each side the other's open records, and
  `App\Services\CloseoutService` may write both in one transaction — finishing a goal against the
  debt its money paid off. What makes it allowed is that it is a **moment, not a link**: it writes
  both records once and then neither recomputes from the other, so it owes `AccountLinkReleaser`
  nothing, because after it runs there is no live value left to release. That is exactly the ground
  this rule's own refusal stands on — a bidirectional link was declined for *"re-answering a
  question that stops changing the moment the money moves"*, and this **is** that moment.
  `CloseoutPartners` exists so the constraint below survives literally as well as in spirit: the
  debt page learns about goals from it, never by reading `SavingsGoal`. `GoalSeeds` is deliberately
  left alone — its pairs carry no id on purpose, and that id-lessness is a large part of why the
  lump-sum seam is safe; a close-out needs to write to what it names, which is a different promise
  and gets a different method.
  There is still no column on either model and no release path, because a live
  debt↔goal link would be the app's third cross-feature link and its **first bidirectional** one
  (the goal funds the lump sum; the lump sum changes the goal), all to keep re-answering a question
  that stops changing the moment the money moves. The genuinely useful version — competition for one
  monthly pool — is a budget-level allocation question and does not belong behind a debt page. Note
  the rule's copy states the comparison and names the emergency-fund caveat rather than issuing the
  instruction the arithmetic alone would support: clearing 22% debt with 4% savings wins on paper
  every time and is still wrong for someone who then re-borrows it at the same rate.
  **`/balances` is a co-location, not a sixth contact, and the count stays at five.** Every one of
  the five above is a place where one side's *arithmetic or copy reads the other's data*. The
  balance review does none of that: `App\Services\StaleFigureReview` reads each side
  independently, asks about each independently, and the controller writes each independently, with
  no figure on the page derived from, compared against, or even adjacent to a figure from the other
  feature. That is the constraint rather than an observation of today's markup — **no figure on
  that surface may be computed from, compared against, or named in the same sentence as a figure
  from the other side.** The moment it says *your savings could clear this debt*, it is contact six
  and needs the close-out's justification. Recorded here rather than left out because this rule's
  own history is of a count that was wrong twice; a reader who greps for `SavingsGoal` and finds a
  new file deserves an answer instead of the question.

## Guidance

`debt-never-pays-off` (`app/Guidance/Rules/DebtNeverPaysOffRule.php`) reads the current-course
baseline `DebtPlanProjector::project(null, ...)` already returns — the same call `compare()` and the
Overview tab make — and states the arithmetic fact plainly when payments do not cover interest, quoting
`monthly_increase_needed`. Catalog item 1.1, and the catalog's own words for it: "the single most
important unbuilt nudge in the app."

`debt-payment-underbudgeted` (`app/Guidance/Rules/DebtPaymentUnderbudgetedRule.php`) is
`DebtBudgetSurplusRule`'s mirror, reading the other half of the same `DebtBudgetReconciler::forUser()`
call — `shortfall` rather than `surplus`. The two are mutually exclusive by construction
(`max(0, ...)` on each side of one subtraction), so at most one of the pair ever fires for a given
user. Catalog item 1.10; its data gap (a real per-debt budget-category link rather than
`group_name` text matching) was already closed by `debt-budget-surplus`, and `shortfall` was already
sitting in the reconciler's return array, unread, before this rule existed.

`debt-plan-unapplied` (`app/Guidance/Rules/DebtPlanUnappliedRule.php`) is the debt mirror of
`retirement-strategy-unapplied` (see the milestone rule in `docs/retirement-rules.md`): a saved-but-
unapplied `DebtPlan` that projects materially better (10%, the same floor) than the current course,
surfaced with the interest saved and months gained, CTA to the Plans tab rather than to the apply
action itself — applying is a destructive one-way write gated behind its own confirm modal, so the
nudge can only point at the review page, never trigger `DebtPlanApplier` directly. Not catalog item
1.5 `strategy-costs-more` (avalanche vs. snowball *within* the current course); this compares a saved
plan against the current course, and is a new catalog entry, 1.6. Reuses
`DebtPlanProjector::compare()` rather than a second simulation. One case needs its own branch: when
the baseline itself never pays off, `saved` is a delta against a null `total_cost` and so is always
null — the rule instead picks the cheapest unapplied plan that clears `never_pays_off`, since turning
"never pays off" into "pays off" is the clearest improvement there is and wins regardless of dollar
figures.

`debt-balances-stale` (`app/Guidance/Rules/DebtBalancesStaleRule.php`) is catalog item 1.8, and the
hygiene half of the balance freshness rule above: a figure nothing has moved in
`config('finuoso.debt.balance_stale_months')` months, with every payoff date compounding from it.
Two departures from the catalog's own wording, both deliberate. It is scoped to **unlinked** debts
(`whereNull('account_id')`), which makes it disjoint from `debt-charges-unmodelled` and
`debt-charges-drifted` by construction rather than by a priority tiebreak — the bar every recent
rule in this family has had to meet while per-family suppression is unbuilt — and is the honest
line besides, since for a linked debt the app can simply read `owedBalance()` and offer it.
`requiresAccounts()` stays **false**: with Accounts off every `account_id` has been nulled, so those
readers hold nothing but unlinked debts and are exactly who this serves. And the signal is the
**candidate set**, not `max(updated_at)`. `retirement-balances-stale` may use `max` legitimately
because those accounts sum into one pot; debts are independent records each feeding its own payoff
date, so under `max` renaming one card yesterday would silence the rule while four mortgages rot.
The copy branches on count and quotes the **oldest** date. Cadence is `Monthly` with a 90-day snooze
rather than the F-class table's `Annually`, because a three-month question answered annually sleeps
through three quarters of the drift it exists to notice.
