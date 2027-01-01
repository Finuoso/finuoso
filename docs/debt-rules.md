# Debt advisor rules

The load-bearing reasoning behind the debt advisor (`/debt-advisor/*`, `app/DebtPlanning/`,
`DebtPayoffCalculator`, `DebtPlanProjector`).
Read this before changing anything on those screens or in that service layer.

- **Payoff engine**: `DebtPayoffCalculator` is a query-free month-by-month avalanche/snowball walk.
  A promotional APR steps up when the promo ends, and avalanche re-ranks every month. A balance
  target is the debt's plan endpoint, and its payment stays reserved unless the target is $0. A
  pay-by date commits `max(minimum, required)`. `$rollover` (on by default) cascades freed payments
  in strategy order; off, they leave the plan, including what a debt leaves unused in the month it
  clears. `$minCascadeApr` keeps extra and freed payments off any debt whose current promo-aware
  rate is below it. `$highRate`, the reader's high-interest rate, turns on the promo deadline rule
  below. Results carry a per-month `schedule`, whose `idle` is what the plan leaves unspent that month.
  `promoPayByRelief()` reports how much a promo lowers a pay-by payment, and that drop shrinks the
  pool, which is why adding a promo can *raise* plan-wide interest. `yearStartBalances()`, a
  standalone Jan-1 series for one debt, feeds linked insurance rows and the retirement spend
  worksheet.

- **Finished-payments rule**: what happens to the money a finished debt frees is the reader's choice,
  three ways (`App\Enums\RolloverScope`): **Every debt**, **High-interest debts only**, or **Don't
  roll**. It is one choice over two stored columns, `rollover` and `min_cascade_apr`, so nothing was
  migrated and a plan keeps its own. Under *High-interest debts only* the extra obeys the same limit,
  and what has nowhere to go is the reader's to save, which every screen that shows the choice says.
  **Your high-interest rate** (`debt_plan_settings.high_interest_apr`, blank reads as
  `DebtPlanSetting::DEFAULT_HIGH_RATE`, 8%) is the one line for "expensive" across the debt and savings
  advice: this choice, the promo deadline rule, and every guidance rule through
  `EmergencyLadder::highRate()`. **Why one:** the advisor once ranked a 12% loan first while the savings
  nudges, at 15%, told the same reader to save instead. Changing the rate moves the limit on the course
  and on each plan that was using the old one. `App\Services\RolloverComparison` runs the same monthly
  amount all three ways for the Overview's card. *Every debt* always costs the least interest, so the
  card says that and shows beside it when money starts coming back; it recommends none of them.

- **Promo deadline rule**: a 0% card is not urgent, but it has a date, and the date can be met by
  paying the card down **or by saving the money in a goal**. So its place is worked out and never simply
  first or last. With `$highRate` given, after the minimums the extra goes to:
  1. a **deferred-interest** card that would miss its date, since missing it charges the whole term;
  2. debts at or above the high-interest rate;
  3. a waived promo card's monthly share of what clears it in time, ranked with the remaining debts at
     the rate it will step up to.

  `simulate()` runs **without** the first step and adds it only when deferred interest was charged, then
  keeps the cheapest run. **Why:** racing a card that would have cleared anyway cost $8 more than
  waiting. This reorders payments only for someone with a promo card.
  - **A goal that names the card is its payoff plan**, under all three choices.
    `App\Support\PromoGoals::onto()` reads the goals whose target is *Clearing a debt outright* for that
    debt and attaches what each will hold by the date. The card then gets its regular payment, and the engine pays
    the goal's money in on the last month of the promotion (`from_savings`), never more than the goal will
    hold and never counted as part of the monthly amount. A goal naming no debt covers nothing: the app
    does not guess from its name. A goal that falls short is reported as short, and the card is **not**
    then quietly paid from the monthly amount.
  - **The Overview's *Promotional rates and their deadlines* card** (`App\Services\PromoOutlook`) gives
    each card one of four answers (`App\Enums\PromoStatus`), with both ways to fix a miss: pay so much on
    it, or keep the regular payment and save so much. *Save for it* opens the New Goal dialog filled in
    (`/savings-goals?save_for={debt}`).
  - **The offer analyzer ignores goals**, on purpose: it asks what an offer does to a balance, and money
    saved elsewhere is not part of either answer.

