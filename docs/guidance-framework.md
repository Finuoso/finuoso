# Guidance framework rules

The load-bearing reasoning behind in-app nudges (`app/Guidance/`, `GuidanceEvaluator`,
`user_nudges`, the Next Steps widget, `<x-guidance-banner>` and `/guidance`). Read this before
adding a rule or touching the evaluator or its cache. Candidate rules not yet built are listed in
`ROADMAP.md` under "Guidance framework".

**Not every message is guidance.** A one-shot message tied to an *occasion* rather than a
condition (a welcome, a season, a release) is a sign-in prompt, `docs/prompt-rules.md`, and it
never appears on `/guidance`. That doc carries the test for telling the two apart.

- **Guidance rule**: in-app nudges — "set up categories", "you have no 2026 budget yet" — are a
  *registry of rules*, `app/Guidance/`, the third occupant of the idiom `app/Dashboard/WidgetRegistry`
  set and `App\Support\ViewPreference` followed: **adding a scenario is one class in `Rules/` plus one
  line in `GuidanceRegistry::TYPES`**, no migration and no new endpoint. A `GuidanceRule` answers
  `key`/`label`/`evaluate(User): ?Nudge` and overrides `dormantReason`/`priority`/`channels`/
  `cadence`/`requiresAccounts`/`dismissible`/`snoozeDays`; `Nudge` is a readonly value object, so a
  rule says *what to tell the user* and the two surfaces decide how to draw it.
  **`dormantReason(User): ?string` is the prerequisite gate**, and it splits a null that used to mean
  two opposite things: *you have handled this* and *we have not asked yet* were both a null out of
  `evaluate()`, and both drew as **All clear** — so "Plan next year's budget" read as done for the ten
  months it cannot fire, and a new account was told "Add past years" was fine before it had been
  asked. A non-null return is dormancy **and is the reason shown to the user**, so it is written as a
  lowercase `once …` clause the page renders as "Starts watching once three months are tracked."
  The evaluator calls it **before `evaluate()`**, never after, which makes it the cheap **pre-gate**
  the volume rule below requires: a projector-backed rule answers "does this user even have
  debts?" for one `exists()` instead of a full `simulate()`. Put the cheap query there and the
  expensive one in `evaluate()`; a gate meaning "not yet" belongs there either way. Dormancy also
  **outranks a stored answer** — a dismissed rule that later loses a prerequisite reports Waiting
  while its `user_nudges` row is left untouched, so the answer still stands when it wakes.
  `available()` filters
  `requiresAccounts()` while `keys()`/`get()`/`all()` stay complete — the accounts-off rule's
  unguarded-lookup trap, and `GuidanceController` resolves through the complete map deliberately.
  **The behavior is code; only the user's answer is data**, one `user_nudges` row per (user, key),
  shaped like `dashboard_widgets` rather than a JSON blob because a nudge carries timestamps, counts
  and a snooze date that a blob makes un-queryable. Rows are written when a nudge is *shown*, so a
  user accumulates none for guidance they never saw.
  `App\Services\GuidanceEvaluator` is the whole of the reading: one query for the answers, then the
  surviving rules in priority order, **memoized per user per request** and bound as a *singleton* in
  `AppServiceProvider` — the dashboard renders both surfaces on one page load and without the shared
  memo every rule would run twice. Two axes suppress a nudge and they are separate columns on
  purpose: `snoozed_until` is a user-chosen delay (expiring **on** its date, not after it), while
  `Cadence` is how long an *answer* stands and is evaluated live against the row's `updated_at`
  rather than baked into an expiry at dismiss time — so retuning a rule from Annually to Monthly
  moves every existing row with it. That makes one write load-bearing: showing a nudge whose cadence
  has rolled over **puts its row back to `open`**, because the same write moves `updated_at` forward,
  and left as `dismissed` the rule would silently re-suppress itself for another whole period —
  a bug visible only on the first day of one. Two surfaces, and the pair is the point: the Next Steps
  dashboard widget (in `WidgetRegistry::DEFAULTS`, so new accounts get it) lists every open nudge, and
  `<x-guidance-banner>` — the app's first reusable banner — carries the single highest-priority one.
  The banner is included **once** in `layouts/app.blade.php` above `@yield('content')` and is gated by
  a **view composer**, not by itself: the gate has to run *before* the evaluator or every
  authenticated page would evaluate every rule in the registry to decide, nearly always, to render
  nothing. Two gates: the user's chosen landing page alone (`UserSetting::landingRoute()`), which is
  why a first-time user with no dashboard layout still meets guidance, **and** stand down where the
  Next Steps widget already covers it (dashboard + a `next-steps` row). Neither can be dropped for
  the other — remove the widget, or land elsewhere, and the banner is the only surface. A third,
  narrower surface is a nudge **carried on the page it is about**: `GuidanceEvaluator::carried()`
  hands one rule's nudge to that page only while it is Showing, and not when the landing-page banner
  is already drawing it, and `<x-guidance-nudge>` draws it with the banner's own answer buttons so
  answering it there answers it everywhere. Three today: `high-apr-vs-savings` and
  `goal-balance-stale` on `/savings-goals`, `debt-balances-stale` in the debt advisor's header. It
  exists because the banner reaches only the landing page, and a reader who goes straight to the
  page a nudge is about would otherwise never meet it. The off
  switch is
  `guidance.enabled` in `ViewPreference::KEYS` — the one key there that is **not** scoped to a single
  view, and the one whose control is not on the page it acts on (Settings → General) — honoured once
  inside the evaluator so a new surface cannot forget to ask. A rule whose `channels()` also lists
  `Channel::Email` is in the weekly email digest for a reader who has stopped signing in, read from
  this same snapshot. See the digest section of `docs/prompt-rules.md`.
  Unbuilt candidates are in `ROADMAP.md`; read them before inventing one.
