# Guidance framework rules

The reasoning behind in-app nudges (`app/Guidance/`, `GuidanceEvaluator`, `user_nudges`, the Next Steps
widget, `<x-guidance-banner>` and `/guidance`). Read this before adding a rule or touching the evaluator
or its cache. Candidate rules not yet built are in `ROADMAP.md` under "Guidance framework"; read them
before inventing one.

**Not every message is guidance.** A one-shot message tied to an *occasion* rather than a condition (a
welcome, a season, a release) is a sign-in prompt (`docs/prompt-rules.md`, which carries the test for
telling the two apart), and it never appears on `/guidance`.

## The guidance rule

In-app nudges ("set up categories", "you have no 2026 budget yet") are a *registry of rules*,
`app/Guidance/`, in the idiom `WidgetRegistry` set and `ViewPreference` followed: **adding a scenario is
one class in `Rules/` plus one line in `GuidanceRegistry::TYPES`**, no migration and no new endpoint.

- **The rule.** A `GuidanceRule` answers `key`/`label`/`evaluate(User): ?Nudge` and overrides
  `dormantReason`/`priority`/`channels`/`cadence`/`requiresAccounts`/`dismissible`/`snoozeDays`. `Nudge`
  is a readonly value object, so a rule says *what to tell the user* and the surfaces decide how to draw
  it.
