# Guidance catalog

Candidate rules for the guidance framework (`app/Guidance/`), cataloged 2026-08-14.

**Most of this is unbuilt** (all of §2 is, as of 2026-08-19; see the note below §1's built list).
This is the menu the framework was designed to be filled from —
adding a scenario costs one class in `Rules/` plus one line in `GuidanceRegistry::TYPES` — and
every entry names the exact column or service return value it would read, so an item can be
picked up without re-deriving where its signal comes from. Items explicitly marked *listed to be
rejected* are recorded so they are not proposed a third time.

See the guidance rule in `docs/architecture.md` for the framework itself, and §9 below for the order these
are meant to land in.

## Context

`app/Guidance/` shipped 2026-08-12 with seven rules, and the framework was built so that
adding a scenario costs **one class in `Rules/` plus one line in `GuidanceRegistry::TYPES`**.
The seven that exist are almost entirely *onboarding* — set up categories, create a budget,
track last month, plan next year, backfill history — plus one divergence rule (`over-budget`)
and one housekeeping rule (`revisit-savings-goal`).

Nothing in the registry yet reads the **ledger, debts, retirement, insurance, savings-goal
status, or the relationships between them**, which is where the app captures most of what it
knows. This document is a brainstorm of the guidance the existing data could support: what
deficit each nudge recognizes, the exact signal it would read, and where it would send the
user.

Organizing spine is the kind of *deficit* being recognized, because that is what decides how
loudly a nudge may speak and how often:

| Class | What it means | Severity | Cadence |
|---|---|---|---|
| **A. Data deficit** | The app cannot advise, because something is missing | Info | Once / Annually |
| **B. Plan deficit** | The plan itself does not add up | Warning | Monthly |
| **C. Execution deficit** | Reality has diverged from the plan | Warning | Monthly |
| **D. Structural deficit** | The plan adds up and still leaves the user exposed | Warning | Annually |
| **E. Opportunity** | Nothing is wrong; money could be working harder | Info | Monthly / Annually |
| **F. Hygiene** | Stored figures have gone stale and are quietly wrong | Info | Annually |

Existing rules in that scheme: `set-up-categories` / `create-budget` / `backfill-history` are A,
`plan-next-year` and `track-last-month` are A-ish (a data deficit with a deadline),
`over-budget` is C, `revisit-savings-goal` is F.

---

## Framework constraints any new batch runs into

These are consequences of the shipped design, and they bite well before forty rules. Two of
them — the widget cap and the per-load cost — were addressed by the snapshot-cache work; the
rest are still open.

1. **The Next Steps widget cap.** *Addressed 2026-08-14*: the widget shows
   `config('finuoso.guidance.widget_limit')` nudges and links to `/guidance` for the rest. The
   banner still only ever shows the lowest-priority-number one. **Family suppression** (at most
   one debt nudge, one retirement nudge, …) is still unbuilt and is what a large batch will want.
2. **Priority is a flat int, currently 10–60 in steps of 10.** A larger set wants bands rather
   than a straight line — e.g. 0–99 blocking/onboarding, 100–199 plan and execution deficits,
   200–299 structural, 300–399 opportunity, 400+ hygiene. Re-banding the seven existing rules
   is a one-line change each.
3. **Per-load cost.** *Addressed 2026-08-14*: the evaluator's result is a `GuidanceSnapshot`
   cached per user for `config('finuoso.guidance.cache_ttl')`, so rules run once per window
   rather than once per page load. Still open: rules backed by `DebtPayoffCalculator::simulate()`,
   `RetirementProjector::project()` or `InsuranceNeedsProjector` are **materially more expensive**
   even once per window, and want a cheap pre-gate (does the user even have debts?) before the
   projector is touched. The snapshot is computed in full, so a lazily-evaluated or
   `cacheable()`-flagged rule is the documented lever if that becomes a problem.
4. ~~**`requiresAccounts()` is still unexercised by any real rule.**~~ **Settled 2026-08-26** by
   1.12 and 1.13, the first shipped rules to set it true. Every other ledger-derived idea below
   still sets it, and now follows a path a real rule has walked rather than one only
   `GuidanceEvaluatorTest`'s invented rules had.
5. **Thresholds belong in `config/finuoso.php`**, next to `budget_variance` and
   `backfill.plausibility`, not as private consts scattered across forty classes — with the
   exception of rules that should ask an existing service what "over" means, the way
   `OverBudgetRule` asks `BudgetVarianceService` rather than restating it.
6. **The honesty test the ROADMAP already applied.** A standing outlier rule over stored
   history was declined because "it produces a false positive every time life genuinely
   changed". Several ideas below fail that same test and are marked accordingly.

---

## 1. Debt — the richest untouched seam

`DebtPayoffCalculator` already computes almost every one of these; the rules are mostly a
matter of reading a key that nothing currently surfaces outside the advisor page.

**Built 2026-08-16**, with the payoff-plans work:

- `promo-ending` (`PromoRateEndingRule`) — 1.2, at three months rather than sixty days. It
  **excludes deferred-interest debts**, which have their own rule below; two nudges about the
  same card read as a bug rather than as emphasis.
- `deferred-interest-deadline` (`DeferredInterestDeadlineRule`) — **not in this catalog**,
  because the column it reads did not exist when the catalog was written. It is the sharpest
  debt nudge the app has: interest that is only postponed and charged in full at the deadline, so
  the cost of being a month late is every month of it. Fires only when the current payment will
  not clear the balance, and names the exposure.
- `debt-budget-surplus` (`DebtBudgetSurplusRule`) — the *mirror* of 1.10 and the commoner case:
  the budget funds more than the minimums and the plan is not spending the difference, so the
  projection is pessimistic for no reason. It also retires 1.10's stated fragility — the link is
  now `debt_accounts.category_id` rather than group-name matching, so §8's data gap is closed for
  both directions and 1.10 itself is now cheap to build.
- `high-apr-vs-savings` (`HighAprVersusSavingsRule`) — §7's cross-domain case, built as the
  *only* contact between debt and savings goals. Read-only on both sides by design; see the
  debt–savings contact rule in docs/architecture.md for why there is no link.

**Built 2026-08-26**, alongside a catalog re-check against the recent debt-advisor and
retirement work:

- `debt-never-pays-off` (`DebtNeverPaysOffRule`) — 1.1, unchanged from the row below. Reads the
  current-course baseline `DebtPlanProjector::project(null, ...)` already computes; needs no new
  simulation.
- `debt-payment-underbudgeted` (`DebtPaymentUnderbudgetedRule`) — 1.10. `DebtBudgetReconciler`
  already returned a `shortfall` figure alongside the `surplus` `debt-budget-surplus` reads; this
  rule is that other half, and the two are mutually exclusive by construction.
- `debt-plan-unapplied` (`DebtPlanUnappliedRule`) — **new, 1.6**: a saved-but-unapplied
  `DebtPlan` that projects materially better (10%) than the current course, the debt mirror of
  `retirement-strategy-unapplied`. Distinct from 1.5 `strategy-costs-more` below — this compares
  a saved *plan* against the current course, not avalanche against snowball within it — so it did
  not retire that item's data gap or its unbuilt status.

1.5 (`strategy-costs-more`) also lost its data gap: `debt_plans.strategy` now persists a chosen
strategy, though only for a named plan — the baseline still has none.

**All of §2 is now built** (2026-08-19), alongside the retirement planner's drawdown model. 2.2
`retirement-at-risk` is deliberately *not* its own key — it is folded into 2.1 as branching copy and
severity, exactly as its own row advises. Five rules were added that this catalog could not have
listed, because the data they read did not exist: `retirement-pot-depletes` (the pot empties before
the life-expectancy horizon — invisible to the health score, which reads 100% for a plan that hits
its target and then runs dry), `retirement-spend-unset` and `retirement-spend-stale` (the spend
figure and its stored derivation), `retirement-strategy-unapplied`, and
`retirement-contribution-headroom`.

That last one is **§7.1's missing retirement leg**, and the reason the flagship cross-domain rules
are now buildable: the ladder's buffer → high-APR debt → **retirement gap** → goals had no middle
term, because nothing outside the retirement page read the projector's shortfall. It defers to any
debt at 15% APR or more — expressed as *dormancy*, so the guidance page says why it is standing
aside — which is what stops it and `debt-budget-surplus` claiming the same dollar. See the
shared-capacity rule in `docs/retirement-rules.md`.

| # | Key | Class | Signal (exact) | What it says |
|---|---|---|---|---|
| 1.1 | `debt-never-pays-off` | B | `DebtPlanProjector::project(null, ...)['never_pays_off'] === true` → quote `monthly_increase_needed` | **Built 2026-08-26.** The plan does not converge: payments do not cover interest. It is a hard arithmetic fact, not a judgment. Warning, `Monthly`, dismissible (left at the default rather than making it the app's second non-dismissible rule without separate discussion). |
| 1.2 | `promo-apr-ending` | C | `DebtAccount::hasPromo()` and `promo_ends_on` within 60 days | A rate step-up is scheduled. Quote the debt and the date; `rateFor()` semantics mean the payment stops making the same progress the day it lands. Warning, `Monthly`, snooze short (the deadline is real). |
| 1.3 | `promo-apr-expired` | C | `DebtAccount::promoExpired()` **and** `debt_accounts.updated_at < promo_ends_on` | The promo ended and the row has not been touched since — so `apr_pct` is now in force and the user has not re-planned. The `updated_at` half is what stops this nagging someone who already dealt with it. |
| 1.4 | `no-extra-payment` | E | `debt_plan_settings.extra_payment == 0` and debts exist → run `simulate()` twice, at 0 and at a nominal extra | The quantified opportunity: "$50/month would clear this 14 months sooner and save $1,240." This is the flagship *smart path* — it names a number rather than a virtue. Info, `Annually`. **Stale premise as of 2026-08-20**: no UI sets `extra_payment` above 0 any more, so this condition is now trivially true for everyone — see the ROADMAP entry on a stacking redesign before building this. |
| 1.5 | `strategy-costs-more` | E | `compare()['interest_saved_by_avalanche']` above a dollar floor, while the user is using snowball | Avalanche would cost less. Must stay Info and stay dismissible — snowball is a deliberate psychological choice, not an error, and a rule that calls it a mistake is one users switch guidance off over. Needs the user's *chosen* strategy to be persisted; `debt_plan_settings` has no `strategy` column today (**data gap — see §8**). |
| 1.6 | `debt-plan-unapplied` | E | `DebtPlanProjector::compare()`: a saved-but-unapplied `DebtPlan`'s `saved` ≥ 10% of the baseline's `total_cost`, or it clears `never_pays_off` where the baseline does not | **Built 2026-08-26.** A saved plan projects materially better than the current course and was never applied — the debt mirror of `retirement-strategy-unapplied`, not a rebuild of 1.5 above (this compares a saved plan against the current course, not avalanche against snowball within it). CTA lands on the Plans tab, never the apply action itself — applying is a one-way write behind its own confirm modal. Info, `Annually`. |
| 1.7 | `promo-relief-ending` | C | `promoPayByRelief()` returns rows and the promo ends within N months | The subtle one the advisor already knows: an active promo is *lowering* a pay-by payment, so the required payment jumps when it ends. `delta` is the figure to quote. |
| 1.8 | `debt-balances-stale` | F | An **unlinked** open debt whose `updated_at` is older than `finuoso.debt.balance_stale_months` (3) | **Built 2026-09-13.** Every projection on the advisor page is built on balances that have since moved — a linked debt included, since `owedBalance()` is read on save and never again. Two corrections to this row's original wording. The signal is the **candidate set**, not `max(updated_at)`: retirement accounts sum into one pot so the freshest is a fair proxy, but debts are independent records each feeding its own payoff date, and under `max` renaming one card yesterday silences the rule while four mortgages rot. And it is scoped to **unlinked** debts, which is what makes it disjoint from 1.12/1.13 by construction (they require `account_id`, this requires its absence) rather than by a priority tiebreak — and is honest besides, since a linked debt needs no nudge to say what it owes. Cadence is Monthly with a 90-day snooze rather than this class's Annually: a three-month question answered annually sleeps through three quarters of the drift. CTA is `/balances`, the review screen that also carries manual savings goals. |
| 1.9 | `payoff-freed-payment` | E | A debt's `balance <= balance_target` (or 0) while `debt_plan_settings.rollover = false` | A payment has come free and is leaving the plan rather than cascading. Offer both: turn rollover on, or redirect it to a goal. **Partly superseded 2026-09-13** by `debt-paid-off` below, which fires on the same balance test without the rollover clause. What is left here is only the *redirect* half, which still wants the allocation surface. |
| 1.14 | ~~`debt-paid-off`~~ | E | **Built 2026-09-13.** An **open** debt whose `balance <= coalesce(balance_target, 0)`. Not in the original catalog: it is the data-backed core of 1.9 and 7.5, and needed neither of the things those were waiting on. Names the freed payment from the **stored** `minimum_payment` — `effectiveMinimumPayment()`'s clamp answers $0 for exactly the debt this fires on. CTA closes it out. |
| 1.10 | `debt-payment-underbudgeted` | B | `DebtBudgetReconciler::forUser()['shortfall']` above `MIN_MEANINGFUL_SURPLUS` | **Built 2026-08-26.** Cross-domain: the budget does not fund the minimums the debt plan assumes. No longer group-name matching — `debt_accounts.category_id` (closed alongside `debt-budget-surplus`) made this the surplus rule's straightforward mirror, and `shortfall` was already computed and unread. |
| 1.11 | `debt-not-in-plan` | A | A `CreditCard` account with `currentBalance() < 0` and no `DebtAccount` of a matching name | The advisor is planning around an incomplete picture. `requiresAccounts()` **true**. `debt_accounts.account_id` (2026-08-2x) gives a *linked* debt a real match, but an unlinked credit card still needs name matching or a stronger heuristic — considered for this batch and **declined for now**, left for a later pass. |
| 1.12 | `debt-charges-unmodelled` | C | A linked debt with `monthly_charge` null whose ledger account shows meaningful non-transfer spending | **Built 2026-08-26.** The card is still being used and the payoff date assumes it is not. `requiresAccounts()` **true** — this and 1.13 are the app's first, so the registry's gate is now proven by real rules. Reads `App\Services\CardChargeObserver`; the cheap `whereNotNull('account_id')` pre-gate is in `dormantReason()`. Must **not** fire for somebody who clears the card every cycle (`ChargeObservation::isTransactor()`) or on trivial amounts — the honesty test §0.6 applies squarely. |
| 1.13 | `debt-charges-drifted` | F | A linked debt whose stored `monthly_charge` sits outside `charge_drift_ratio` of a fresh reading | **Built 2026-08-26.** The hygiene half, and what closes the charge forecast's loop: nothing recomputes a stored figure on its own (the charge-basis rule requires re-basing be explicit), so something has to notice the ledger has moved. **Both directions fire**, and they are different messages — a figure that is too high overstates the payoff date, and the person who actually cut their spending has earned the better number as much as the other has earned the warning. Copy is `App\Support\ChargeNotice` so the nudge and the edit modal cannot drift apart. |

**1.12 and 1.13 are mutually exclusive by construction** — one requires a null `monthly_charge`, the
other a non-null one — the same guarantee 1.10 and `debt-budget-surplus` rest on. That was the
condition for adding two rules to a family that already had seven while per-family suppression
(§0.1) is still unbuilt: at most one of them can ever fire for a given card.

## 2. Retirement

`RetirementProjector::project()` returns `status`, `health_score` and
`required_monthly_contribution` and **nothing outside the retirement page reads them**.

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 2.1 | `retirement-off-track` | D | `project()['status'] === 'off_track'` (score < 80) | Quote `required_monthly_contribution` minus the current Σ `monthly_contribution` — the gap in dollars per month, which is the only form of this fact anyone can act on. Warning, `Annually`. |
| 2.2 | `retirement-at-risk` | D | `status === 'at_risk'` (80–99) | Same shape, softer copy, Info. Probably **fold into 2.1** with branching copy rather than shipping two rules — the registry does not need two keys for one question. |
| 2.3 | `retirement-no-target` | A | Plan exists, `target_amount <= 0` → `health_score` is null and `status` is `'unknown'` | Without a target the whole page computes nothing. High-value, cheap, and it is a genuine data deficit. |
| 2.4 | `retirement-no-accounts` | A | `RetirementPlan` exists but zero `retirement_accounts` | |
| 2.5 | `retirement-no-plan` | A | Retirement accounts exist but no plan row | The inverse; either way the projector cannot run. |
| 2.6 | `no-employer-match` | E | Any account with `monthly_contribution > 0` and `employer_match_monthly == 0` | "Is your employer match recorded?" — deliberately a *question*, because a zero may be true (no match offered) or may be an unrecorded one. There is no match-cap column, so the app cannot claim money is being left on the table (**see §8**); it can only ask whether the figure is right. |
| 2.7 | `retirement-return-unset` | A | `expected_return_pct == 0` on an account with a balance | FV falls back to simple addition, so the projection silently understates. A quiet correctness bug from the user's point of view. |
| 2.10 | `retirement-return-optimistic` | A | **Built 2026-08-31.** `expected_return_pct` above `RiskProfile::Aggressive` on a funded account | The mirror of 2.7: a zero makes every figure too low, an unreachable rate makes every figure too high, and the second is worse because nothing on the page looks wrong. **One key, branching severity** per 2.2's note — Warning above `MarketAssumptions::ceiling()` (the all-stock return, so no mix reaches it), Info between that and the Aggressive preset (a real position, not an impossible one). A stated mix is never flagged: it blends through the same table the ceiling comes from, so only an override can exceed it. `Annually`. |
| 2.8 | `retirement-balances-stale` | F | `max(retirement_accounts.updated_at)` older than a year | The projection compounds from a balance nobody has confirmed. |
| 2.9 | `retirement-age-reached` | F | `birth_date` + `target_retirement_age` now in the past → `months_to_retirement == 0` | The plan has run out of horizon and `required_monthly_contribution` is null. The page still renders; nothing else ever mentions it. |

## 3. Ledger and accounts (`requiresAccounts() = true`)

This whole section is what the ROADMAP wanted from "a sixth, accounts-gated seed rule".

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 3.1 | `uncleared-piling-up` | F | `currentBalance()` vs `clearedBalance()` differ by more than a threshold, or a count of `status = Uncleared` rows older than N days | The ROADMAP's own named candidate, and the model already computes both halves. |
| 3.2 | `uncategorized-transactions` | A | Count of `transactions.category_id IS NULL` above a threshold for the current year | Every categorized rollup — the worksheet ghosts, the report — silently understates by this amount. The ledger importer deliberately lets these through (the importer-asymmetry rule), so they accumulate by design and nothing ever asks about them. |
| 3.3 | `ledger-ahead-of-worksheet` | C | `TransactionSummaryService::totalsForYear()` has totals for (category, month) cells with **no** `tracking_entries` row | These are exactly the ghost placeholders the worksheet already draws with an accept ✓ — so the nudge is "N cells can be filled in with one click each", which is about as actionable as guidance gets. |
| 3.4 | `ledger-disagrees-with-worksheet` | C | Same source, but a stored cell differs from the ledger total by > X% | The worksheet is the source of truth by design, so this must be phrased as *worth a look*, never as an error. |
| 3.5 | `bank-connection-attention` | A | **Built 2026-10-21.** A `bank_connections` row in `needs_attention` | The only way an owner hears that a sync stopped: the worker records the failure on the connection and nothing else speaks, so the ledger just goes quiet and reads as a month of no spending. Names the provider's own error, points at Reconnect. Warning, `Monthly` (repaired and broken again is a new fact). Dormant while bank sync is off. |
| 3.5 | `bank-held-review` | A | **Built 2026-11-14.** `remote_transactions` in state `held` on a feed into an active ledger | A held row is the safe failure, but a genuine one is spending the ledger does not show, and the card that counts them ships collapsed. Points at `/bank-review`. Info, `Monthly` (a queue cleared and refilled is a new fact). Dormant while bank sync is off. |
| 3.5 | `ledger-review-overdue` | A | **Built 2026-11-20.** A synced row still awaiting a category, or filed automatically after its ledger's review checkpoint, that **entered the ledger** more than `bank_sync.review_after_days` (30) ago | The narrow, aged half of 3.2. The ledger already counts both every visit, so this speaks only once a backlog has gone a month unopened — never daily. Measured from `created_at`, not the posted date, or a first sync of ninety days of history is overdue on arrival. Points at the oldest ledger with the category review open (`?categorize=1&review=1`). Info, `Monthly`. Synced rows only: an imported row was seen on its preview. Dormant while bank sync is off. |
| 3.5 | `ledger-gone-quiet` | F | `max(transactions.date)` on an active account older than ~45 days | Either the account is dormant or importing has lapsed. Pair the CTA with `import.create`. |
| 3.6 | `import-lapsed` | F | Account has rows with `source = Import` and `max(imported_at)` older than ~60 days | Narrower and more honest than 3.5: it only fires for accounts the user *was* importing, so it cannot nag someone who tracks by hand. |
| 3.7 | `overdrawn-account` | C | `currentBalance() < 0` on a `Checking`/`Cash`/`Savings` account | Warning. Trivially cheap, unambiguous. |
| 3.8 | `thin-cash-buffer` | D | Σ `currentBalance()` over `Checking + Savings + Cash` < one month of budgeted outflow (`BudgetSummaryService::totalsForYear()` expense total ÷ 12) | **The emergency-fund deficit** — the most consequential structural gap the app can see, and it needs no new data at all. Frame in months of cover, not in dollars. |
| 3.9 | `no-accounts-yet` | A | Accounts feature on, zero accounts | Low priority; the feature is optional and the empty state already says so. Probably **not worth a rule**. |
| 3.10 | `closed-account-nonzero` | F | `active = false` with a non-zero `currentBalance()` | Hygiene; the balance still counts toward net worth. |
| 3.11 | `duplicate-payees` | F | Many distinct `payee` strings normalizing to the same fingerprint stem | Speculative and noisy — **listed to be rejected** unless a payee-cleanup UI ever exists. |

## 4. Budget and tracking

`over-budget` is the only rule here today, and it fires on *unfavorable per-month cells*. The
gaps around it are the plan-level contradictions and the "your budget is wrong, not your
spending" cases.

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 4.1 | `budget-over-allocated` | B | `BudgetRemaining::of(totalsForYear()['cashFlows'])` < 0 for the current year | **income − expense − transfers is negative: the plan cannot work before the year even starts.** The planner already tints this red and the chip already shows it, but only to someone standing on that page. Cheap (one grouped query), unambiguous, and about as close to "a deficit we recognize" as the phrase gets. Warning. |
| 4.2 | `budget-barely-balances` | B | `0 <= remaining < BudgetRemaining::warnWithin()` ($200) | The amber band, same source. Fold into 4.1 with branching copy rather than a second key. |
| 4.3 | `income-not-budgeted` | A | `cashFlows[Income] == 0` while expense budget > 0 | Budget Remaining, the savings rate and both report gauges are all meaningless without it — several of them read as catastrophic rather than as unknown. A genuine data deficit masquerading as a crisis. |
| 4.4 | `nothing-to-savings` | B | No `Transfer` category, or `cashFlows[Transfer] == 0`, while remaining > 0 | Nothing in the plan moves money out to savings. The natural CTA is a savings goal, which makes this a *path* rather than a complaint. |
| 4.5 | `budget-chronically-wrong` | C | Over `ytdComparison()`: a category whose `actual_ytd` beats `expected_ytd` past the alert threshold in **≥ 3 distinct months** (from `cellStates()`) | Distinct from `over-budget` in the *conclusion*: one bad month is an event, four is a wrong budget. CTA is the planner, not the report. Probably the single most useful budget nudge after 4.1. |
| 4.6 | `budget-never-spent` | E | A category budgeted > a floor whose `actual_ytd` is under ~40% of `expected_ytd` with ≥ 6 months elapsed | The favorable direction `BudgetVarianceService` deliberately ignores — money reserved that never leaves. The *opportunity* framing (reallocate it) is what makes this worth saying at all. |
| 4.7 | `spending-untracked-category` | A | `tracking_entries` exist this year for a category with no `budgets` row (or amount 0) | Spending outside the plan entirely; the report shows it against nothing. |
| 4.8 | `savings-rate-falling` | D | `savingsRate()['rates']`: last complete year materially below the one before | Trend, not level — no normative claim about what a *good* rate is, which keeps it honest. Needs ≥ 2 complete tracked years. |
| 4.9 | `savings-rate-negative` | B | Latest complete year's rate < 0 | Spent more than earned over a full year. Warning. Note `savingsRate()` returns **null** when income ≤ 0, which must read as "unknown", never as zero. |
| 4.10 | `discretionary-heavy` | E | Actuals summed by `categories.show_as == Discretionary` as a share of total expense above a threshold | `SpendingStyle` is captured on every category and **read by essentially nothing**. This is the one nudge that can answer "where would I even cut?" — and it is descriptive ("discretionary spending is 22% of your outflow"), not a scolding. |
| 4.11 | `fixed-cost-heavy` | D | `Fixed` share of expense above ~55% | Structural inflexibility: a shock cannot be absorbed by cutting, because there is little to cut. Advisory, `Annually`. |
| 4.12 | `big-mover` | C | `topMovers()` top row where `abs(change)` exceeds both a dollar floor and a % floor | "Groceries is up $1,900 on last year." Already computed for the report; nothing pushes it. |
| 4.13 | `estimates-never-refined` | F | `TrackingCoverage::byYear()['estimated']` > 0 on a year, unchanged for N months | Backfill wrote `TrackingSource::Estimate` rows precisely so an estimate could decay into real data; nothing reads the column yet. Ties directly to the ROADMAP's open "report caveating an estimated year" question. |
| 4.14 | `year-half-tracked` | A | Mid-year: `TrackingCoverage::forYear(current)` entered/total low with ≥ 6 months elapsed | Broader than `track-last-month`, which asks about one month only. Risk of overlap — **ship one or the other, not both**. |
| 4.15 | `implausible-history` | — | `HistoryPlausibilityService::check()` flags on stored years | **Listed to be rejected.** The ROADMAP already declined exactly this ("a standing outlier rule over already-stored history") because it false-positives every time life genuinely changed and there is no moment where the user is looking at the number. Recorded here so it is not re-proposed a third time. |

> **2.10 `retirement-return-optimistic` is not a counter-example to 4.15**, and the difference is worth
> stating because the two look alike. 4.15 was declined on two grounds and 2.10 clears both. It flags a
> value for exceeding a **ceiling the app's own model implies** — no mix of stocks, bonds and cash reaches
> it — rather than for being unusual against a history that may simply have changed. And there *is* a
> moment where the reader is looking at the number: the return field in the account modal, where
> `resources/js/return-check.js` says the same thing live. A rule with neither of those still does not
> belong here.

## 5. Savings goals

`revisit-savings-goal` covers *ongoing* goals only, and since 2026-09-07 only those whose target
the user typed — a goal carrying a `target_source` is `goal-target-drifted`'s business instead, and
the two are disjoint by construction. Dated goals — the ones with a trend and a deadline — still
had no guidance at all, despite `SavingsGoalStatus` computing exactly that, until 5.3 and then 5.1
were built.

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 5.1 | ~~`goal-behind`~~ | C | **Built 2026-12-08** (`GoalBehindRule`, 0.3.7). `status() === Behind` on a **dated**, open goal with a `GoalPace` (so not past its date — 5.2's), started at least a month ago, and **not** one of `goal-balance-stale`'s goals: it asks that rule's own query (`StaleFigureReview::staleGoalCandidates()`) and steps aside, so one goal never carries both. Quotes the catch-up figure and states it rather than prescribing it. Warning. |
| 5.2 | `goal-deadline-passed` | C | `target_date < today` and not `isFullyFunded()` | The deadline came and went. Offer the two real answers: extend the date, or make it ongoing. |
| 5.3 | ~~`goal-reached`~~ | E | **Built 2026-09-13**, alongside the close-out feature. `isFullyFunded()` on a dated, **open** goal; CTA finishes it. **Its "needs `done` state to retire it" note is struck rather than honoured** — a finished goal is now a stored fact (`savings_goals.closed_at`), so the condition stops being true when the reader acts and `evaluate()` returns null, which is the ordinary path. See the close-out rule in `docs/savings-goal-rules.md`. |
| 5.4 | `goal-overfunded` | E | `progressSegments()['percent']` well past 100 on an ongoing goal | The bar already splits to show the overage. Money sitting past its target may be worth moving. Overlaps `revisit-savings-goal` — **fold in** rather than adding a key. |
| 5.5 | `goal-not-linked` | A | Accounts enabled, goal has no rows in `account_savings_goal`, `current_amount` unchanged for months | A manual goal is only as fresh as the last time it was hand-edited; linking makes it live. `requiresAccounts()` true. |
| 5.6 | `no-goals-at-all` | A | Zero `savings_goals` while a budget exists | Low priority and easy to make preachy. Better as the *CTA of* 4.4 than as its own nudge. |
| 5.7 | ~~`goal-target-drifted`~~ | F | **Built 2026-09-07.** A derived goal whose recipe no longer produces the figure it was set from, past `GoalTargetEstimator::meaningful()`. Both directions speak, as `debt-charges-drifted` does. |
| 5.8 | ~~`goal-balance-stale`~~ | F | **Built 2026-11-19** (`GoalBalanceStaleRule`, 6 months, carried on `/savings-goals`). `open + whereNotNull('target_date') + whereDoesntHave('accounts') + whereNull('target_source')` and not `isFullyFunded()`, `updated_at` older than ~6 months | The gap the balance review left behind (2026-09-13): a **dated manual** goal's `current_amount` is watched by nobody — 5.1/5.2 read its trend but never ask whether the figure is real, `revisit-savings-goal` owns *ongoing* goals, `goal-reached` fires only when funded, and 5.7 requires a `target_source`. Disjoint from all three by that construction. It cannot ride on 1.8's CTA: that rule is dormant for a reader with no debts, so three stale goals would go unmentioned. Ships as a deliberate fourth savings rule with the argument in its docblock, or not at all. Superseded note: the review now touches a *ticked* dated goal even when unchanged (only ongoing goals still move only on change, for `revisit-savings-goal`), because the confirm checkbox makes a tick an explicit answer to this rule. |

## 6. Life insurance

`InsuranceNeedsProjector`'s `summary` already names its own verdict (`status`), and nothing
outside the page reads it. Every rule here needs a cheap pre-gate (does a scenario exist?)
before the projector is run.

**Built 2026-09-08**, the first three of this section:

- 6.5 → `insurance-no-insured` (`InsuranceNoInsuredRule`)
- 6.2 → `insurance-coverage-runs-out` (`InsuranceCoverageRunsOutRule`)
- 6.1 → `insurance-underinsured` (`InsuranceUnderinsuredRule`)

Three things about that batch. The keys took an **`insurance-` prefix**, unlike the bare names
below, matching the `debt-*` / `retirement-*` families already in `GuidanceRegistry::TYPES` —
`scenario-has-no-insured` in particular does not say which kind of scenario. All three are
**disjoint by construction**, which is what let a family of three land while per-family
suppression is still unbuilt: 6.5 speaks only for a scenario naming nobody, and 6.1/6.2 skip
exactly those and then split on whether the gap is open today. And 6.2 needed the projector to
grow the figures it reads (`first_gap_year`, `last_gap_year`, `peak_gap`, `peak_gap_year`, and a
`coverage_runs_out` arm on `status`) — see the coverage-cliff rule in `docs/insurance-rules.md`.
They share `App\Guidance\Concerns\ProjectsInsuredScenarios`, which shares the *loop*, not the
result; §9's "one projection per snapshot" is still outstanding.

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 6.1 | ~~`underinsured`~~ | D | `summary['status'] === 'underinsured'` → quote `current_gap` | **Built 2026-09-08** as `insurance-underinsured`. Warning, `Annually`. It quotes `peak_gap` beside `current_gap`, because level cover against a need that grows is short by more every year and the larger figure is the one to buy against. Fires for the no-coverage baseline too — a real need with nothing against it is the plainest case there is — so the copy names the shortfall rather than a policy. |
| 6.2 | ~~`coverage-runs-out`~~ | D | `summary['status'] === 'coverage_runs_out'`, and `first_gap_year` within 10 years | **Built 2026-09-08** as `insurance-coverage-runs-out`. Covered today, not covered through the years that matter — a cliff that is invisible unless you read the chart. More valuable than 6.1, because it fires *before* the gap opens. **Two corrections to the signal as written**: `covers_through` was never on `summary` (it is per-plan, in `plans[]`), and the `self_insured_year is later` clause is redundant — a plan whose cover outlasts the need has `covers_through == end_year` by construction, so a lapse past that year cannot reach this arm. The window is **10** years rather than ~5: a term is replaced years ahead of expiry, since premiums rise with age and insurability can change, so five is already late to be told. |
| 6.3 | `term-policy-expiring` | C | An `InsurancePolicy` with `end_year` within ~2 years on the active plan | Concrete and dated, where 6.2 is derived. |
| 6.4 | `whole-life-coverage-stale` | F | `InsurancePolicy::coverageIsStale(currentYear)` | The model already answers this and the page already shows a badge; the nudge extends it to someone who never opens the tab. Every projection past it is built on a lapsed carrier figure. |
| 6.5 | ~~`scenario-has-no-insured`~~ | A | `insured_id IS NULL` on a scenario that has line items | **Built 2026-09-08** as `insurance-no-insured`. Per the insured rule, coverage counts **nothing** — the scenario silently reports a total gap. A data deficit that looks exactly like a catastrophe, and it is a **prerequisite** for 6.1 rather than a peer: without it, every half-configured user is told they are a million dollars short of cover they may well hold. No projector run; it is one column on one table. Gated on having line items, since a scenario with nothing in it has no need to be short of. |
| 6.6 | `scenario-on-no-coverage-baseline` | A/D | `policy_plan_id IS NULL` while plans exist and need > 0 | Ambiguous by design: the baseline is a legitimate *choice* ("I hold nothing"), so this must be phrased as a question. Only fire when the user owns plans that they have not made active. |
| 6.7 | `insurance-link-broken` | F | Any projector row with `link_broken: true` | A line item points at a deleted debt/account and has silently fallen back to `base_amount`. Pure correctness. |
| 6.8 | `premiums-unrecorded` | A | `summary['annual_premiums'] == 0` with policies present | Cheap; low value. Listed for completeness. |
| 6.9 | `over-insured` | E | `gap == 0` across the whole horizon **and** `current_coverage` well above `peak_need`, with `annual_premiums > 0` | The opposite alarm, and the one nothing in the app makes: premiums spent on cover the analysis never asks for. Needs a floor generous enough not to punish a deliberate cushion, which is the part to design — the mirror of 6.1 is a rule about *money*, not about exposure. Note `self_insured_year` is already the mild version of this on screen. |
| 6.10 | `self-insured-year-reached` | E | `self_insured_year <= current_year` while `annual_premiums > 0` | The positive counterpart: the need has reached $0 and the policies are still being paid for. The one insurance nudge that hands money back, and the reason the Outlook tile keeps the self-insured year when there is no cliff to report instead. Needs `done`, since the condition stays true after the user acts on it. |

## 7. Cross-domain — the actual "smart paths"

Everything above answers "what is wrong *here*". These answer **"given everything, what should
I do next?"**. They are also the ones that need the most care, because they rank a user's
priorities for them.

| # | Key | Class | Signal | What it says |
|---|---|---|---|---|
| 7.1 | `surplus-unassigned` | E | `BudgetRemaining::of()` > a floor **and** (debts exist, or a goal is `Behind`, or retirement `status !== 'on_track'`) | "You have $340/month unassigned. It buys the most as extra debt payment / closing your retirement gap / catching up Goal X." **The flagship rule.** Ranks with the standard ladder — buffer, then high-APR debt, then retirement gap, then goals — and names *one* destination, not a menu. |
| 7.2 | `next-best-dollar` | E | A meta-rule: evaluates buffer (3.8), highest `apr_pct`, retirement gap (2.1), behind goals (5.1) and emits one nudge | The alternative shape to 7.1 — **one standing "next step" nudge** rather than a dozen competing ones. Strong answer to the volume problem: the ladder is the suppression mechanism. |
| 7.3 | `saving-behind-high-apr-debt` | E | Funding a goal while carrying `apr_pct` above ~15% on a material balance | The classic arbitrage. Must be phrased with the emergency-fund exception stated out loud, or it is bad advice for someone with no buffer. **Half of this is now covered at the point of choosing**: `App\Support\SavingsVersusDebt` (2026-09-08) gates `GoalTargetSource::DebtBalances` on the debt's own promo-aware rate and states the comparison in the goal modal and on the card. That is the *deliberate* case only — a reader who set out to save against a debt — so the unprompted half, someone funding an unrelated goal while a card runs, is still unbuilt. Note the gate's threshold is the cash rate rather than the ~15% here, and the two are not to be unified: the cross-feature sources rule in `docs/savings-goal-rules.md` says why. Since 2026-10 a favorable verdict is also checked against the reader's *other* debts, and `high-apr-vs-savings` is drawn on the savings page itself while it is Showing. **Since 2026-12-04 the unprompted half is built on the emergency-fund ladder**: `high-apr-vs-savings` fires on any meaningful surplus, offers an emergency fund's money above its starter cushion, and re-arms when that surplus grows; `debt-goal-deadline` covers a `DebtBalances` goal racing its debt's promotion. See the emergency-fund ladder rule in `docs/savings-goal-rules.md`. |
| 7.4 | `income-up-plan-unchanged` | E | Income `actual_ytd` materially above `expected_ytd` while budgeted transfers are flat | A raise that has quietly become spending. Genuinely insightful, entirely derivable from `ytdComparison()`. |
| 7.5 | `debt-freed-payment-idle` | E | A debt reached `balance_target` this year and neither `extra_payment` nor any transfer budget rose | The single highest-leverage moment in anyone's plan, and it passes unremarked today. A freed payment is exactly the kind of trigger the extra-payment stacking redesign in ROADMAP.md wants — this rule and that redesign should land together, not separately. **Half-answered 2026-09-13**: 1.14 `debt-paid-off` now names the moment and the freed figure. What is still unbuilt is the *idle* half — noticing that nothing rose to absorb it — which genuinely does need the stacking redesign. |
| 7.6 | `buffer-before-everything` | D | 3.8 fires **and** extra debt payment or goal funding is happening | Ordering advice: the buffer comes first. Only worth building alongside 7.2. **Built for the expensive-debt case, 2026-12-04**, as `emergency-cushion`: a *starter cushion* (the reader's own figure) before extra goes at a debt of 15% or more, rather than the whole buffer, which is the balanced approach the owner chose over buffer-first. It reads the fund by intent (`MonthsOfExpenses`), not by 3.8's account types. 3.8 itself, the no-debt buffer question, is still unbuilt. |

## 8. Data the app does not capture (what would block some of the above)

- **Chosen payoff strategy.** `debt_plan_settings` has `extra_payment`, `rollover`,
  `min_cascade_apr` — but **no `strategy` column**; the advisor compares both. 1.5 needs one.
- **Employer match cap / percentage.** `retirement_accounts.employer_match_monthly` is a flat
  dollar figure with no cap or salary basis, so the app can ask whether the number is right
  (2.6) but can never say "you are leaving $X on the table".
- ~~**Which goal is the emergency fund.**~~ **Answered 2026-09-07.** `savings_goals.target_source`
  is that flag: a goal whose target the app works out from `GoalTargetSource::MonthsOfExpenses`
  *is* the buffer, stated by the user rather than inferred from `AccountType`. 3.8
  `thin-cash-buffer` and 7.6 `buffer-before-everything` can read intent when they are built — the
  column is queryable precisely so they can. See the derived-target rule in
  `docs/savings-goal-rules.md`.
- **What counts as a debt-payment category.** 1.10 has to match on `group_name` text, which is
  user-editable free text. Fragile; possibly not worth building.
- **Income frequency / paydays.** Nothing here is month-boundary aware beyond the calendar.
- **A scheduler.** Every time-sensitive rule (1.2 promo ending, 6.3 term expiring) only speaks
  when the user happens to log in. The ROADMAP already names this: there is **no
  `schedule:run` anywhere in `docker/` or `deploy/`**, which is what blocks `Channel::Email`.

## 9. Recommended shipping order

Not all forty. The framework's cost per rule is low but the *user's* cost per rule is not, and
a Next Steps widget listing twelve cards teaches people to ignore it.

**Tranche 1 — plan contradictions the app can already prove (cheap, unambiguous, no new data):**
4.1 `budget-over-allocated`, ~~1.1 `debt-never-pays-off`~~ (**built 2026-08-26**),
~~6.5 `scenario-has-no-insured`~~ (**built 2026-09-08**), 2.3 `retirement-no-target`,
~~5.1 `goal-behind`~~ (**built 2026-12-08**). All five are hard
arithmetic or a missing required input — none of them is an opinion, and each maps to a page that
already shows it.

**Tranche 2 — the ledger seam, which finally exercises `requiresAccounts()`:**
3.3 `ledger-ahead-of-worksheet` (one-click accept, highest actionability in the app),
3.1 `uncleared-piling-up` (the ROADMAP's own candidate), 3.2 `uncategorized-transactions`.

**Tranche 3 — the structural gaps:** 3.8 `thin-cash-buffer`, 2.1 `retirement-off-track`,
~~6.1/6.2 insurance coverage~~ (**built 2026-09-08**), 4.8 `savings-rate-falling`.

**Tranche 4 — the smart paths:** 7.2 `next-best-dollar` as a *single* meta-rule, plus
1.4 `no-extra-payment` and 7.5 `debt-freed-payment-idle`.

**Before tranche 2 lands**, the remaining volume work in §0 is due: priority re-banding, and
per-family suppression so one domain cannot fill the list. (The widget cap and the per-load
cost were dealt with by the snapshot cache in 2026-08-14.)

**Prerequisite for tranches 3–4 — half of it now exists.** The pre-gate convention is
`GuidanceRule::dormantReason(User): ?string`: the evaluator calls it *before* `evaluate()`, so a rule
that returns a reason there never runs its expensive half at all. `simulate()`, `project()` and the
insurance projector therefore go in `evaluate()` and the cheap existence check ("does this user have
any debts?") goes in `dormantReason()`, phrased as the lowercase `once …` clause the guidance page
renders. It pays twice: the projector is skipped, and the rule reports *Waiting* rather than being
reported to the user as *All clear* on an account it has never been able to speak to.

Still outstanding: the projector-backed rules should share **one projection per snapshot**, the
way `GuidanceEvaluator` already shares its memo. Nothing does that yet, and the insurance batch of
2026-09-08 made it a little larger — `App\Guidance\Concerns\ProjectsInsuredScenarios` shares the
*loop* between two rules, not the result, so a cold snapshot still projects every scenario twice.
The retirement family is the bigger instance of the same debt at thirteen `outlook()` calls.