- **Deficit classes**: a rule recognizes one kind of deficit, and the kind decides how loudly and
  how often it may speak.

  | Class | Meaning | Severity | Cadence |
  |---|---|---|---|
  | A. Data | The app cannot advise; something is missing | Info | Once / Annually |
  | B. Plan | The plan itself does not add up | Warning | Monthly |
  | C. Execution | Reality has diverged from the plan | Warning | Monthly |
  | D. Structural | The plan adds up and still leaves the user exposed | Warning | Annually |
  | E. Opportunity | Nothing is wrong; money could work harder | Info | Monthly / Annually |
  | F. Hygiene | Stored figures have gone stale | Info | Annually |
- **Volume rule**: the cost of a rule is the reader's attention, not the class, and a Next Steps
  list of twelve cards teaches people to ignore it. Four consequences:
  - **Never two nudges about one record.** A new rule in a family is made **disjoint by
    construction** from its siblings (one requires a null column, the other a non-null one, or one
    steps aside by asking the other's own query), and the argument lives in its docblock. Per-family
    suppression, the mechanism that would replace those hand-kept arguments, is unbuilt (ROADMAP).
  - **The honesty test.** A rule that false-positives every time life genuinely changes, or that
    speaks when nobody is looking at the number, is declined. That is why a standing outlier rule
    over stored history was rejected.
  - **Cheap pre-gate, expensive `evaluate()`.** See `dormantReason()` above. Each projector-backed
    rule still runs its own projection; one projection shared per snapshot is unbuilt (ROADMAP).
  - **Thresholds live in `config/finuoso.php`**, unless an existing service already says what
    "over" means (`OverBudgetRule` asks `BudgetVarianceService`).
- **Guidance cache rule**: `GuidanceEvaluator` returns a `GuidanceSnapshot` — not a list of nudges —
  and caches it per user for `config('finuoso.guidance.cache_ttl')` (300s). Three layers now avoid
  the same work: the banner's composer never asks off the landing route, the container singleton
  memoizes within a request, and the cache spans requests. The third is the one that matters as the
  registry grows — a projector-backed rule costs the same whether it is the first or the fortieth.
  The snapshot is computed **in full**, evaluating even rules the user has snoozed or dismissed,
  which is what lets `/guidance` say a nudge dismissed in March is *still true* — the one thing the
  two nudge surfaces can never report. Four things are load-bearing. **`CACHE_VERSION` in the key
  must be bumped whenever the snapshot's stored shape changes**: the cache store is the database in
  every environment (there is no Redis), so a warm entry outlives the release that wrote it and
  `deploy.sh` flushes nothing — `GuidanceSnapshot::fromArray()` is only the backstop for forgetting,
  dropping unknown rule keys and falling back on a retired `Severity` rather than throwing on a page
  load. The payload is therefore **plain arrays and scalars, never objects**, because a serialized
  enum case removed by a deploy fails on the way *out*. The `guidance.enabled` check sits **ahead of
  the cache**, so a user with guidance off writes no entry and flipping it back needs no
  invalidation. And **there is no write-side invalidation, deliberately**: bumping a counter from
  `Concerns\BelongsToUser` would give exact freshness at the price of a write on every domain write,
  and the autosaving money grids fire one request per debounced cell — the wrong trade for reads on
  two pages. The exceptions are the **three** writes that certainly change the answer and are all
  rare: `GuidanceController` (the user answered a nudge), `UserSetting::booted()` (Accounts switched
  off changes *which rules exist*, and a stale nudge would point at a CTA that now 404s), and
  `BalanceReviewController::update()`. The third was added 2026-09-13 and meets the same bar rather
  than widening it: confirming a set of balances is the one domain write whose entire purpose is to
  answer a nudge, and it happens quarterly at most. Without it a reader follows
  `debt-balances-stale`'s own link, does the work, returns to the dashboard and is told for another
  five minutes that their balances are four months old — the one screen built to answer that nudge
  appearing not to. The fourth is `App\Guidance\FollowThrough` (the arrival rule below), which
  forgets only for a save posted from a modal a nudge opened, which is the same bar. A fifth
  exception should be viewed with suspicion; the test is not "does this
  change a rule's answer" (most writes do) but "is this write *for* the rule". One cost:
  `recordShown()` runs on a cold compute only, so `shown_count`/`last_shown_at` count evaluation
  windows rather than views — nothing reads either, and the cadence rollover is unaffected because
  the TTL is far shorter than the shortest cadence. Note the memo dies with the container in
  production but **not in tests**, where one application serves many requests; `GuidancePageTest`
  calls `forgetInstance()` between them, or a cache test passes without consulting the cache.
- **Re-arm rule** (added 2026-12-04): a cadence is a *clock*, and some answers should lapse on an
  *event* instead. `high-apr-vs-savings` is `Annually`, so $300 of surplus dismissed in February
  silenced $4,000 that appeared in June until January. `GuidanceRule::rearms(Nudge $now, array
  $answered)` lets a rule say a standing answer is spent, and `GuidanceEvaluator::speaks()` releases
  an answered row when **either** the cadence or `rearms()` says so. It needs no column. A dismissed
  row's `context` still holds the firing that was dismissed, because `recordShown()` only ever
  rewrites the rows of nudges it is about to *show*, and showing a re-armed nudge writes the new
  context, so the next dismissal is measured from what it says then. Three things are
  load-bearing. **Snoozes are never re-armed**: "Later" is a date the reader picked, and the
  snooze check runs before the answer check. **Compare meaningful change, never equality**: a
  different record, a different stage, a threshold crossed, a figure grown past a dollar floor
  *and* a share (the `GoalTargetEstimator::meaningful()` pair). Equality would make a dismissal undo
  itself whenever a balance moved by a cent. **A context written before a rule kept the field it
  compares must read as "no reason"** (the `isset` guard each implementation opens with), or every
  row on file re-arms the day the rule ships. Three rules use it: `high-apr-vs-savings`,
  `emergency-cushion` and `debt-goal-deadline` (the emergency-fund ladder rule in
  `docs/savings-goal-rules.md`).
- **Guidance page rule**: `/guidance` (`GuidancePageController`) is the deep dive — the registry
  grouped by `App\Guidance\RuleState`, in the enum's **declaration order, which is display order**:
  *Showing now*, then *Dismissed* (applies, but snoozed or dismissed — with the date it comes back,
  or a plain statement that it will not), then *Not available* (needs the ledger, which is off).
  **`Waiting` and `Quiet` ("All clear") are rejected from `$sections` before the section list is
  even built**, not merely collapsed — a prior version shipped both collapsed behind a count, and
  as the registry grew that meant a click to confirm a section named nothing the reader could act
  on, forty rows at a time. The snapshot still computes both (the cache rule above depends on
  evaluating every rule regardless of what the page shows), so `RuleState::Waiting`/`::Quiet` stay
  real outcomes; the controller is the only place that drops them. Note `Waiting` **kept its
  backing string while changing meaning** and the old sense is now `Dismissed`, which is safe only
  because `CACHE_VERSION` was bumped in the same commit — do not assume these values have been
  stable. Of what remains, only *Showing* renders open; *Dismissed* and *Not available* ship
  **collapsed behind the budget report's `.collapse-toggle`**, heading and count still visible,
  because *Dismissed* is the one that now grows without bound — every rule a user has ever waved
  away sits there forever. Which ones collapse is `RuleState::collapsedByDefault()`, so no Blade
  holds a copy of *that* mapping either; the enum owns its label, blurb and badge for the same
  reason — the `SavingsGoalStatus` rule. It is reached from the
  **account dropdown**, not the main nav, and from the Next Steps widget's footer: guidance reaches
  a casual user through the banner and the widget, and this is for someone who went looking. Its
  **Restore** control (`action: restore` on the existing endpoint) is deliberately *not* gated on
  `dismissible()` — that guard stops guidance being waved away, and this is the opposite move; it is
  what makes a `Cadence::Once` dismissal recoverable at all. **Refresh** is a plain form post,
  throttled per user through `RateLimiter::attempt` at `refresh_cooldown` seconds, with the button
  server-rendered `disabled` and the remaining seconds in `data-refresh-in` so the limit survives
  with JavaScript off. Rows carry `data-guidance-reload`, which opts `guidance.js` out of its
  optimistic removal: here an answer *moves* a row between sections rather than deleting it.
  The page is also what the Next Steps widget's `widget_limit` cap leans on — the overflow always
  has somewhere to go, which is why that widget's footer links here unconditionally.
- **Arrival rule** (added 2026-11-28): a nudge about **one record** lands the reader *in* the fix,
  not on the page that holds it. "Account for it" used to open `/debt-advisor/debts` and leave the
  reader to find the card, press Edit, then find "Account for ongoing charges". Now the CTA is
  built by `App\Guidance\Arrival::url()` as `?guidance=<key>&target=<id>&focus=<section>`, and the
  landing controller's `Arrival::fromRequest()` hands the view an `Arrival` or null. The view marks
  that row's **own** modal trigger `data-guidance-arrival`, and `resources/js/guidance-arrival.js`
  (run a task after every other DOM-ready initialiser) presses it. It moves the
  `<x-guidance-arrival>` note into the opened modal, opens the named section (`charges` presses
  `#chargeAdd` while it still shows) and pulses it, and takes the parameters off the address so a
  reload does not reopen. Five things are load-bearing.
  **The URL is a claim checked against the snapshot.** `fromRequest()` reads the cached nudge for
  that key, from any outcome that holds one, since the guidance page draws a snoozed rule's button
  too. The request's three parameters must equal the ones in **that nudge's own `ctaUrl`**, and its
  path must be this page. So the target is always an id the rule picked for this user, and a
  hand-edited URL naming another debt, somebody else's debt, another focus or another page renders
  an ordinary visit. Never a 404: the worst case of a bad arrival is no arrival. No text travels in
  the URL. The note's sentence is the nudge's title, read from the snapshot.
  **The page owns its focus whitelist**, passed to `fromRequest()` (debts: `charges`, `closeout`;
  savings: `finish`; scenarios: `insured`), and the JS looks each section up *inside the opened
  modal*, the page-module rule's reason.
  **It goes through the real trigger, never around it.** Each modal's `show.bs.modal` handler
  fills the form from `relatedTarget`'s `data-*`, so clicking the button is the only way to get a
  modal filled exactly as by hand. Opening the modal programmatically would have meant every page
  learning a second way in.
  **The note leaves with the modal.** It carries the two hidden fields below, and a reader who
  cancels and edits a different row must not have that save credited to the suggestion.
  **Its help link is not `<x-help-link>`**, which opens `#helpModal`, and Bootstrap cannot stack it
  over the open one. It is a plain link to the topic with `popout=1`, aimed at the pop-out window's
  name (`finuoso-help`). It is deliberately not the pop-out *button*, which moves the launching tab
  on and would discard the half-filled form.
  **Closing the loop** is `App\Guidance\FollowThrough::status()`, wrapped around the writer's own
  flash in the five saves an arrival leads to (debt update, debt close-out, goal finish, goal update, scenario
  update). It forgets the snapshot and **re-asks that one rule** before saying anything. The rule
  goes quiet: "That suggestion is taken care of." It names a different record: "Another is waiting
  in your suggestions: …". It still names this one (an edit that set no charges): nothing, because
  this claim is the one the class exists not to make falsely. That forget is the fourth write-side
  exception in the cache rule above, and it passes that rule's test: it runs only when the post
  carries `from_guidance`, so it is a write made *for* the rule.
  A nudge about **several** records (`debt-paid-off`, `goal-reached` when more than one qualifies)
  carries the key alone. Nothing opens, the note renders as a visible strip, and the rows its
  `context` ids name are highlighted. **Rejected, and why**: a tutorial modal per CTA, and a live
  step-by-step tour. Both put a step between the reader and the fix, both drift with every UI
  change across forty-odd rules, and the tour would have to track the toolbar collapse, the ledger
  ladder and scroll-locked modals. **Adopting it** is one `Arrival::url()` in the rule, the focus
  in the page's whitelist, an `@if` on that row's trigger (on its own lines, never mid-line) and,
  if the section is new, a `FOCUSES` entry. Seven rules use it: `debt-charges-unmodelled`,
  `debt-charges-drifted`, `debt-paid-off`, `goal-reached`, `insurance-no-insured`, and since
  2026-12-04 `emergency-cushion` (savings: `cushion`, the goal's edit modal) and
  `debt-goal-deadline` (savings: `finish`). A rule whose
  next step is a *page* rather than a modal (most of the retirement ones) has nothing to open, and
  stays a plain `route()`.
- **Next Steps widget carousel**: the dashboard tile pages its open nudges one at a time through a
  Bootstrap carousel with its own dot indicators (`resources/views/dashboard/widgets/next-steps.blade.php`),
  rather than stacking every nudge up to `widget_limit` — a stacked list made the card's height a
  function of how many suggestions happened to be open, on a grid whose whole point is a stable
  `h-100` card. `data-guidance-reload` is on every slide (not the optimistic-removal default the
  banner and the old stacked widget used): Bootstrap's carousel tracks its active slide by DOM
  reference, and this widget's own dismiss/snooze buttons can remove the very node that is on
  screen, leaving no `.active` item for the next indicator click to find — a full reload sidesteps
  that rather than re-synchronizing the carousel's internal state by hand. The dot styling is
  `.next-steps-carousel` in `app.scss`: Bootstrap's stock indicators are built for bars overlaid on
  a photo, invisible on a card body, so `position-static` plus a themed color is what makes them a
  plain paging control instead.