- **`dormantReason(User): ?string` is the prerequisite gate.** It keeps *you have handled this* (a null
  out of `evaluate()`, drawn as All clear) apart from *we have not asked yet*. **Not:** one null for both,
  which showed "Plan next year's budget" as done for the ten months it cannot fire. A non-null return is
  dormancy **and the reason shown to the user**, written as a lowercase `once …` clause ("Starts watching
  once three months are tracked").
  - The evaluator calls it **before `evaluate()`**, which makes it the cheap pre-gate the volume rule
    requires: a projector-backed rule answers "does this user even have debts?" with one `exists()`
    instead of a full `simulate()`. Cheap query there, expensive one in `evaluate()`.
  - **Dormancy outranks a stored answer**: a dismissed rule that loses a prerequisite reports Waiting with
    its `user_nudges` row untouched, so the answer still stands when it wakes.
- **`available()` filters `requiresAccounts()`** while `keys()`/`get()`/`all()` stay complete (the
  accounts-off rule's unguarded-lookup trap); `GuidanceController` resolves through the complete map
  deliberately.
- **The behavior is code; only the user's answer is data**: one `user_nudges` row per (user, key), shaped
  like `dashboard_widgets` rather than a JSON blob, because timestamps, counts and a snooze date in a blob
  are un-queryable. Rows are written when a nudge is *shown*, so nobody accumulates rows for guidance they
  never saw.
- **`App\Services\GuidanceEvaluator` is the whole of the reading**: one query for the answers, then the
  surviving rules in priority order, **memoized per user per request** and bound as a singleton in
  `AppServiceProvider`, since the dashboard renders two surfaces on one load.
- **Two axes suppress a nudge, as separate columns on purpose.** `snoozed_until` is a user-chosen delay
  (expiring **on** its date). `Cadence` is how long an *answer* stands, evaluated live against the row's
  `updated_at` rather than baked into an expiry at dismiss time, so retuning a rule from Annually to
  Monthly moves every existing row. That makes one write load-bearing: showing a nudge whose cadence has
  rolled over **puts its row back to `open`**, or the rule would silently re-suppress itself for another
  whole period (a bug visible only on the first day of one).
- **The surfaces.**
  - The **Next Steps widget** (in `WidgetRegistry::DEFAULTS`, so new accounts get it) lists every open
    nudge, and **`<x-guidance-banner>`** carries the single highest-priority one.
  - The banner is included **once** in `layouts/app.blade.php` and gated by a **view composer**, not by
    itself: the gate must run *before* the evaluator, or every page would evaluate the registry to render
    nothing. It shows on the user's landing page only (`UserSetting::landingRoute()`, which is why a user
    with no dashboard layout still meets guidance) **and** stands down where the Next Steps widget already
    covers it. Neither gate can be dropped: remove the widget, or land elsewhere, and the banner is the only
    surface.
  - **A nudge carried on the page it is about**: `GuidanceEvaluator::carried()` hands one rule's nudge to
    that page only while it is Showing and the banner is not already drawing it, and `<x-guidance-nudge>`
    draws it with the banner's answer buttons, so answering it there answers it everywhere. Today:
    `high-apr-vs-savings` and `goal-balance-stale` on `/savings-goals`, `debt-balances-stale` in the debt
    advisor's header. It exists because the banner reaches only the landing page.
  - **Email**: a rule whose `channels()` lists `Channel::Email` is in the weekly digest for a reader who
    has stopped signing in, read from the same snapshot (the digest section of `docs/prompt-rules.md`).
- **The topic rule.** A title is mostly read away from the page it is about (the dashboard, the landing
  page, an email), so it names its topic: *Life insurance falls short from 2034*, not *Your cover falls
  short from 2034*. A word that already does the job counts (*retirement*, *budget*, *savings*, *owe*,
  *charged*), but a name the reader chose does not: *Primary Earner Protection* or *"Avalanche"* says
  nothing about which tool it belongs to. `label()`, which `/guidance` shows in place of the title, follows
  the same rule. Titles stay short enough for one line, so put the topic in place of a vaguer word
  rather than in front of the sentence, and keep a new title shorter than the longest one already there,
  `debt-unplanned`'s loan title.
- **The off switch** is `guidance.enabled` in `ViewPreference::KEYS`, the one key there not scoped to a
  view and whose control is not on the page it acts on (Settings → General). It is honoured once inside
  the evaluator, so a new surface cannot forget to ask.

## Deficit classes

A rule recognizes one kind of deficit, and the kind decides how loudly and how often it may speak.

| Class | Meaning | Severity | Cadence |
|---|---|---|---|
| A. Data | The app cannot advise; something is missing | Info | Once / Annually |
| B. Plan | The plan itself does not add up | Warning | Monthly |
| C. Execution | Reality has diverged from the plan | Warning | Monthly |
| D. Structural | The plan adds up and still leaves the user exposed | Warning | Annually |
| E. Opportunity | Nothing is wrong; money could work harder | Info | Monthly / Annually |
| F. Hygiene | Stored figures have gone stale | Info | Annually |

## The volume rule

The cost of a rule is the reader's attention, and a Next Steps list of twelve cards teaches people to
ignore it.

- **Never two nudges about one record.** A new rule in a family is made **disjoint by construction** from
  its siblings (one requires a null column and the other a non-null one, or one steps aside by asking the
  other's own query), with the argument in its docblock. Per-family suppression is unbuilt (ROADMAP).
- **The honesty test.** A rule that false-positives every time life genuinely changes, or speaks when
  nobody is looking at the number, is declined (why a standing outlier rule over stored history was).
- **Cheap pre-gate, expensive `evaluate()`** (`dormantReason()` above). Each projector-backed rule still
  runs its own projection; sharing one per snapshot is unbuilt (ROADMAP).
- **Thresholds live in `config/finuoso.php`**, unless an existing service already says what "over" means
  (`OverBudgetRule` asks `BudgetVarianceService`).

## The guidance cache rule

`GuidanceEvaluator` returns a `GuidanceSnapshot`, not a list of nudges, and caches it per user for
`config('finuoso.guidance.cache_ttl')` (300s). Three layers avoid the same work: the banner's composer
never asks off the landing route, the singleton memoizes within a request, and the cache spans requests,
which is the one that matters as the registry grows.

- **The snapshot is computed in full**, evaluating even snoozed and dismissed rules, which is what lets
  `/guidance` say a nudge dismissed in March is *still true*.
- **Bump `CACHE_VERSION` whenever the snapshot's stored shape changes.** The cache store is the database
  everywhere (no Redis), so a warm entry outlives the release that wrote it and `deploy.sh` flushes
  nothing. `GuidanceSnapshot::fromArray()` is only the backstop, dropping unknown rule keys and falling back
  on a retired `Severity` rather than throwing. So the payload is **plain arrays and scalars, never
  objects**: a serialized enum case removed by a deploy fails on the way *out*.
- **The `guidance.enabled` check sits ahead of the cache**, so a user with guidance off writes no entry
  and turning it back on needs no invalidation.
- **No write-side invalidation, deliberately.** **Not:** a counter bumped from `Concerns\BelongsToUser`,
  exact freshness at the price of a write on every domain write, when the autosaving money grids fire one
  request per debounced cell. The exceptions are rare writes made *for* a rule:
  1. `GuidanceController`: the user answered a nudge.
  2. `UserSetting::booted()`: Accounts switched off changes *which rules exist*, and a stale nudge would
     point at a CTA that now 404s.
  3. `BalanceReviewController::update()`: confirming balances is the one domain write whose whole purpose
     is to answer a nudge, and without it the reader is told for five more minutes that their balances
     are four months old.
  4. `App\Guidance\FollowThrough` (the arrival rule), only for a save posted from a modal a nudge opened.
  5. `GuidanceActionController` and `DashboardWidgetController::store()`: the first *is* the nudge's own
     answer, and the second is a reader adding by hand the widget a suggestion offers.
  6. The tracking worksheet's writes: `TrackingController::upsertCell()` (amount saves and clears, not
     note-only saves), `clearMonths()`, `fillFromBudget()` and `copyMonth()`, `TrackingCsvController::commit()`, and
     `BackfillController`'s `commit()` and `adoptLedger()`. Filling in a month *is* the answer to
     `track-last-month`, and the dashboard went on saying "Nothing is recorded for November 2026 yet" for
     five minutes after November was filled in. This is the money grid the paragraph above names, so it
     costs one keyed cache delete per debounced cell save; that is the price accepted, on this path only.
     Each forget runs **after** the write, or a dashboard load in between caches the old answer again.
     (`TrackingTest::test_saving_a_cell_clears_the_cached_guidance`,
     `TrackingMonthActionsTest::test_filling_from_the_budget_clears_the_cached_guidance`.)

  7. `SituationController::update()`: saying you are self-employed is the answer to the employer-match
     question (`docs/situation-rules.md`).
  8. `DebtAccountController` and `SavingsGoalController`, `store()` and `update()`: adding or linking the
     debt is the answer to `debt-unplanned`, and creating the goal to `savings-without-goal`. The dashboard
     went on saying the advisor did not know about a car loan that had just been linked. Both are forms
     saved by hand, so the cost is one cache delete per save.
     (`DebtUnplannedRuleTest::test_adding_or_linking_the_debt_clears_the_cached_nudge`,
     `SavingsGoalTest::test_creating_a_goal_clears_the_cached_suggestion_to_create_one`.)

  9. `RetirementAccountController`, `store()`, `update()`, `link()` and `decline()`, and `AccountController`
     when *Not for retirement* changes: linking a ledger, or saying it is not retirement money, is the
     answer to `retirement-ledger-unlinked` (the ledger link rule in `docs/retirement-rules.md`), and
     adding the account to `retirement-unplanned`.
     (`RetirementLedgerLinkTest::test_linking_clears_the_cached_nudge`.)

  10. `BillController`, `update()`, `state()` and `price()`, and `BillDateController::update()`: ending a bill,
     marking it paid and taking its new price are the answers to the three bill rules (`docs/bills-rules.md`).

  View an eleventh with suspicion. The test is not "does this write change a rule's answer" (most do) but "is
  this write *for* the rule".
- **`recordShown()` runs on a cold compute only**, so `shown_count`/`last_shown_at` count evaluation
  windows rather than views. Nothing reads either, and the cadence rollover is unaffected because the TTL
  is far shorter than the shortest cadence.
- **The memo dies with the container in production but not in tests**, where one application serves many
  requests: `GuidancePageTest` calls `forgetInstance()` between them, or a cache test passes without
  consulting the cache.

## The re-arm rule

A cadence is a *clock*, and some answers should lapse on an *event*. **Not:** a clock alone, under which
$300 of surplus dismissed in February silenced $4,000 that appeared in June until January.
`GuidanceRule::rearms(Nudge $now, array $answered)` lets a rule say a standing answer is spent, and
`GuidanceEvaluator::speaks()` releases an answered row when **either** the cadence or `rearms()` says so.

- **It needs no column.** A dismissed row's `context` still holds the firing that was dismissed, because
  `recordShown()` only rewrites rows it is about to show; showing a re-armed nudge writes the new
  context, so the next dismissal is measured from that.
- **Snoozes are never re-armed**: "Not now" is a date the reader picked, and the snooze check runs first.
- **Compare meaningful change, never equality**: a different record, a different stage, a threshold
  crossed, a figure grown past a dollar floor *and* a share (the `GoalTargetEstimator::meaningful()` pair).
  Equality would undo a dismissal whenever a balance moved by a cent.
- **A context written before a rule kept the field it compares reads as "no reason"** (the `isset` guard
  each implementation opens with), or every row on file re-arms the day the rule ships.
- Who uses it: `high-apr-vs-savings`, `emergency-cushion` and `debt-goal-deadline` (the
  emergency-fund ladder rule in `docs/savings-goal-rules.md`), the adoption rules such as
  `debt-unplanned` and the three bill rules (a record the dismissed nudge did not name), and `life-insurance-dependents`
  (a younger child).

## The adoption rule

Every tool's own rules are dormant until the tool holds something ("once you have debts"), so a reader
who never opened a tool hears nothing from it, however plainly their data needs it. An **adoption
rule** reads the evidence a need leaves *elsewhere* (the ledger, the budget, the worksheet) and points
at the tool. `debt-unplanned` is the first: interest charged on an account no debt is linked to, or a
loan line with money on it and no debt linked (`docs/debt-rules.md`). `savings-without-goal` (a
savings account or line and no open goal), `retirement-unplanned` (a retirement line with money on it,
or an investment account, and no retirement account or plan) and `debt-without-asset` (a mortgage or
car loan by its own name or its line's, with no `asset_id`) followed.

- **Evidence, never inference.** The signal must prove the need, which is the honesty test applied
  hard: interest proves a carried balance, a card balance does not (a card paid in full shows one all
  month); a loan line proves a loan, a "Credit Card Payment" line does not. Candidates that fail it
  are recorded as declined in `ROADMAP.md`, not softened.
- **One rule per tool, tiers inside it.** The same debt can leave interest on its account and a
  payment line in the budget, so the strongest tier speaks and the rest wait (the volume rule).
- **Disjoint by absence.** The tool's own rules speak about its records; an adoption rule speaks
  only where no record points at the evidence (`account_id`, `category_id`). Never match a record to
  evidence by name: say "link it" instead.
- **Class A, `Severity::Info`, `Cadence::Annually`**, re-armed by a *new* record only.
- **Ledger tiers read through `Account::visible()`**, so Accounts off drops a tier rather than the
  rule, and a worksheet-only reader keeps the rest.
- **What the reader has said is evidence too.** `life-insurance-dependents` reads children under 18 from
  their situation, not a partner alone, which does not prove that anyone depends on this income.
- **Name lists stay in the rule.** `CategorySynonyms` drives import matching, so an adoption rule's
  vocabulary (loan names, interest category names) is its own constant, not a new concept.
- **An optional tool may be suggested.** A rule pointing at a module that is offered but off for this
  reader is allowed, once and on evidence only: it must **not** declare `module()` (the registry
  would hide it exactly while it matters), declares `suggestsModule()` so it is unavailable when the
  operator does not offer the module, goes quiet once it is on, takes `Cadence::Once` so a "no" at the first-run setup stays
  answered, and links to Settings → Tools.

## The guidance page rule

`/guidance` (`GuidancePageController`) is the deep dive: the registry grouped by `App\Guidance\RuleState`,
in the enum's **declaration order, which is display order**: *Showing now*, *Dismissed* (snoozed or
dismissed, with the date it comes back or a plain statement that it will not), *Not available* (needs the
ledger, which is off).

- **`Waiting` and `Quiet` are dropped from `$sections` before the section list is built.** **Not:**
  collapsing them behind a count, which as the registry grew meant a click to confirm a section of forty
  rows naming nothing to act on. The snapshot still computes both (the cache rule needs every rule
  evaluated); the controller is the only place that drops them.
- **`Waiting` kept its backing string while changing meaning** (its old sense is now `Dismissed`), safe
  only because `CACHE_VERSION` was bumped in the same commit. Do not assume these values have been stable.
- Only *Showing* renders open. *Dismissed* and *Not available* are **collapsed** behind the budget report's
  `.collapse-toggle`, heading and count visible, because *Dismissed* grows without bound. Which collapse
  is `RuleState::collapsedByDefault()`; the enum owns its label, blurb and badge too (the
  `SavingsGoalStatus` rule).
- Reached from the **account dropdown**, not the main nav, and from the Next Steps widget's footer, which
  links here unconditionally because the widget's `widget_limit` overflow needs somewhere to go.
- **Restore** (`action: restore`) is deliberately *not* gated on `dismissible()`: that guard stops guidance
  being waved away, and this is the opposite move, the only way to recover a `Cadence::Once` dismissal.
- **Refresh** is a plain form post, throttled per user (`RateLimiter::attempt`, `refresh_cooldown`
  seconds), with the button server-rendered `disabled` and the remaining seconds in `data-refresh-in`, so
  the limit survives with JavaScript off.
- Rows carry `data-guidance-reload`, opting out of `guidance.js`'s optimistic removal: here an answer
  *moves* a row between sections.

## The arrival rule

A nudge about **one record** lands the reader *in* the fix, not on the page that holds it. The CTA is
`App\Guidance\Arrival::url()`, `?guidance=<key>&target=<id>&focus=<section>`, and the landing controller's
`Arrival::fromRequest()` hands the view an `Arrival` or null. The view marks that row's **own** modal
trigger `data-guidance-arrival`, and `resources/js/guidance-arrival.js` (run a task after every other
DOM-ready initialiser) presses it, moves the `<x-guidance-arrival>` note into the opened modal, opens and
pulses the named section (`charges` presses `#chargeAdd` while it still shows), and takes the parameters
off the address so a reload does not reopen.

- **The URL is a claim checked against the snapshot.** `fromRequest()` reads the cached nudge for that key
  from any outcome that holds one (the guidance page draws a snoozed rule's button too). The request's
  three parameters must equal those in **that nudge's own `ctaUrl`**, and its path must be this page, so
  the target is always an id the rule picked for this user. A hand-edited URL renders an ordinary visit,
  never a 404. No text travels in the URL: the note's sentence is the nudge's title, read from the
  snapshot.
- **The page owns its focus whitelist**, passed to `fromRequest()` (debts: `charges`, `closeout`, `asset`; savings:
  `finish`, `cushion`, `months`, and `saving`, which the debt Overview's *Save for it* uses; scenarios: `insured`), and the JS looks each section up *inside the opened modal*.
- **It goes through the real trigger, never around it.** Each modal's `show.bs.modal` handler fills the
  form from `relatedTarget`'s `data-*`, so clicking the button is the only way to get it filled exactly as
  by hand. **Not:** opening the modal programmatically, a second way in for every page to learn.
- **The note leaves with the modal.** It carries the hidden fields that credit a save to the suggestion,
  and a reader who cancels and edits another row must not have that save credited.
- **Its help link is not `<x-help-link>`**, whose `#helpModal` cannot stack over the open one. It is a plain
  link with `popout=1` aimed at the pop-out window's name (`finuoso-help`), and **not** the pop-out
  button, which moves the launching tab on and would discard the half-filled form.
- **Closing the loop** is `App\Guidance\FollowThrough::status()`, wrapped around the writer's own flash in
  the saves an arrival leads to (debt update, debt close-out, goal finish, goal update, scenario update).
  It forgets the snapshot and **re-asks that one rule**: quiet means "That suggestion is taken care of";
  a different record means "Another is waiting in your suggestions: …"; still this record (an edit that
  set no charges) means nothing, because that claim is the one the class exists not to make falsely. It
  runs only when the post carries `from_guidance`.
- **A nudge about several records** (`debt-paid-off`, `goal-reached` when more than one qualifies)
  carries the key alone: nothing opens, the note renders as a visible strip, and the rows its `context` ids
  name are highlighted.
- **Not:** a tutorial modal per CTA, or a live step-by-step tour. Both put a step between the reader and
  the fix, both drift with every UI change across forty-odd rules, and the tour would have to track the
  toolbar collapse, the ledger ladder and scroll-locked modals.
- **Adopting it** is one `Arrival::url()` in the rule, the focus in the page's whitelist, an `@if` on that
  row's trigger (on its own lines, never mid-line) and, for a new section, a `FOCUSES` entry. Users:
  `debt-charges-unmodelled`, `debt-charges-drifted`, `debt-paid-off`, `goal-reached`,
  `insurance-no-insured`, `emergency-cushion` (savings: `cushion`), `emergency-fund-variable-income` (savings:
  `months`), `debt-goal-deadline` (savings: `finish`) and `debt-without-asset` (debts: `asset`, which presses *Pays for a home or car?*). A rule whose next step is a *page* rather than a modal (most retirement ones) stays a plain
  `route()`.

## The act-in-place rule

A rule that has already worked out its answer may offer to carry it out: "Use $189.50/mo", "Close it out",
"Add it". The nudge carries an `App\Guidance\NudgeAction` beside its link, and the rule's `act()` does the
write. It is guidance's only write to the reader's own records.

- **The button is a promise about one record and one figure**, and `NudgeAction::$token` names both
  (`debt:12:189.50`). `POST /guidance/{key}/act` (`GuidanceActionController`) evaluates the rule **afresh**,
  never from the snapshot, and answers 409 unless the token still matches. **Not:** trusting the id and
  amount in the request, or acting on whatever the rule says now: a page left open over a bank sync would
  write a figure nobody was shown.
- **Anything a projection reads confirms first.** `confirmText` opens `<x-guidance-act-modal>` (one per
  page, filled from the button by `guidance.js`, like the dismiss chooser) and says what will change and
  where to change it back. Null acts on the press, which is only for something undone on the next screen.
  Today that is adding a widget.
- **Offer it only where the full dialog would have nothing to ask.** `debt-paid-off` withholds its action
  while a balance is still owed or an open goal holds money, since the close-out dialog asks about both;
  the charge rules withhold theirs where the modal would offer no figure.
- **Write what the page would have written**, through the page's own service (`CloseoutService`,
  `DashboardWidget::place()`) or one shared by both rules (`ChargeForecastRebaser`).
- **The link stays**, as plain text beside the button, unless `replacesCta`. The digest and the client API
  carry the link alone: neither can confirm anything, and MCP stays read-only.
- **It is not an answer.** Nothing is stored on `user_nudges`; the write makes the rule go quiet by itself.
  So it is a separate controller from the answers, absent from `finuoso.access.always_open` (a read-only
  account may dismiss a nudge but not act on one) and from `/api/v1`.
- **All four surfaces draw `<x-guidance-cta>`**, so none can offer an action the others miss. The page
  reloads on success and never removes the nudge optimistically.
- `GuidanceActionTest` and `guidance.test.js` pin it.

## The widget-suggestion rule

`WidgetSuggestionRule` suggests a dashboard widget to a reader who has what it would show and not the
widget (class E, `Cadence::Once`, behind every rule about money).

- **One rule per widget type.** `user_nudges` holds one answer per rule key, and "Not now" to Debt Payoff
  must not silence Net Worth. Adding one is a subclass, a registry line and a place in `ORDER`.
- **Never one the reader removed.** `DashboardWidgetController::destroy()` records the type in
  `user_settings.removed_widgets`; adding the widget again and Restore defaults both leave the record.
  Restore defaults records nothing itself, since asking for the standard layout refuses no widget.
- **A type in `WidgetRegistry::DEFAULTS` gets no rule.** Everyone was given those, so a missing one was
  removed, perhaps before there was a record to say so.
- **One at a time**: each stands aside for a sibling ahead of it in `ORDER` that is still unanswered.
- **The condition is on the suggestion, never the layout.** The dashboard draws exactly the saved rows.

## The Next Steps widget carousel

The dashboard tile pages its open nudges one at a time through a Bootstrap carousel with its own dot
indicators (`dashboard/widgets/next-steps.blade.php`). **Not:** a stacked list, which made the card's height
a function of how many suggestions were open, on a grid whose point is a stable `h-100` card.

- `data-guidance-reload` is on every slide: the carousel tracks its active slide by DOM reference, and the
  an answer from the widget's own Dismiss chooser can remove the node on screen, leaving no `.active` item for the next
  indicator click. A full reload sidesteps re-synchronizing the carousel by hand.
- The dots are `.next-steps-carousel` in `app.scss`: Bootstrap's indicators are bars made for a photo,
  invisible on a card body, so `position-static` plus a themed color makes them a plain paging control.

## The dismiss choice rule

Every surface (the banner, a carried nudge, Next Steps and the `/guidance` rows) draws **one Dismiss**,
never a Later and Dismiss pair. It opens a chooser of two big rows, *Not now — remind me {date}*
(snooze) and *Got it — hide it for this month* (*this year*, *for today*, or *don't show this again*
for `Cadence::Once`), and each says **when** to pick it and **when** the nudge comes back. **Not:** the
pair, which cost a narrow row two controls and whose dated labels ("Later · Sep 29", "Dismiss · Sep 1")
still read as interchangeable, because neither said what it was for.

- **The copy is `GuidanceEvaluator::suppressionChoices()`**, so no surface does its own date math.
- **Only the snooze is dated**, because the two are different answers. A snooze is a delay the reader
  picks, back on its day if it still applies; *Got it* stands for the rule's cadence and is then only
  *checked fresh*, so it may never come back. **Not:** a date on both, which read as one choice with two
  dates and late in a month inverted ("Remind me on Sep 5" beside "Dismiss until Sep 1").
  `/guidance` says the same two things (`RuleOutcome::suppressionNote()`: "back on" for a snooze,
  "checked again from" for an answer).
- ***Got it* never says *done***, for the reason the guidance rule in `docs/enactment-rules.md` gives:
  nothing sends that answer, and the copy must not read as if it had.
- **A rule that re-arms says what brings it back** on the *Got it* row, and only on that row, since a
  snooze is never re-armed. The sentence is the rule's own `rearmsWhen()`, written from its
  `rearms()` and built from the same constants ("It comes back sooner as the promotion ends (30, 14
  and 7 days out)…"). **Not:** one generic "if the figures change enough to matter", which told the
  reader nothing they could watch for. `GuidanceRule::rearmsEarly()` reads re-arming off whether
  `rearms()` is overridden, so it cannot drift, and `GuidanceTest` refuses a re-arming rule whose
  `rearmsWhen()` is null (the generic line stays only as the evaluator's fallback).
- **One chooser per page** (`<x-guidance-dismiss-modal>`, in the layout beside the explain and help
  modals), its copy carried as data on each button (`<x-guidance-dismiss>`), because a page can hold a
  banner, a widget and a dozen `/guidance` rows whose dates differ. **Not:** a chooser per nudge, a dozen
  modals on `/guidance` for copy that differs only in dates.
- `guidance.js` fills it from Bootstrap's `relatedTarget` as it opens and sends the chosen answer for
  that button's `data-guidance-nudge` wrapper, through the same `answer()` that removes it optimistically
  or reloads.
- **Restore stays a direct button**: it takes an answer back, and there is nothing to choose.
- `GuidanceTest`, `EnactmentGuidanceTest` and `guidance.test.js` pin it.