- **Regular-payment rule**: a mortgage or a car loan belongs in the app, since net worth, life insurance
  and retirement all read it, but the reader may have no intention of paying it off early.
  `debt_accounts.regular_payment_only` says so. Such a loan gets **no extra**, is run **on its own**
  (`DebtPayoffCalculator::keptLoans()`), and is paid **on top of** the monthly amount. The app used to
  tell readers to leave these loans out, which fixed the payoff order by making three other tools wrong.
  - **It never moves another debt's date, until it ends.** Then its payment joins the monthly amount
    under the finished-payments rule, the unused part of its last payment included, or leaves the plan
    under *Don't roll*. A loan held at a balance target frees nothing.
  - **The headline is about the debts being paid down.** `months`, `debt_free_date`, `total_interest`
    and `monthly_total` all leave these loans out; `kept` lists each with its own end, and
    `kept_monthly` is what they take. A 2055 mortgage would otherwise be the answer to "when are my
    cards gone". So the word over that date is *Paid down by* rather than *Debt-free*
    (`debt-free-label`'s `kept`), and the screens print the monthly figure **with** these payments in it.
    When **every** debt is one (`only_kept`), the last loan's end is the date, *Debt-free* is right
    again, and the payment chart and the monthly amount stand down.
  - **Ticking the box moves a typed monthly amount** (`App\Services\DebtMonthlyAmount`), on the course
    and on each plan with its own, and the save says so. **Why:** left alone, a $1,450 mortgage payment
    would stay in the amount and the projection would send it to the cards.
  - **Its budget line offers no spare.** What a mortgage line holds past the payment is escrow, so
    `DebtBudgetReconciler` reports it as `beyond` and keeps it out of `budgeted` and `surplus`. A line
    below the payment is still short. `PaymentCapacity::$committed` leaves the loan out, and its payment
    still comes off unallocated income when no line covers it.
  - **The savings advice skips it** (`DebtAccount::payingDown()`, `EmergencyLadder`): "pay this down
    first" is no answer for a debt the reader has said they will not pay down early.
  - **The offer analyzer clears the flag on its own copies**, since there the reader is asking what paying
    that loan would do.
  - **Existing debts were left alone**, so no projection moved on upgrade. A **new** debt linked to an
    account of type Loan starts ticked, until the reader touches the box.

- **Debt plans rule**: the debt advisor has **one level, not two**, and that is the deliberate
  difference from the insurance planner. Insurance needs *scenario × plan* because a household
  carries several deaths at once, each permanently real; debt has exactly **one situation and many
  possible responses**, so only the middle layer transplants. `debt_plans` is the analogue of
  `insurance_policy_plans` — named, reusable, N compared at once — and there is **no
  `debt_scenarios` table**; do not add one. `debt_plan_settings` (`user_id` unique) is the one
  implicit scenario: it *is* the **current course**, today's debts run at its own monthly pool,
  extra payment, rollover and cascade gate. `slot` is assigned positionally from the user's **full**
  name-ordered plan list (baseline owns slot 1, plans take 2…8) so a plan keeps its color whichever
  subset is on screen.
  There is **no "active plan" pointer, and adding one back would be a regression.** One existed for
  a release and changed no figure anywhere — it bolded a row of a table on the same page. What a
  reader wants after choosing a plan is for it to have **happened**, which is a write to the debts:
  `App\Services\DebtPlanApplier` and `POST /debt-plans/{plan}/apply`. Four things about it.
  It reads the projector's **own** action walk (`derivedDebts(..., dropPaidOff: false)`) rather
  than re-running the actions, so what is written is exactly what the page projected; the
  unfiltered flag is load-bearing, because `applyActions()` normally drops a debt an action
  cleared and those are precisely the rows the apply has to write a zero onto.
  It **transplants the settings too** — `monthly_pool` (and the inert `strategy`) are columns on
  `debt_plan_settings` for this reason alone, or half of an applied plan would silently evaporate.
  A cleared debt is **frozen at its `balance_target ?? 0`, never deleted** — the clamp the
  `Account::deleting` hook and `AccountLinkReleaser` both use — because removing a paid-off card is
  the user's call (the close-out rule). And it is **one-way**: no snapshot, no undo. The safety is
  `preview()`, rendered line by line into a confirm modal **up front** (the `AccountLinkReleaser`
  precedent), which costs nothing because the projector is query-free.
  An applied plan **stays live, editable and in the comparison table**, marked with `applied_at`
  and a dated badge. The known cost: its actions are in the plan *and* now in the debts, so its row
  projects them a second time, and the card says so in one caution line. If that stops being the
  preference, hide applied rows from `compare()`; never silently drop actions.

  Applying also writes **follow-ups** — what the reader has to go and do before those debt rows are
  true, since a `rate_change` puts a rate on a card the issuer has not agreed to yet. They come from
  `PlanAction::enactment()` rather than from `preview()`'s diff rows, because an action knows *why*
  a balance moved. Nothing computes from them. See `docs/enactment-rules.md` before adding an action
  kind or touching that method.
  The one place debt is *harder* than insurance: a debt plan must **change the debts themselves** —
  a transfer moves balance onto a new card and charges a fee. So a plan carries **actions**:
  `debt_plan_actions(type, sort_order, params JSON)` typed by a class in
  `app/DebtPlanning/Actions/`, the `WidgetRegistry` / `GuidanceRegistry` idiom, so a new kind is
  one class plus one `ActionRegistry` line and no migration. **Never remove a key from `TYPES`** —
  a stored row would fatal on the unguarded lookup; filter in `available()`. An unknown type and a
  missing target both **degrade quietly** (skipped; the plan simply does less), and *quietly* beats
  *helpfully*: a lump sum aimed at a deleted debt spends nothing rather than spilling onto a debt
  the plan never named. Every action applies at **month 0**, which covers the moves people make
  against an offer in front of them; timed events are deferred.
  `App\Services\DebtPlanProjector` is the whole of the orchestration — it clones the debts, runs
  the actions, then hands the result to an **untouched** `DebtPayoffCalculator`, which knows
  nothing about plans and keeps its own hand-checked arithmetic. So the baseline is the same method
  with no plan at all, and **fees never enter `total_interest`** — they are carried separately to
  `total_cost`, because a one-time transfer fee appears in no payment schedule and a total that
  omitted it would flatter every offer this feature exists to question.
  The calculator's `$pool` is an *absolute* monthly figure, floored at the committed total, as an
  alternative to `$extra` and never summed with it. The default pool is **derived** from the
  committed payments, so a promo that lowers a pay-by requirement shrinks the whole plan — the
  defect `promoPayByRelief()` exists to report. A pool is the user's own budget and does not move
  when a rate does.
  **Deferred interest** (`debt_accounts.deferred_interest`) is a different product from a 0% APR
  and the one consumers most often mistake for it: interest shadow-accrues at the *regular* rate
  throughout the promo and is charged in full the month after unless the balance cleared in time.
  The never-pays-off test reads the **recurring** accrual only — a one-off retroactive posting is
  not a permanent condition. `deferredInterestAtRisk()` accrues **from today forward only**: exact
  for an offer being evaluated, a floor for a promo already running, because no promo *start* date
  is stored. Say so wherever it is printed.

- **Plan-payment inheritance rule**: a plan's **Monthly amount for debt** inherits the current
  course when blank and overrides it when set, and the default is shown as a **placeholder, never
  as a prefilled value**. `App\Models\DebtPlan::effectivePool(DebtPlanSetting)` is the one
  definition — `$this->pool() ?? $settings->pool()`, the `DebtPlanSetting::effectivePool()`
  precedent. It stays **nullable**: a blank plan over a blank course names no figure, and the
  calculator's committed floor is the right answer there. Blank used to mean *pay the minimums*,
  silently, so a plan lost the comparison on a payment its owner never chose — the one thing that
  table exists to isolate.
  **A placeholder rather than a value is the whole mechanic, in both places it appears.** A
  placeholder posts nothing, so blank survives the round trip and the inheritance stays *live*; a
  `value` would freeze the default into a stored choice. The balance-transfer action's **planned
  payment** did exactly that: `seedPlannedPayment()` wrote the sources' cost into `field.value` on
  every tick, so `MinimumRule::resolve()`'s fallback was unreachable. It writes `placeholder` now;
  an *edit* still renders a stored figure as a value, because a stored figure is a real choice.
  `resources/js/debt-advisor.test.js` pins both halves. The seed is called from `show.bs.modal` as
  well as from `change`: `fillActionFields()` ticks rows programmatically, which fires no `change`.
  **`DebtPlanApplier` must transplant the effective pool, not the column.** A plan following the
  course carries a null, and handing that to `debt_plan_settings` would drop the reader to bare
  minimums. `settingsDiff()` reads the same expression, so the `from !== to` filter drops the row
  rather than announcing a move to *"not set"*.
  `DebtPlanApplierTest::test_applying_a_plan_that_names_no_amount_leaves_the_course_alone` is the
  pin. `DebtPlanEnactment::payment()`'s `$to === null` guard already emits no follow-up for it.
  **The payment axis must not be taught to honour a plan's pool.** It sweeps every course at one
  payment by construction (`PaymentAxis::project()`'s transient plan's `monthly_pool` *is* the grid
  point). A plan's own payment is a **marker** there, and only for a plan that *names* one —
  inheriting plans would stack identical dashed lines on one x. `$row['pool_inherited']` gates it,
  and also feeds the *"from your current course"* / *"this plan's own amount"* line under both
  Monthly figures. The pool is the *only* thing the axis withholds from a course (the payment axis
  rule's "a course carries its own behaviour").

- **Multi-debt action rule**: a balance transfer takes a **list** of sources and a lump sum a list
  of targets, because one 0% offer clears three cards and one windfall is split across two. N
  separate actions pushed N new cards, charged the fee's floor and cap N times and committed N
  copies of the payment. The old scalar `from_debt_id` / `debt_id` spelling is **still read** —
  stored rows carry it, and a one-source transfer typed by hand need not be a list.
  Normalization lives in one private `requested()` per action. The markup is a **checkbox per debt
  whose own `name` carries the id**, with its amount input disabled alongside, so an unchecked row
  submits nothing: no fieldset cloner, no array bookkeeping, and gaps in the index cost nothing
  because the rules are `*` wildcards.
  **A transfer's promo is optional**, both halves or neither (`required_with`), behind the Edit Debt
  modal's "Add promotional APR" block, a nested disabled fieldset so a closed promo neither posts
  nor blocks the save. The analyzer's go-to-rate warning rides along as a popover beside the rate,
  shown only while there is a promo for it to come after.
  **Overrun spills, and says so.** Money that outruns its named targets cascades over the debts the
  action did **not** name, in the plan's strategy order — where the simulation would have sent it
  the following month. That is why `apply()` takes an `App\DebtPlanning\PlanContext` (today +
  strategy). A **named** target is never topped up by a spill: it was named with an amount.
  `PlanAction::notices()` reports every divergence in plain sentences, and is **advisory only** —
  a notice never blocks a save, the footing `account-number-hint.js` stands on.

- **Action narration rule**: the plan card renders each action through
  `DebtPlanProjector::narrate()`, which walks the actions **in order over one running collection**
  and asks each for its `summary()` and `notices()` *before* applying it. Called against the
  untouched `$debts`, three $2,000 lump sums on a $2,000 card all read *"Pay $2,000.00 against X"*,
  which reads as the engine ignoring two of them; it never did. The pin is
  `PlanActionMultiTargetTest::test_stacked_actions_describe_themselves_against_the_running_balances`.
  Narrating must never move anything the caller owns, which is why it clones first and why
  `notices()` asks a copy when it names where a spill lands.

- **Planned-payment rule**: the new card's monthly figure is **what you plan to pay**, not the
  issuer's minimum, which is a formula for a card that does not exist yet. `App\DebtPlanning\MinimumRule`
  owns three answers: an optional *planned* payment, an optional *required* minimum in the two shapes
  issuers quote (a fixed amount, or a percentage of the balance with a dollar floor), and the
  resolution `max(planned, required)` — a plan paying less than the card demands is raised rather
  than modeled. A blank *planned* payment is **what the balances that move already cost each month**,
  the offer analyzer's rule too, and it is held to the requirement like a typed one: a card asking
  $25 used to cut a blank $150 payment to $25, under a form promising the larger. "Cost" is **asked of the payoff
  engine**, never read off `minimum_payment`: `DebtPayoffCalculator::committedPayment()` is the
  `max(minimum, required)` `simulate()` commits, so a source on a pay-by deadline is carried at what
  its deadline needs, clamped at the balance. `BalanceTransfer` reads it **before** moving money (a
  full move leaves a source at zero), and the modal and analyzer render the same figure as
  `data-committed` (`PlanActionMultiTargetTest::test_a_blank_payment_carries_a_sources_pay_by_requirement`).
  The percentage is evaluated **once, at month 0**, against the opening balance: the calculator has
  no notion of a minimum that shrinks with the balance, and giving it one belongs in its own
  hand-checked arithmetic or nowhere.

- **Split-payment rule**: a partial move leaves two cards to pay, and **a blank payment always means
  that card's share of today's**, by the balance moved (`BalanceTransfer::split()`), so left alone a
  plan's monthly total stays where it is. A typed payment is used as typed and **never moves the
  other card's**: *Still pay on Card B* (`sources[].stay_payment`) for the old card, the planned
  payment for the new one. **Not:** handing the new card the whole cost while the old one kept its
  own, which added a second copy of the payment, and **not** restoring the old card's whole payment
  once the new card's is typed, which made typing the grayed $127.45 cost $127.55 a month more than
  leaving it there.
  The old card's part is asked of the engine again on what it still owes, so a pay-by deadline is
  still met, and a typed payment below what it needs is raised with a notice.
  `App\DebtPlanning\TransferPayments` is the one sentence for who is paid what and how that compares
  with today. The plan card and the Apply step both print it, the second built from the rows about to
  be written, and `syncTransferPayments()` keeps the form's running total to the same ending. It says
  **"at least"** because these are floors: a plan's monthly amount goes where its payoff order says.
  **The old card's minimum is its issuer's to set.** Apply writes the plan's figure all the same,
  since leaving the old one makes the reader's debts cost more than the plan they accepted, but it
  labels it the *minimum monthly payment*, says the next statement sets the real one, and offers
  *Edit this move*. The move's follow-up says to keep making the old payment until the transfer goes
  through. The choice is asked in the move form only, never in the Apply step, so what is applied is
  always what was projected.

- **Debt tabs rule**: three tabs over one subject. **Overview** (`/debt-advisor`): the current
  course and the controls that *are* it, led by the **total owed**, then the "How you've been doing"
  card (the progress rule), the payment axis, the comparison table, and the never-pays-off and
  over-budget alerts. **Debts** (`/debt-advisor/debts`): the inputs, the budget reconciliation, the
  promo-relief alert, and the closing avalanche-vs-snowball advice with its collapsed schedule.
  **Plans** (`/debt-advisor/plans`): the named plans and their actions, over a one-line course
  summary.
  The course's settings form lives **on the Overview** (`debts/partials/_course-settings.blade.php`),
  beside the outcome it moves. **Not:** on Plans, where it once sat, so the input was on one tab and
  its outcome on another. Plans keeps the yardstick as a sentence linking back.
  Real routes and `.active` from `routeIs()`, never Bootstrap's tab plugin;
  `debts/partials/_tabs.blade.php` is the one place the list is declared (the insurance tabs rule),
  and all three take `container-fluid container-cards`. There is **no switcher**, which is the
  point of the one-level model. Only Plans is gated, on *debts* rather than on a plan. The offer
  analyzer is a sub-page of Plans and keeps that tab lit via the tab's `also` list.
  The plan **comparison is a table, not a chart**: a debt plan compares on scalars (months,
  interest, fees, total), and a chart would spend the width saying less. The analyzer's payment
  curve plots one variable against a continuum, which this does not cover. The month-by-month
  schedule stays **collapsed under Debts** (ship `.collapsed` alongside `aria-expanded="false"` for
  `.collapse-toggle`'s label switch), with `<x-grid-zoom>` and the frozen column, since its column
  count is one per debt.
  Avalanche-vs-snowball is `DebtPlanProjector::strategies()`, asked of the debts the active plan
  *leaves* — a transfer changes which is cheaper — and is **advice at the foot of the Debts tab and
  nothing else** (the strategy rule). The Overview carries **one line pointing at it** — "Put
  anything extra toward *A*, then *B*. Payoff order →" — two debts and a link to `#payoff-plan`, no
  reason and no schedule. It reads the course's **`focus`** — `simulate()`'s month-one ranking, the
  order the extra is actually paid in — and **not `payoffs`**, the order debts *clear*: on minimums
  alone a $250/mo car loan at 6% clears before a $90/mo card at 22% while every extra dollar goes to
  the card (`test_focus_is_the_ranking_the_extra_goes_to_not_the_finishing_order`). `focus` comes
  off `project(null)`, the Debts tab's avalanche run; it is absent with one debt and on a course
  that never converges. The Debts tab's two lists and the payoff-order explainer's rows are in
  `focus` order too, through `DebtPayoffCalculator::ranked()` — each debt keeping its own clearing
  date, so dates down the list need not run in order. A freed payment rolls into the highest debt on
  the list *still open*, and while a promotion runs the avalanche column says the order can change
  when the rate does. The Overview's *Your monthly payments* table stays in clearing order, since it
  is labelled as when each debt finishes. **With one debt the card shows one projection** and drops the
  second column, the reason and the order's wording, since both strategies are then the same walk.

- **Strategy rule**: every projection runs **avalanche**, and **no screen asks the user to choose**.
  A picker asked the reader to settle an optimization question before seeing a single number, and
  the answer was almost always the same: highest rate first cannot cost more.
  Three consequences worth not undoing. `DebtPlanProjector::project()` passes
  `PayoffStrategy::Avalanche->value`, and `context()` hands the same case to `PlanContext`, so a
  lump sum's **spill lands where the next month's cascade would have sent it** — the multi-debt
  action rule's guarantee, which holds only while the two name one order. The `strategy` **columns
  stay** on `debt_plans` and `debt_plan_settings` and in the applier's transplant, inert: dropping
  them is a migration that buys nothing, both default to `'avalanche'`, and nothing posts one. And
  the two orders are still **computed and compared** in the Debts tab's closing block, as an
  instruction with the smallest-balance-first column as the alternative rather than an option;
  `PayoffStrategy::description()` is its copy. Pins:
  `DebtPlanTest::test_no_screen_asks_the_user_to_pick_a_strategy` and
  `test_a_plan_saves_without_a_posted_strategy`.

- **Promo charge-date rule**: a simulation month *m* is **charged at `today + m` months**, and every
  date-to-month conversion in `DebtPayoffCalculator` must agree on that. Interest accrues over the
  month on the opening balance and the payment lands at its end, and the schedule labels month *m*
  `today->addMonthsNoOverflow($month)`, so a promo covers month *m* exactly while `today + m ≤ promo_ends_on`.
  `promoMonths()` and `requiredPayment()` once disagreed by a month, so a debt paying past its promo
  end still reported $0 interest; the pin is
  `DebtPayoffCalculatorTest::test_a_payment_past_the_promo_end_accrues_the_regular_rate`.
  `BalanceTransfer` holds the inverse — N months of offered promo is an end date N months out — and
  the two **must move together**. **Months are counted from the original date without overflow**
  (`chargesThrough()`): the second payment after December 29 falls on February 28. **Not:**
  `addMonths()`, which labeled it March, or a bare `diffInMonths()`, which is a month short from the
  29th–31st to a shorter month's last day and doubled a two-month pay-by payment.
  There is deliberately **no payment day-of-month**. The engine is month-grain throughout (simple
  monthly interest, no daily rate, every payment at month end), so a day selector could only shift
  a date across a month boundary while implying an accuracy the arithmetic cannot deliver. Sub-month
  timing would want a daily balance loop, not a column.

- **Transfer analyzer rule**: `/debt-advisor/transfer-analyzer` answers "is this offer worth it?"
  without making anybody create a plan, by running the same projector over a **transient** plan —
  one engine, so the quick answer cannot drift from the saved one. Scoped to **the balances the
  offer would move**: the untouched remainder stays out, since it would move every figure for
  reasons unrelated to the offer. The guarantee is about the remainder, not about one debt — a
  consolidation loan is several debts becoming one, and one 0% offer clears three cards — so the
  selection is a list (`sources`, capped at `OfferAnalyzer::MAX_SOURCES` to match
  `BalanceTransfer`), one fee is charged on the aggregate, and one new card is pushed. A **lump sum
  is apportioned** across the ticked balances through `PlanContext::order()`; aiming it at the
  cheapest debt would quietly flatter the offer on the stay column.
  **An optional credit limit caps what moves**, a transfer's alone (a loan's amount is what it
  pays off). The card holds balance **plus fee**, so `OfferAnalyzer::roomUnder()` is the limit over
  (1 + rate) unless the fee's floor or cap binds, settled to the cent against `feeOn()`. The room
  is filled in `PlanContext::order()`, dearest first, a capped source names its amount in the
  transfer's params (null would read as the whole balance), and the page says what stays behind
  and on which card. **Not:** moving the whole selection past the limit in silence, which the
  persona test found as $10,124.90 on a $10,000 card. A limit the fee alone fills is refused, as a
  lump sum that clears everything is.
  It prints a 2×2 — stay or transfer, at today's payment or at one high enough to clear the promo —
  and both courses are paid the **same** each month, so the rows compare the offer and the
  columns the payment. **Same** is checked, not assumed: `simulate()` raises a pool below what a
  course commits, so an offer needing more than today's payment (a loan's contract, usually) used to
  run at its own figure under today's heading, and the verdict subtracted one level from the other.
  `least_payment` is what the offer really takes; the verdict, its headline and the per-debt table
  read **both** courses there, the cell at today's payment says "Needs at least $565/mo", and a
  third column holds the two figures the verdict used. "Today's payment" is what the engine commits
  (`OfferAnalyzer::currentPayment()`), so a debt on a pay-by deadline counts at what that needs. The new card's minimum is left to `MinimumRule`'s fallback (the planned-payment
  rule), the same answer the Plans tab's modal reaches.
  **The best-move rule: an offer is credited with the same-payment saving and nothing else.** The
  best move sits at the highest payment the budget covers, so two things changed since today: the
  course and the payment. `bestMove()` returns both savings. `saved_vs_same_payment` is staying put at
  the best move's own payment less the best move, read off the same point of the curve; it is the
  only figure the page, the help or the MCP server may call the offer's. `saved_vs_today` is against
  staying put at today's payment, and the card gives it a second sentence, only when it is larger,
  that says how much of it comes from paying more. When staying put is the best move there is no
  offer to credit, so the card keeps its one sentence against today. **Not:** the higher payment set
  against today's under "It saves", which the line used to do. The persona test found a transfer
  credited with $7,801.17 that saves $993.01; the other $6,808.16 was paying $1,110/mo where $310/mo
  went before, and staying put gets that without the offer
  (`OfferAnalyzerTest::test_the_best_move_credits_the_offer_only_with_the_same_payment_saving`).
  `App\Support\TransferOfferVerdict` owns the copy and is advisory only. Its ordering is
  load-bearing: **deferred interest outranks everything**, then **"paying more beats this offer"**,
  and only then the saving. Across realistic terms the payment level moves the total further than
  the fee does, so a tool comparing only the first row would keep recommending transfers to people
  whose problem is the payment. The pin is the worked example in `DebtPlanProjectorTest` and
  `TransferAnalyzerTest`: $6,000 at 10.4%, $150/mo, 0% for 12 months, 5% fee — saves $365 against a
  10.4% go-to rate, **loses $1,534 against 24.99%**, and is beaten outright by paying $525/mo and
  staying put. The go-to rate is the field no offer advertises and it swings the answer by ~$1,900;
  keep it required and flagged.
  Two products: `App\Enums\OfferKind` adds a **consolidation loan**, a `NewDebt` paired with the
  `LumpSum` that spends its proceeds. The enum supplies **nouns only**; everything that differs
  between the products is already plan actions. The page is titled *Offer analyzer*; the route and
  class names keep the older word, since renaming is churn without benefit.
  **A fresh visit is a walk-through; changing an answer is the single form.** `show()` opens
  `App\DebtPlanning\OfferWizard` (`docs/wizard-rules.md`): the kind, then the balances, the terms,
  the rate and the cash, each its own screen, so the go-to rate gets a screen and its warning
  instead of one box among a dozen. The last screen posts to `analyze`, so the strict reading is the
  one it always was. The answer folds the single form above it under *Change the offer*, because
  re-running with a different fee or rate is the page's commonest use and a walk back through four
  screens would tax it. `?form=1` opens that form outright. **A refused analysis or save comes back
  as the single form**, holding what was sent, each message under its field (`debts/analyzer/fields/`,
  the partials both ways in share). The refusal is sent to the analyzer's address rather than back by
  the Referer, which from the last screen is the post-only step action. Before this, a refusal
  redirected to an empty form and lost everything typed. **Not:** sending the error back to the
  screen that owns the field, which leaves the reader to work out which one that was.

- **Payoff constraint rule**: `balance_target` and `pay_by_date` are **not a pair**, and the modal
  block exists to say so. A target is a **floor** — it only ever *lowers* what gets paid, capping
  each payment at the distance to the target, marking the debt `done` on arrival and withholding
  its payment from the cascade. A date is a **deadline**, the one input in the app that *raises* a
  payment: `requiredPayment()` solves for the constant payment reaching the target by then, and
  `max(minimum, required)` is committed. Both are optional and compose, so all four combinations
  are reachable — a **disclosure over two independent fields, never a mode selector**, since a
  radio group would fake an exclusivity that does not exist.
  Two of the four would otherwise be **silent no-ops** (a target with no date; a date whose
  requirement lands under the minimum), so the modal carries a live sentence, **fetched, not
  computed in the browser**: `DebtPayoffCalculator::payByRequirement()` composes the same
  `max(minimum, required)` the simulation commits, so the modal cannot quote a figure the engine
  would not honour. `POST /debts/requirement` answers about an **unsaved** `DebtAccount` built from
  whatever is typed; validation is lenient (a half-filled form gets an answer or a quiet null, never
  a 422), and a target above the balance reads as *absent*. It is one closed-form solve behind a
  debounce, unlike the analyzer's refused per-drag sweep endpoint. `App\Support\PayoffConstraintNotice`
  owns the copy and carries the **balance-target caveat separately**.
  **What the date is called** follows from the floor: a run in which a targeted debt holds a balance
  ends when the last *target* is met, while that balance is still owed. So the calculator reports
  `held_balance` beside `debt_free_date`, and every screen naming the date goes through
  `<x-debt-free-label>`, which says **"Targets met"** with the amount still owed instead of
  "Debt-free". **Not:** carrying targeted debts to $0, which would change what every existing plan's
  total cost means when only the word was wrong.

- **Payment axis rule**: the payment is a **continuous input**, not two fixed levels, because a 2×2
  alone recommends a payment without asking whether the reader can make it. `App\Services\PaymentAxis`
  serves **two surfaces**: the offer analyzer (the ticked balances, two courses, an offer) and the
  Overview's **"What would paying more buy me?"** card (every debt, one course, no offer) — the
  transfer-analyzer rule's "one engine" made literal. What stays in `OfferAnalyzer` is the offer:
  `courses()`, the fee and payment arithmetic, `bestMove()`, the 2×2 and the verdict. The clearing
  payment is passed **in** as an anchor and a marker, and the crossover marker is **opted into with
  its label**, since with N plan series there is no single pair to swap.
  **The sweep is the most expensive ordinary page in the app.** Every grid point is a real
  whole-portfolio simulation, and `debt.axis_plans` multiplies it by the plan count. The Overview
  and the analyzer's `analyze` post sit under the `expensive-page` limiter (the throttle rule in
  `docs/architecture.md`). It is deliberately not lowered when `debt.axis_plans` is on: reading a
  view preference inside a limiter is a query *before* the throttle. That case wants a cached sweep
  or a lower `MAX_POINTS`.
  **A course carries its own behaviour; the axis owns only the payment.** `PaymentAxis::project()`
  builds a transient `DebtPlan` per point, and a course takes an optional `settings` bag
  (`{rollover?, min_cascade_apr?, high_interest_apr?}`), defaulted to the calculator's own defaults so the analyzer's
  courses get what they always did. **Not:** hardcoding them, which once drew two plans differing
  only in rollover as identical lines, and drew the baseline ignoring the reader's own switches.
  Three fields stay out, each for its reason: `monthly_pool`, because the axis *is* the pool;
  `extra_payment`, because the calculator ignores `$extra` whenever `$pool` is set; and `strategy`,
  because every projection runs avalanche. Pins: `PaymentAxisTest::test_a_course_carries_its_own_rollover_switch`,
  `test_a_course_that_says_nothing_still_rolls_payments_over`,
  `PortfolioPaymentAxisTest::test_the_baseline_line_honours_the_courses_own_rollover_switch` and
  `test_a_plans_rollover_switch_moves_its_own_line`.
  The **floor is the engine's own committed figure**, found by probing each course at $0.01 and
  reading `monthly_total` back, then taking the lowest. **Not:** `minimum_payment`, which ignores a
  pay-by date, so the leftmost points were unreachable.
  `PortfolioPaymentAxisTest::test_the_floor_honours_a_pay_by_date_the_minimum_does_not_meet` pins it.
  **The reach is not the cap.** The cap is arithmetic — paying more than the balance in one month
  buys nothing — a fine backstop and a terrible ceiling: a portfolio with a mortgage caps at six
  figures a month, and one real axis ran to $29,500 against a funded ceiling of $2,455. So
  `reach()` sets the top from **what the reader could plausibly pay** — a little past
  `fundedCeiling()`, past today's payment, and past anything the caller must point at (`'reach' =>
  [$clearingPayment]` on the analyzer) — floored at a **doubling of the entry payment**, since the
  bands are what say a region is unfunded. Anchors are exact samples and never set the top.
  **The reach guarantees a taste of "can't cover".** The candidates term's 15% margin can round away
  at the grid's step, so once `capacity->blind()` is false, `reach()` also pushes the top to at least
  `fundedCeiling()` plus a third of the committed-to-funded span — a stretch toward red, not a claim
  it is affordable. `$cap` stays the outer bound, so a portfolio that clears before the red would
  start is never dragged past its own payoff. Pins:
  `test_the_axis_dips_into_the_red_once_the_budget_can_speak_to_it` and
  `test_the_axis_never_reaches_past_where_the_debt_already_clears`. **Not:** a log axis, which costs
  round money ticks and bands whose width is the payment range they fund.
  **`band_series` picks which series the bands are computed over.** `zones()` feeds `tierAt()` the
  *longest* payoff among them, the conservative reading for the analyzer's two answers. On the
  Overview the extra series are opt-in plan lines, and a slower plan repainted the savings band red,
  so `DebtAdvisorController::paymentCurve()` passes `'band_series' => [0]` — a display toggle must
  not appear to change what the reader can afford.
  `PaymentAxisTest::test_an_opt_in_plan_series_does_not_repaint_the_bands` pins it.
  On the Overview the axis is the **third payment mode** and the only one that is not a property of
  a single debt: how much to put toward the debts at all is a budget question. **"Set as my monthly
  amount"** posts the chosen level to the settings endpoint, so there is one writer for the figure.
  On the amount already stored the button is disabled and says so; a null `monthly_pool` matches nothing.
  **Plan series are opt-in** behind `debt.axis_plans`, the first `ViewPreference` key to gate
  *work* — hence `data-view-pref-reload`. Plans reuse their comparison-table `slot`, so a plan is
  one color on both surfaces, and each contributes a **marker** at its own committed `monthly_total`
  (the table's "Monthly"), tinted to its slot and fed into `reach` so it cannot fall off the edge. A
  plan past the 8-series palette (null `slot`) is skipped. It is **its own card**, not a section of
  "Your current course": that card reports where today's payments land, this one asks what a payment
  not yet made would buy.
  Five things hold the axis together. It is **precomputed server-side** and the slider is quantized
  to the sampled grid, so nothing printed is interpolated; `simulate()` does no queries, so ~64
  points × the courses is pure float work. The payments whose figures get printed — today's payment,
  the offer's asking payment, **both** ceilings — are inserted as **exact samples**. The chosen
  payment reaches the simulation as the plan's **`monthly_pool`**, never by overwriting each debt's
  minimum, which would compare a $340/mo course against a $680/mo one once a partial transfer leaves
  two debts. A course can be **unavailable without never paying off** (a loan has a contractual
  payment); `available_from` tells those apart. And the 2×2's server-rendered columns are the ones
  the verdict talks about (`TransferAnalyzerTest` pins the agreement), so the slider drives a
  column of its own and never repaints those.

- **Affordability rule**: `App\Support\PaymentAffordability` **qualifies the copy inside a verdict
  branch and never reorders branches**; the order was tuned to stop the tool recommending transfers
  to people whose problem is the payment, and "pay more" advice the budget cannot fund is no more
  useful. So the paying-more branch gains two forms — a savings drawdown named in one appended
  sentence, and an unfundable payment that changes the headline and drops the "edges back ahead"
  clause. A **null or blind** affordability must produce **byte-identical** copy to the class's
  absence; `TransferOfferVerdictTest` compares the two results to each other rather than to a
  literal. The **best affordable move** considers only `funded()` tiers — calling a savings drawdown
  *best* is the instruction the debt–savings contact rule declines — and is null when the capacity
  is blind, since a confident "the most your budget covers is $150/mo" from a budget that said
  nothing is this feature's own failure mode, inverted.

- **Offer-against-each-debt rule**: the per-debt table is N **independent** single-debt analyzes
  side by side, and that is *not* a breach of the scoping rule: they introduce no cross-debt
  interaction, and an offer arrives attached to a card rather than to a debt, so "which of mine
  should I move?" is a real question. The copy says the rows do not add up. Do not "fix" it into a
  joint simulation. Each row carries **Add to this offer**, which ticks the box and re-submits — the
  joint question answered by re-running the analysis. That is the shape for any other cross-row
  question here: re-run, never combine rows.

- **Lump-sum rule (analyzer)**: a lump sum applies to **every course, not just the offer** — money
  the reader holds can be spent either way, and charging it only to the alternative would flatter
  the offer exactly as omitting the fee would. It applies **before** the transfer, because the fee
  is a percentage of what moves, and the tool models the cheaper ordering. It **reserves** the same
  money out of the savings band (`PaymentCapacity::withSavingsReserved`), or the page would spend
  one balance twice. A lump sum that clears the debt outright is refused with a sentence: a real
  answer, just not one this page can draw.

- **Debt budget link rule**: `debt_accounts.category_id` (nullable, `nullOnDelete`) names the budget
  line that pays a debt (an expense line, or one some debt already names: `Category::paysDebt()`, which
  the picker, the validation and `debt-unplanned`'s loan tier share), and `App\Services\DebtBudgetReconciler` turns it into the sentence that
  makes "extra" a derived figure — *you budget $600/mo, minimums total $210, $390 is available as
  extra* — with a Debts-tab button that posts `monthly_pool` (`max(budgeted, committed_total)`),
  the whole budgeted amount floored at what the debts require. It sums over **distinct**
  categories, because one "Credit Cards" line routinely pays three cards, and reads
  `BudgetSummaryService::ytdComparison()` rather than reimplementing the join. The link is an input
  to that figure and a label on a row — **never a per-debt payment override**, which would be a
  second definition of a minimum. The answer is *this year's* budget spread flat, so the UI says so
  and it is a seed to type over (the `BackfillEstimator` precedent). It needs **no
  `AccountLinkReleaser` entry**: nothing here is a live value, so a deleted category costs the
  reconciliation its input and nothing else — the test for whether a new link owes a release path.
  The reconciler also answers whether the budget covers the linked debts' **interest** at all
  (`'interest'`, `DebtPayoffCalculator::currentMonthInterest()` over the same debts, mirroring
  `rateFor()`'s month-1 promo case). That is alerted on the **Overview**, beside the plan's other
  "is this going to work" warnings, while the Debts tab's card stays a report.
  **`surplus`'s `max(0, …)` has a reported other side, `shortfall`.** A line budgeted *below* its
  debts' minimums and one with no room left would both read `0.00` — and several debts sharing one
  category is exactly how a user reaches the first. So the reconciler reports both, the card names
  the gap, and the Overview alerts on it beside the interest alert. Both at zero is an exact cover,
  said plainly and without the warning. A **`budgeted` of exactly 0** is
  a third state: the categories carry no budget at all, so the card says that, and
  `PaymentCapacityService` turns it into a missing tier (the payment-capacity rule).
  The card renders the **per-line breakdown** — each linked category's monthly budget, the debts on
  it, their minimums and the headroom — because the totals are unverifiable without it.
  **Every funding figure on that card comes from `$capacity`, never from arithmetic of its own.**
  Computing its own reach once printed *"$250.00/mo is available as extra"* one tab away from a chart
  banding unallocated income up to $6,000 for the same budget. It names `unallocated` and
  `fundedCeiling()` — the edge the band is drawn to — so the two agree by construction; the
  shortfall branch reads the netted `unallocated` (`uncoveredMinimums()`) rather than asserting the
  money exists. The `budgeted <= 0` branch is worded by `App\Enums\FundingGap` through
  `x-funding-gap`, since its two states need opposite instructions.

- **Budget-adoption rule**: the Debts tab's *"Raise it to your $800.00/mo budget"* button has three
  requirements, each a reason it was once withdrawn: it must not ask for an action already taken,
  must say what the current allocation is, and must not overwrite a deliberate figure with a
  default. So the **state line renders unconditionally** (*"Your current course puts $650.00/mo
  toward these debts"*, linking to the Overview field that owns it) and only the **button** is gated,
  on `budgetedPool - currentPool >= DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS`. That constant is
  shared with `DebtBudgetSurplusRule`, whose CTA lands on this card, so the nudge and the button use
  one cutoff. They can still disagree at the margin, because a guidance rule cannot afford the
  projector and approximates the floor with the linked minimums; the always-rendered state line is
  what makes that survivable.
  **There is deliberately no button in the other direction.** A course spending *more* than its
  budget gets the sentence (*"$50.00/mo more than you budget for them, out of income you have not
  budgeted anywhere"*, the payment axis's wording) and no control, because lowering a figure typed on
  purpose is the destructive case. Nothing here touches a debt, so it names both figures inline
  rather than confirming; the confirm-modal pattern is reserved for writes that change the debts.
  **What the course spends is `DebtPlanSetting::effectivePool($committedTotal)`, in one place.**
  `simulate()` silently floors a pool below what the debts require, so printing the stored value
  shows a number that is not the one being run. Two screens print it — the Overview's field and this
  card — and a second ternary would agree with the first only until one was edited.

- **Debt account link rule**: `debt_accounts.account_id` (nullable, unique, `nullOnDelete`) is a
  debt's own credit card, when the user tracks it in the ledger. Unique because two debts on one
  card would double-count a real balance; `nullOnDelete` because deleting the account should not
  delete the debt it described — the debt keeps its last-known balance.
  Unlike the budget-category link, this one **is** a live value, so it takes the insurance line-item
  link's shape: the picker offers only accounts whose type `canBeOwed()` (`CreditCard`/`Other`), and
  `Account::owedBalance()` (`max(0, -currentBalance())`) is the negated, floored reading a liability
  needs — the non-asset branch of `InsuranceLineItem::accountValue()`, deliberately not merged with
  it since the callers differ.
  The debt engine is **not** touched — every consumer keeps reading `debt_accounts.balance`, which
  stays authoritative. What changes is *who may write it while linked*: `DebtAccountController`
  discards any posted `balance` and substitutes `$account->owedBalance()` whenever `account_id` is
  present, on store and update — the trust boundary at the request, which is why the locked field
  is `readonly` (never `disabled`, which posts nothing on a `required` field). The balance is
  therefore **as fresh as the last save, not continuously live**: threading a live read through every projection
  site would touch the whole engine for what is a data-entry convenience. The modal always shows the
  current figure, since the picker's `data-balance` is read fresh on every `show.bs.modal` —
  re-opening Edit is what surfaces drift.
  **Net worth counts a linked card once, under Debts, at `owedBalance()`** (`NetWorthWidget::data()`).
  The card is in both lists, so adding accounts and taking off debts subtracted it twice. **Not:**
  leaving the account out and keeping the debt's stored balance, which would make net worth drop by
  every card payment until the debt was next saved. A retirement account linked to its ledger is the
  same shape on the other side (the ledger link rule in `docs/retirement-rules.md`).
  **Turning Accounts off releases the link** through `AccountLinkReleaser`: the debt's `balance` is
  reset to `owedBalance()` one last time and `account_id` nulled. Validation mirrors the savings-goal
  account-link rule: `account_id` is `prohibited` while Accounts is off, so a posted id cannot
  re-link past a hidden picker.

- **Balance freshness rule**: `balance` and `minimum_payment` are typed by hand and nothing moves
  them as payments are made, so every payoff date, comparison and *this balance costs you* line is
  only as good as the last time somebody opened the form. **A linked debt is no fresher than a
  manual one**: `owedBalance()` is substituted *on save* (the rule above), and none of its callers is
  a projection. A link buys a trustworthy suggestion, not a feed.
  The answer is `/balances` (`App\Http\Controllers\BalanceReviewController`), one screen asking
  about every such figure at once — a debt's balance and minimum, and a manual savings goal's
  saved-so-far — because opening four edit modals in turn is the friction that makes them go stale.
  `App\Services\StaleFigureReview` is what both the page and its nudge ask.
  **The app may state what its own model implies; it may not commit it.** A linked debt is offered
  the ledger's figure, an unlinked one the payoff engine walked forward from the day it was last
  touched (`DebtPayoffCalculator::balanceAfterMonths()`, an entry point onto `yearStartBalances()`'s
  own recurrence). Both arrive as an **offer behind a button**, never pre-filled and never graded:
  no badge, no colour on the gap, and the copy names the app's assumption rather than the reader's
  error. **Not:** pre-filling, since accepting a projection moves `updated_at` and would manufacture
  freshness out of a guess. **Not:** *"confirm N payments and we deduct N × minimum"* — there is no
  last-login signal, payments are not balance reductions once interest and charges post, and
  `docs/enactment-rules.md` forbids arithmetic reading a confirmation.
  **Only ticked rows are saved, and a ticked debt is marked as checked even when nothing moved**,
  leaving a dated balance reading (the progress rule). Each row's confirm checkbox starts
  **unticked**; editing a row ticks it, and a box toggled by hand is the reader's from then on
  (`resources/js/balances.js`). Saving every row on screen once silently confirmed debts nobody
  checked and wrote readings for them, corrupting the signals this page feeds. An unticked row is
  dropped *before* validation; a post with nothing ticked writes nothing and says so. A select-all
  box per table keeps "all still right" one click. That confirmation is what an autosaving grid can
  never give (`money-cell.js` sends nothing for an unchanged cell), which is why this is a
  submit-once form. `DebtAccountController::update()` performs the same deliberate touch on a no-op
  save, as `SavingsGoalController` does; the edit modal is the door people already use.
  **A ticked goal is touched when unchanged only if it has a target date.** `goal-balance-stale`
  reads a dated goal's `updated_at` as *is this balance still right*, while `RevisitSavingsGoalRule`
  reads an **ongoing** goal's as *has the reader revisited this target*, which confirming a balance
  does not answer.
  **The nudge is carried where the figures are read.** The advisor's shared header draws
  `debt-balances-stale` on the Overview, Debts and Plans tabs (not the offer analyzer, whose sweep
  has a pinned query budget) through `<x-guidance-nudge>` and `GuidanceEvaluator::carried()` — only
  while it is Showing, never twice when the banner has it, and answered everywhere when answered
  there.
  Two things are **out of scope**. `monthly_charge` is not reviewable here: the charge-basis rule
  makes re-basing an explicit act against a fresh reading, and a second door is the bug that rule
  prevents. And a debt at or under its `balance_target` is left off: it has stopped moving by the
  reader's instruction, `debt-paid-off` owns it, and a balance typed under a stored target would
  break the `lt:balance` invariant. `App\Support\DebtFigureRules` holds both invariants, because a
  rule enforced by one of two writers is one the other silently breaks.

- **Progress rule**: `debt_accounts.balance` is overwritten in place, so `debt_balance_readings`
  keeps the balance as it stood on each day it was saved — one row per debt per day, a second save
  replacing the first — and `App\Support\DebtProgress` states the gap between the reader's last two
  readings on the Debts tab: *"Since Jun 3, 2026: down $1,240.00, $380.00 more than the minimums
  alone would have."* Four decisions. **Readings are written by explicit callers, not a model
  hook**, because only the writer knows who moved the balance: the edit modal and `/balances` write
  `reported`, while `DebtPlanApplier` and `CloseoutService` (close and reopen) write `baseline` — a
  transfer or a close-out moves a balance without a payment, so progress is measured *from* one,
  never across it. `AccountLinkReleaser` writes nothing. **It works without a ledger**: a card paid
  from an account the app never sees is still being paid. **The comparison is against the minimums,
  not the course.** The course is a cascading whole-portfolio walk under settings that may have
  changed since; `balanceAfterMonths()` can be rebuilt, and prices in interest, promotions and
  modelled charges, so the gap is money paid beyond what was required. It uses the debt's *current*
  rate and minimum, so terms edited between readings shift it; the docblock says so. **Stated, never
  graded** — muted, uncoloured, no badge — and null under a whole month apart.
  **A linked card says what its ledger saw instead of what the walk predicts** — instead, never as
  well. `CardChargeObserver::paymentsBetween()` sums the payment transfers into the card after the
  earlier reading's day and through the later one's, set against the minimums for those months:
  *"down $400.00. You paid $900.00 into it, $600.00 more than its minimums — new charges and
  interest absorbed $500.00 of it."* The **balance movement still comes from the readings**, so
  "down $X" agrees with the balance in the same row. **The two clauses never share a debt**: the
  walk prices in modelled charges and observed payments do not, so one line holding both would argue
  with itself. And **only transfer legs count** — a plain inflow is a refund as often as a payment
  (the charge forecast rule's gross-vs-net reasoning) — with no payment transfers seen reading as
  unknown, not $0, so the line falls back to the walk.
  The budget card's *"You have actually been paying about $X/mo"* averages over **tracked** months
  (`BudgetSummaryService::trackedMonths()`), never the calendar's, which read an untracked month as a
  payment of $0, and it is absent when no linked line holds an entry. It adds *"against the $Y/mo your
  course plans"* only when every open debt draws on a linked line (`DebtBudgetReconciler`'s
  `covers_all`) and past `MIN_MEANINGFUL_SURPLUS`, since that actual covers the linked debts alone.
  **The Overview's "How you've been doing" card is the same rules over the whole portfolio and its
  whole history** (`App\Support\DebtHistory`, `debts/partials/_history.blade.php`). The line is each
  month's sum of every debt's latest reading on or before month-end, carried forward. A debt joins
  at its first reading and a finished one leaves through the `baseline` 0 its close-out writes, so
  the class never reads `closed_at` for the series. Only a step whose later reading is `reported`
  counts toward "the balances you reported came down $X"; a `baseline` step is stated apart as "not
  counted as paid", and a first reading is where a debt joined. Finished debts are named. Linked
  cards add the ledger's payments (`paymentsBetween()`) and gross charges (`chargesBetween()`), each
  dropped rather than printed as $0 when the ledger shows nothing, and never read with Accounts off.
  Stated, never graded: a muted `<x-sparkline>`, the sentences, and the two levers named. Null under
  two reading days or a month of span, when the card becomes the pointer to `/balances`.

- **Charge forecast rule**: a card being paid down is often still being *used*.
  `debt_accounts.monthly_charge` (nullable decimal) is what a linked card takes on each month, and
  `charge_derivation` (JSON, behind `App\Support\ChargeDerivation`) is that figure's working — the
  retirement spend pair applied to the debt side. **Null means not modeled**, the old behavior, so
  the migration moved no number.
  **The charge-basis rule: a percentage is stored with the figure it was taken of, and re-basing is
  an explicit act.** The dial offers *Same as recent / Reduced to N% / Frozen*, but what is stored is
  `basis × pct` in dollars — the engine never sees a percentage. Without the stored basis, "reduced
  to 40%" would be re-applied to a **fresh** reading on every save, trimming another 40% off spending
  the user had already cut: the dial would eat itself. So re-opening renders the *stored* basis and
  percentage, Save writes the number it read, and only clicking one of the two claim buttons on a
  fresh reading moves a basis. The one seed that is not a click: a dial with **no** stored basis
  takes the claim it draws as chosen (*Typical month*) as its basis when the reading lands, or Save
  would write nothing. `DebtChargeForecastTest::test_saving_an_untouched_forecast_is_idempotent` and
  `charge-forecast.test.js` pin the two halves. Nothing recomputes on its own; the ledger drifting
  from the basis is what `debt-charges-drifted` mentions.
  **`App\Services\CardChargeObserver` is the only thing that reads transactions for a debt**, and
  `DebtPayoffCalculator` stays query-free reading a stored column. Three decisions inside it.
  *Complete months only*: three weeks read as a month understates the figure. *Grouped in PHP, not
  SQL*, because month extraction differs between SQLite and MySQL. And **gross and net are both
  carried, because they answer different questions**: the forecast wants net (a refund reduces what
  the balance takes on), while "is this card being used" wants gross — a payment entered as a plain
  inflow nets its own month to zero, so on net alone somebody charging and paying $400 a month reads
  as charging nothing.
  **The transactor test is "does the balance clear each cycle", not "is the balance flat".** Flat
  called a *growing* balance a transactor and a static $3,000 revolving balance one too.
  `isTransactor()` compares `closingOwed` against `transactor_cycle_multiple` months of gross
  spending. It **gates the offer, not the column**: the finding renders with its evidence and the
  field stays editable. `CardChargeObserverTest` pins all three shapes.
  **Recognized interest is left out of the forecast.** The engine charges interest from the APR, so
  an issuer's interest line counted as a charge was counted twice. `CardChargeObserver` drops every
  row `App\Support\InterestCharges` recognizes (by payee or by a category named for interest, outflows
  only) from the monthly charges, the gross figure and `topCategories()`, and reports the total as
  `interestLeftOut`, which `ChargeNotice::interestNote()` names so the figure is not short of the
  statement with nothing to say why. The opening and closing balances still count it, since it is
  on the balance. An interest line under a payee the lexicon does not know still counts, which is
  why the category list stays on screen and its sentence says to turn the figure down for one.
  **Not:** a standing caveat that interest *might* be in the figure, which was all the app could say
  before `InterestCharges` existed. `chargesBetween()` (DebtHistory's half) is unchanged: there the
  question is what moved the balance, and interest did.
  **Five edits in `DebtPayoffCalculator`, each load-bearing.** (1) The charge posts **after
  interest, before the payment**, the promo charge-date rule's convention, so a charge earns nothing
  until the next month. (2) The never-pays-off guard reads `$recurringInterest + $recurringCharge`;
  a modeled charge is recurring by definition. (3) `never_pays_off` gains
  **`charge_reduction_needed`**, capped at what is charged — naming only "pay more" to somebody whose
  problem is what they keep charging names the harder half. (4) **A cleared card still charged
  reserves its charge rather than cascading its whole payment**: it has freed only the part that was
  reducing the balance. (5) `requiredPayment()` rises by exactly the charge, which is what the algebra
  collapses to. `yearStartBalances()` and `deferredInterestAtRisk()` are separate walks and take the
  same posting, or a linked insurance line item and the advisor would owe two figures for one card.
  `total_charged` is reported **outside** `total_interest` and `total_cost`, as a transfer fee is.
  A **balance transfer does not move the charging** — the charge is a property of the card, so it
  stays on the source, which is what lets the analyzer see the re-borrowing failure mode.
  `PaymentAxis` needed no change: its floor probes the engine and `zones()` tolerates a null-months
  point.
  **`AccountLinkReleaser` drops the forecast rather than freezing it** — the one release that does. A
  frozen balance is a true statement about a moment; a frozen charge is a claim about the future from
  a ledger the user can no longer see, lengthening every payoff date with nothing to explain why.

- **Payment-capacity rule**: `App\Services\PaymentCapacityService` answers *how much could this
  person actually pay each month*, and it lives in the **budget layer**, because competition for one
  monthly pool is a budget-level question; the debt advisor is its first consumer, not its owner.
  The tiers, in fixed order: `committed` (what the debts in scope already cost — a **floor**, not a
  band), `debtBudget` (the reconciler's surplus), `unallocated` (`BudgetRemaining::of(...)/12`,
  **net of the minimums no debt category covers**) and the savings stock. The two budget tiers are
  **disjoint and legitimately stack**: the debt categories sit inside Expense, so
  budgeted-to-debt-but-unspent and budgeted-to-nothing are different money. Savings is a **stock**
  while the rest are flows, which is why `tierAt()` takes a month count — $180/mo out of $4,200 is
  comfortable for a year and impossible for four.
  **The savings stock is split in two, which makes five tiers.** As one tier, a half-funded
  emergency fund and a pot $3,000 over target were the same dollars to throw at a debt — the
  instruction the debt–savings contact rule withholds.
  `PaymentCapacityService::savingsSplit()` returns the stock and the part past every target;
  `PaymentTier::SavingsPastTarget` and `SavingsInGoals` are the two bands. `savings` **still means
  the whole stock**, with the in-goals half *derived* (`savingsInGoals()`), so the two cannot drift
  (`test_the_two_halves_always_sum_to_the_stock`). The pair is **null together** (null means "no
  goals at all"); a **zero** past-target figure beside a real stock is ordinary and true. The split
  is drawn **per goal on the model** (`SavingsGoal::pastTargetAmount()`/`committedAmount()`), because
  `HighAprVersusSavingsRule` repeats this *query* by design and must not repeat this *arithmetic*. A
  goal with **no target amount** holds nothing spare, matching `actualProgress()`'s 0.0.
  **The funded boundary did not move.** Neither savings tier is `funded()`, so the best affordable
  move still cannot recommend a drawdown; `PaymentTierTest` pins that as a loop over `fromSavings()`,
  so a sixth tier inherits it. A lump sum **spends the spare half first** (`withSavingsReserved()`),
  the order a reader would spend it in and the only one keeping the halves consistent.
  **The capacity is always asked of the whole portfolio, never of `$scope`.** The reconciler sums
  budget over distinct categories, so one card out of three sharing a "Credit Cards" line would
  report that line's entire budget against one minimum, and a narrowed netting would make the
  analyzer's ceiling move with whichever debt it is about.
  **`fundedCeiling()` must not move when a debt is tagged.** A *tagged* debt's minimum sits inside a
  budgeted Expense category and so is already out of `unallocated`; an **untagged** one is not, so it
  was once counted twice, and tagging it dropped the ceiling for a labeling change that moved no
  money (and, through the reach, hid the savings band). So every dollar of `committed` is charged to
  exactly one pool: `min(linked budget, linked minimums)` to the debt lines, the remainder netted out
  of `unallocated` (`uncoveredMinimums()`), and `fundedCeiling()` reduces to *income budgeted to
  nothing + budgeted to debt*. Pins:
  `PaymentCapacityServiceTest::test_tagging_a_debt_does_not_move_the_funded_ceiling` and
  `test_piling_debts_onto_one_line_does_not_move_the_ceiling_either`.
  **The unlinked-line rule: that invariant holds only for a line the link creates or already names.**
  An unlinked line that already pays the debts (the starter set's *Student Loans* at $448 against
  $448 of unlinked minimums) is invisible: to the service it is indistinguishable from any other
  unlinked expense line, so the minimums are netted out of `unallocated` and linking raises
  `fundedCeiling()` by that line's whole budget ($582 unlinked, $1,030 linked, found 2026-12-13).
  **Not:** presuming an unlinked minimum is paid by *some* line (stop netting it). That fails in
  the other direction, overstating the ceiling for a debt that really is in no budget line, and
  breaks the piling invariant (linking then *lowers* the ceiling). An overstated ceiling puts a
  payment the budget cannot fund inside a funded band and into the "best move you can fund", which
  is this layer's own failure mode; an understated one costs an advisory warning. **Not** either: inferring
  the line from category names, which a renamed line escapes and "Debt & Fees" (Bank Fees) defeats.
  So the arithmetic stays conservative, and the link is how the app asks which line pays a debt.
  `PaymentCapacity::$unlinkedMinimums` (reported, not a tier) lets the copy say so wherever the
  ceiling is stated as fact: the `Unlinked` funding-gap notice (which used to say linking "only
  sharpens which line the money comes from", false here), the over-commitment warning, and the
  analyzer's best move.
  (`PaymentCapacityServiceTest::test_an_unlinked_line_that_pays_the_debts_is_not_presumed`.)
  A missing tier is **null with a reason**, never zero — no budget and a budget of exactly the
  minimums are different situations. That includes **linked but unbudgeted**: the reconciler
  answers as soon as a debt names a category, so its surplus would be a confident `0.00` and make
  `blind()` false, telling a user with no budget that every payment above the minimums is unfunded.
  `budgeted <= 0` is therefore null-with-a-reason
  (`DebtAdvisorTest::test_tagging_a_debt_to_an_unbudgeted_category_makes_no_claim_either`). And
  `blind()` — no budget tier at all — draws **no bands whatsoever**, because bands built from the
  minimums alone claim the budget covers exactly the minimums.
  The savings boundary is **scanned over the sampled grid, not solved**: draw × months is not
  monotone in the payment, so the scan clamps by **rank** (`PaymentTier::rank()`, read by
  `PaymentAxis::zones()`) or the bands come out striped — on one real axis $650/mo costs $1,210 of
  savings and $660/mo $1,200, because the extra buys a month off the payoff.
  `PaymentAxisTest::test_the_savings_pair_never_steps_back_up` pins it at those figures.
  Its **second consumer is the over-commitment warning**, built once in
  `BuildsDebtContext::debtContext()` as `capacity` so all three tabs carry it, and rendered by
  `debts/partials/_capacity-warning.blade.php` wherever a monthly figure exceeds `fundedCeiling()` —
  the current-course card, each plan card, and an *Over budget* badge in the comparison table's
  Monthly column. Whole portfolio, advisory only, and a blind capacity renders nothing at all
  (`DebtAdvisorTest::test_no_budget_means_no_affordability_claim`).
  Its **third consumer is the funding-gap notice** above the payment axis, `App\Enums\FundingGap`,
  decided by `PaymentCapacity::fundingGap()` and rendered by `debts/partials/_payment-axis.blade.php`
  for both surfaces. Two facts cross into **four** states, because each needs a different
  instruction and there are three severities. `NoBudget` (nothing budgeted, nothing linked) is
  `alert-info` and asks for a **budget**, not a link: a budget alone bands the chart, a link alone
  bands nothing. `LinkedNoBudget` is `alert-warning` — the reader did the optional thing and the
  required thing is still missing. `LinkedUnbudgeted` (a link, a budgeted year, an empty linked
  category) warns too. `Unlinked` (a budgeted year, no link) is `alert-secondary`, since its reading
  understates rather than overstates (the unlinked-line rule), though its copy must say linking
  can raise the bands. The last two are not `blind()`, so **the bands are on screen there** and neither may say
  they are missing; `FundingGapTest` fences that sentence to the two blind cases.
  The copy lives **on the enum** because at the call sites it had already drifted. It needs
  `debtsLinked`, because `debtBudget` is null for both "nothing linked" and "linked to an unbudgeted
  category"; `withSavingsReserved()` rebuilds the object field by field and must thread it
  (`PaymentCapacityServiceTest::test_reserving_savings_keeps_the_link_flag`). `forContributions()`
  sets it too, and the enum carries a second set of copy for the contribution axis (the
  shared-capacity rule in `docs/retirement-rules.md`).

- **Close-out rule**: a paid-off debt is **closed out**, and `debt_accounts.closed_at` answers the
  decision `DebtPlanApplier` hands back ("whether to remove a paid-off card is the user's call")
  with a choice other than Remove. Without it a cleared card sat at the top of the Debts tab (it is
  ordered by APR) with a stale positive `minimum_payment` that the reconciler and the capacity
  service went on summing into `committed`.
  **`open()` on `BuildsDebtContext` is the whole enforcement.** Those consumers read the *passed
  collection* rather than querying, so one scope takes a closed debt out of every projection, budget
  reconciliation and capacity tier at once; the rest is pickers and widgets.
  **Life insurance is the deliberate exception and keeps reading closed debts.** A paid-off debt's
  `yearStartBalances()` is all zeros, which is *true*, and hiding it would flip an existing
  `debt_payoff` line item to a **broken link** badge for a row that is merely finished. Only the link
  **picker** and the needs wizard's liability seeds filter.
  **A closed debt's asset stays in net worth.** The value lives on the asset's own row so that
  `open()` removing the debt cannot remove it too; the close-out dialog says so (`docs/asset-rules.md`).
  **`closed_balance` is what Reopen restores**, and nothing else is touched: minimum, category and
  account link all stay, so reopening restores the debt rather than a husk.
  `AccountLinkReleaser::linkedDebts()` applies `open()` too, or turning Accounts off would revive a
  closed debt. A closed goal needs no such guard, since closing it detaches its accounts.
  **A closed debt is not editable and is still deletable.** `authorizeDebt()` 404s (cheaper than
  making `minimum_payment`'s `required|gt:0` and `balance_target`'s `lt:balance` answer for a $0
  row), while `destroy()` goes through a bare `owns()`. The guidance half is `debt-paid-off`.

- **Debt–savings contact rule**: the two features meet in exactly **six** places, and none is a
  link. The hard constraint: **no debt page may read `SavingsGoal` directly** — it asks the capacity
  service, `GoalSeeds`, `PromoGoals` or `CloseoutPartners`.
  1. **A lump sum may be seeded from a goal** (`App\Support\GoalSeeds`, shared by the Plans tab's
     action modal and the analyzer's lump-sum field). The number is captured into the params on
     click and never read again; the pairs deliberately carry no id, which is much of why the seam
     is safe.
  2. **Guidance reads both sides and says a sentence**: `HighAprVersusSavingsRule`, and beside it
     `emergency-cushion` and `debt-goal-deadline`, all reading through `App\Support\EmergencyLadder`
     (or, for the deadline rule, the `DebtBalances` pairing the reader configured). None is a debt
     page and none writes. Each quotes the part no goal is counting on (`pastTargetAmount()`, or in
     the ladder's Payoff stage the emergency fund above its cushion) rather than all savings, and
     fires only on that surplus. It states the comparison rather than issuing the instruction:
     clearing 22% debt with 4% savings wins on paper and is still wrong for someone who re-borrows
     it. See the emergency-fund ladder rule in `docs/savings-goal-rules.md`.
  3. **`PaymentCapacityService` reads the savings stock** to band the payment axis — a budget-layer
     service, by the **same call** as `HighAprVersusSavingsRule`, so the two cannot quote different
     totals. It keeps the past-target split, not the ladder's, so the analyzer never recommends a
     drawdown.
  4. **`App\Support\SavingsVersusDebt` reads debt from the savings side**: `debt_accounts`' balance
     and rate (`DebtAccount::currentApr()`) to decide whether saving cash beside those debts loses
     money, gating `GoalTargetSource::DebtBalances`. Otherwise funding the goal the app suggested
     would trip the nudge telling the reader to spend it. Its threshold is the cash rate, not the
     reader's high-interest rate beside it, and the two must **not** be unified (the cross-feature sources rule in
     `docs/savings-goal-rules.md`).
  5. **The close-out** (`App\Support\CloseoutPartners`, `App\Services\CloseoutService`) may write
     both records in one transaction — finishing a goal against the debt its money paid off. It is
     a **moment, not a link**: it writes both once and neither recomputes from the other, so it owes
     `AccountLinkReleaser` nothing.
  6. **A goal can be a promo card's payoff plan** (`App\Support\PromoGoals`, the promo deadline rule).
     It reads the pairing the reader already made by pointing the goal's target at the card, afresh on
     every projection, and writes nothing.

  **Not:** a live debt↔goal link — the app's first bidirectional one, re-answering a question that
  stops changing the moment the money moves. The useful version, competition for one monthly pool,
  is a budget-level question and does not belong behind a debt page.
  **`/balances` is a co-location, not a seventh contact.** `StaleFigureReview` reads, asks about and
  writes each side independently. That is a constraint: **no figure on that page may be computed
  from, compared against, or named in the same sentence as a figure from the other side.** The
  moment it says *your savings could clear this debt*, it is contact seven and needs the close-out's
  justification.

## Guidance

`debt-never-pays-off` (`app/Guidance/Rules/DebtNeverPaysOffRule.php`) reads the current-course
baseline `DebtPlanProjector::project(null, ...)` already returns — the same call `compare()` and the
Overview make — and states the arithmetic fact plainly when payments do not cover interest, quoting
`monthly_increase_needed`. It is the most important nudge in the debt family.

`debt-payment-underbudgeted` is `DebtBudgetSurplusRule`'s mirror, reading `shortfall` rather than
`surplus` from the same `DebtBudgetReconciler::forUser()` call. The two are mutually exclusive by
construction (`max(0, ...)` on each side of one subtraction), so at most one fires.

`debt-plan-unapplied` is the debt mirror of `retirement-strategy-unapplied`: a saved-but-unapplied
`DebtPlan` projecting materially better (10%) than the current course, with the interest saved and
months gained. Its CTA is the Plans tab, never the apply action: applying is a one-way write behind
its own confirm modal. It reuses `DebtPlanProjector::compare()`. When the baseline never pays off,
`saved` is always null, so the rule picks the cheapest unapplied plan that clears `never_pays_off` —
turning "never" into "pays off" wins regardless of dollars. **Not:** avalanche versus snowball within
the current course, which the strategy rule settles.

`debt-balances-stale` is the hygiene half of the balance freshness rule: a figure nothing has moved
in `config('finuoso.debt.balance_stale_months')` months. It is scoped to **unlinked** debts
(`whereNull('account_id')`), which makes it disjoint from `debt-charges-unmodelled` and
`debt-charges-drifted` by construction rather than by tiebreak, and is honest besides, since a linked
debt's figure can simply be offered. `requiresAccounts()` stays **false**: with Accounts off every
`account_id` is null, so those readers are exactly who this serves. The signal is the **candidate
set**, not `max(updated_at)` — `retirement-balances-stale` may use `max` because those accounts sum
into one pot, but debts are independent, and under `max` renaming one card would silence the rule.
The copy branches on count and quotes the **oldest** date. Cadence is `Monthly` with a 90-day snooze,
because a three-month question answered annually sleeps through most of the drift.

`debt-paid-off` is the guidance half of the close-out rule: the moment a debt clears, which frees its
payment, is the highest-leverage moment in a plan and otherwise passes unremarked. It quotes the
**stored** minimum rather than `effectiveMinimumPayment()`, whose clamp answers $0 for exactly the
debt it fires on. `DebtPlanApplier` deliberately gains **no** close-out offer of its own: a second
decision inside a one-way confirm modal muddies it, and this rule picks the moment up on the next
snapshot.

`debt-unplanned` is the family's **adoption rule** (`docs/guidance-framework.md`): the only debt
rule that speaks to a reader with no debts entered, since every other one is dormant until a
`DebtAccount` exists. Two tiers, and only the first that finds something speaks. **Interest
charged** in the last `guidance.adoption.interest_months` (3) on a visible account no debt's
`account_id` points at, totalling at least `interest_floor` ($5): `App\Support\InterestCharges`
recognizes an outflow by its issuer's payee ("INTEREST CHARGE ON PURCHASES", "FINANCE CHARGE") or by
a category named for interest, and the sign keeps interest *earned* out. Else **a loan line** (the
rule's own `LOAN_NAMES`: student, auto, car and personal loans) budgeted or tracked this year with
no debt's `category_id` on it. **Not:** a card with a balance, which a pay-in-full card also has,
nor a "Credit Card Payment" line, which a pay-in-full reader may budget too; card debt rests on
interest alone. Mortgages are left out of both. A reader with an unlinked debt is told to link it
rather than add one, because naming which debt is the matching-by-name guess this rule exists not
to make. The charge forecast reads the same recognizer (below).
