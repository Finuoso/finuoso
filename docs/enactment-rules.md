# Follow-ups (enactment) rules

What applying a debt plan or a retirement strategy leaves the user to do **out in the world**,
and the record that they have not done it yet.

Read this before touching `app/Enactment/`, `App\Services\EnactmentRecorder`,
`App\Models\EnactmentItem`, `PlanAction::enactment()`, `/follow-ups` or
`App\Guidance\Rules\EnactmentStaleRule`.

## The problem it exists for

Applying writes a proposal onto the stored records. A plan carrying a `rate_change` puts 4.9%
onto a card the issuer is still charging 22.9% on; a strategy sets a $650 monthly contribution
on an account payroll is still funding at $400. Every projection downstream — the debt-free
date, the health score, the required pot — then treats that as fact.

`DebtPlanUnappliedRule`'s own nudge body says *"Applying writes its payments onto your real
debts."* It writes them onto the **rows**. That gap existed from the day `DebtPlanApplier`
replaced "Make active", and this feature closes it.

## The doctrine rule

`resources/views/debts/index.blade.php` records a deliberate refusal:

> cutting spending is not something this app can commit on the user's behalf, and a control that
> only *recorded* the intention would be a plan to spend less rather than spending less.

That rejection is about **direction of information flow**, not about recording. Beside it,
**Fix this** writes `monthly_pool`, a number `DebtPayoffCalculator` then *consumes* — so a twin
button for the spending lever would make the forecast improve because a button was pressed.

A follow-up inverts every part of it:

- **It follows a write; it never stands in for one.** It is created *by* `apply()`, inside the
  same transaction, describing writes that have already landed.
- **Nothing computes from it.** No calculator, projector, capacity tier, health score, widget
  metric or funding band reads `enactment_items`.
- **It lowers the app's confidence rather than raising it.** An unticked row is the app's own
  record that it is holding an unverified claim. The rejected button was a confidence
  instrument; this is an honesty instrument.
- **There is precedent for inert "the world did something" data.** The ledger's `.cleared-toggle`
  (`PUT /transactions/{id}/status`) is exactly that. `debt_plans.applied_at` is the other — *a
  label, not a state*.

### The emission test

> A follow-up may only be emitted for a change the app has **already written onto a stored
> record**. It is a follow-up on a write, never a stand-in for one.

That excludes the spending-cut lever outright — nothing is written there, so nothing can be
followed up — which is why this feature leaves that decision undisturbed. It also excludes
anything the data could answer for itself: if the data can say *did this happen?*, the answer
belongs in the data, not on a checkbox.

### Two hard constraints

1. **No arithmetic may read tick state.** The moment a tick improves a forecast, this table has
   become the control that comment rejects.
2. **Copy never presents a tick as evidence** — "you marked this done", never "this is done".

## The source rule: actions, not diff rows

The debt half hangs off **`PlanAction::enactment()`**, not off `DebtPlanApplier::preview()`'s
diff rows. Three reasons, and the first is the one that matters:

- **An action knows the cause; a diff row does not.** A balance that fell by $4,000 is a transfer
  or a lump sum depending on which action moved it, and those are different errands with
  different counterparties. `kind => 'balance'` cannot tell them apart.
- **`apply()` writes the projector's own month-0 action walk and nothing else**
  (`derivedDebts(..., dropPaidOff: false)`), so the actions are already the complete source.
  Reading both would emit every errand twice.
- A new action kind ships with its instruction, and an action type this build cannot read
  contributes nothing rather than throwing — the degradation rule `PlanAction`'s docblock sets out.

`preview()` is still used, as a **test guard**: no follow-up may name a change the confirm modal
did not list.

`DebtPlanEnactment` walks the actions the way `DebtPlanProjector::narrate()` does — one running
clone, each handler asked *before* its own `apply()`. That is the action-narration rule, and
skipping it reproduces its exact failure: three $2,000 lump sums at one $2,000 card all reading
alike.

The retirement half has no action registry (the strategies rule is explicit there should not be
one), so `RetirementEnactment` reads the strategy and accounts directly. Its contribution split
is **passed in** by `RetirementStrategyApplier` rather than derived — asking the applier for it
would be a dependency cycle, and deriving it twice would be two answers to *what does each
account receive*, free to disagree with the one actually written.

## What emits nothing, and why

Half the design is refusal. Something that cannot honestly be ticked is worse than nothing.

| Source | Silent because |
|---|---|
| a `cleared` debt | a consequence of the payment above it; closing the card is a decision the confirm modal already hands back |
| `strategy`, `rollover`, `min_cascade_apr` | how the app *models* a payoff; no counterparty |
| `extra_payment` | folded into what the reader pays, not a second instruction |
| a changed retirement age | a plan, not an act — nothing to do today |
| milestones | *"a milestone dated 2040 has no effect to commit today"*; dated intentions at a different grain |
| an `Expected return` on a **Custom** profile | the reader restating what they believe they already hold |

**The close-out is the third source, and two of its three branches are silent.**
`EnactmentItem::SOURCE_CLOSEOUT` covers finishing a savings goal, marking a debt paid off, or both
at once (the close-out rules in `docs/savings-goal-rules.md` and `docs/debt-rules.md`). It writes
one `PayLumpSum` when a debt is named and the payment has **not** gone out yet, and nothing
otherwise. A close-out whose payment has already gone out is the ordinary case and has no errand
left. **A goal closing on its own emits nothing even when the money has not moved**, and there the
voice rules and the emission test agree: a goal spent on the thing it was saved for has *no
counterparty*, so `whoWith()` could say nothing honest — *"Spend $8,400 from New Car Fund"* names no
institution and no person — and `savings_goals.closed_at` is exactly the data that can say *did this
happen?*. The consequence reaches the UI rather than being hidden in the translator: the modal only
asks about timing when a debt is named. `source_id` is the **debt's** id for the same reason, which
is what keeps the recorder's superseding rule meaningful for this source.

**The spill is the mirror case and must stay included.** An over-large lump sum cascades onto the
other debts rather than evaporating, so the money the plan spent is larger than the targets typed.
Emitting only the named targets would hand back a list adding up to less than the projection
assumes has left the reader's account — the exact shortfall this feature exists to close.
`LumpSum::spillPlan()` exists so `spill()` and `enactment()` share one definition of where it lands.

## The voice rules

- **Never name a channel.** *"Get Chase Sapphire onto 4.9%"*, not *"call and request"* — the app
  knows no phone number, portal or branch. `EnactmentKind::whoWith()` names a **counterparty**,
  which is the most it can honestly say.
- **Never assert the offer is real.** The app cannot tell an offer already in hand from a rate
  typed hopefully. The `title` asks; the `detail` says what is riding on the answer.
- **The detail is the honesty clause**, not a restatement: what is *now untrue* until this is done.
  *"Finuoso is projecting this card at 4.9% from today. Until the issuer agrees, every figure that
  uses it is optimistic."*
- **Copy lives on the enum case and the action class, never in Blade** — the `FundingGap` /
  `TransferOfferVerdict` precedent.
- **Contribution wording forks on `retirement_accounts.category_id` and only on that**, the one
  signal the app holds. Unlinked adds *"If it comes out of your pay before tax, that is a change
  to make with payroll"* — `FundingGap::Unlinked`'s own reasoning, reused. It stays an "if",
  because the app cannot know.
- **A rebalance is one item for the whole strategy and is worded as a check.** The app sees a
  stated stocks/bonds/cash mix at most, never holdings, so per-account trade instructions would be
  invented precision — the refusal the account-number and payment-day rules both make. Where every
  account it touches states a mix, the item says what to move from and to (the allocation rule in
  `docs/retirement-rules.md`); otherwise it stays a check. The enactment is built **before** the
  applier writes, which is what lets the sentence quote the mix being left behind.

## The persistence rules

- **Morph-lite, and deliberately no foreign key.** `source_type`/`source_id` degrade quietly, the
  `insurance_line_items` shape. The absent FK carries meaning: **deleting a plan must not erase
  the record that you still owe someone a phone call.** Display reads `source_label` and never
  dereferences the id.
- **The sentence is frozen at write time.** An applied plan stays live and editable, so
  re-deriving later would silently rewrite a promise the reader agreed to on a date — the
  `user_nudges.context` reasoning, and `AccountLinkReleaser`'s freeze-on-release. The one thing
  *not* frozen is `whoWith()`, derived from `kind` so improving that sentence improves old rows too.
- **No amount column.** Every figure is already in `title`; a numeric column invites totalling or
  ranking these, which the doctrine forbids.
- **`completed_at`, not a boolean.** One column, one truth.
- **Re-applying deletes what is still open for that source and keeps what is done.** Applying an
  edited plan is ordinary; without this the reader gets two near-identical unticked promises with
  no way to tell which is live. Ticked rows record something they actually did, which no later
  edit undoes. Superseding is scoped to one `source_type`+`source_id` pair, or a retirement apply
  would wipe the debt errands.
- **Unticking must work.** A mis-tick is a lie in the other direction.

## The surface rule

One page, `/follow-ups`, holding every open item across both features, reached from the account
dropdown and summarized by a **"What to go do now"** card on the Plans and Strategies tabs.

- Not a post-apply flash: the list has to survive days.
- Not only a tab card: it is one list, and "change your payroll deduction" is not something anyone
  visits the Strategies tab to remember.
- Not folded into `/guidance`: the guidance page rule makes that strictly a view over the rule
  registry grouped by `RuleState`, and an item is a different grain.
- A page is also what print needs — the global `@media print` block strips the chrome off any
  page, whereas printing the Plans tab would bring every plan card with it.

**Named "Follow-ups", never "Next Actions"** — the account dropdown already labels `/guidance`
*"Next Steps"*, and two dropdown items a word apart would be a coin toss every time. The internal
namespace and table stay `Enactment` / `enactment_items`, the same internal/external split
guidance already runs.

The tab card is a **summary with no tick controls**: ticking lives in one place, so there is one
thing to keep in step and no chance of two surfaces disagreeing about what is done.

## The guidance rule, and why `done` stays unreachable

`EnactmentStaleRule` is one rule for both features — they already share a table and read as one
list — at **priority 60**, ahead of `debt-plan-unapplied`'s 65: an unapplied plan is an
opportunity missed, this is figures already resting on something untrue. It waits
`config('finuoso.enactment.stale_after_days')` (7) before speaking, because somebody who applied
a plan this morning is quite possibly on the phone about it.

**It offers snooze and dismiss but no `done`, and that is a finding rather than an omission.**
The `done` answer is fully built, routed and tested, and **nothing in the app has ever sent it**.
This looks like the place to finally reach it and is not:

- Making `done` also tick the items would have `PUT /guidance/{key}` mutate domain data, against
  the framework's foundation — the behavior is code, only the answer is data.
- Making it a nicer-worded dismiss is all it mechanically is today, since `GuidanceEvaluator`
  treats `STATE_DONE` and `STATE_DISMISSED` identically. `/guidance` would then print *"Marked
  done"* over a list of items demonstrably not done — the confident wrong answer this feature
  exists to remove.

When the last item is ticked, `dormantReason()` returns non-null and the rule goes quiet by
itself, which is precisely the condition `GuidanceRule`'s docblock says `done` is **not** for.
The per-item tick is the completion the framework wanted, at a grain the registry could not
express. `EnactmentGuidanceTest` pins the absence of the button so nobody "fixes" it.

**This paragraph used to nominate catalog §5.3 `goal-reached` as the rule that would genuinely
reach `done`, and the close-out feature has settled that the other way.** A finished savings goal
is now a stored fact (`savings_goals.closed_at`), so `goal-reached`'s condition stops being true
the moment the reader acts and `evaluate()` returns null — the ordinary path, not a special state.
`done` remains fully built, routed, tested and **sent by nothing**, and that is now a stronger
finding rather than a pending one: *the answer to "the condition stays true for ever" is usually a
missing verb in the domain, not a missing state in the registry.* Catalog §6.10
`self-insured-year-reached` is the remaining candidate and should be read in that light before it
is built — the question to ask is what act the reader is taking that nothing records, not whether
the registry needs another answer.

One consequence: dormancy outranks a stored answer, so an emptied list reports *Waiting* with its
`user_nudges` row untouched, and a dismissal made about last month's batch still stands when the
next apply wakes the rule. Correct here, but it reads like a bug if met without warning.

## The export rule

**Print, and copy as a Markdown checklist. Deliberately not iCalendar.**

The tick stays a real `<input type="checkbox">` in print, with a stated border in `app.scss`,
because ticking it with a pen is most of the point of taking the list off the screen.

ICS was chosen and then cut on sizing. `VTODO` is the semantically right component for an undated
errand, but **Google Calendar ignores VTODO entirely and Google Tasks cannot import ICS at all**,
so the largest share of readers would get a file that imports as *silent nothing* — the exact
failure mode this feature exists to remove. `VEVENT` would mean inventing a date for items that
have none, which nearly all of these are (`due_on` has one real source: a `LumpSum` whose target
carries a `pay_by_date`). Against that, an `IcsWriter` is ~350 lines of RFC 5545 conformance —
CRLF, 75-**octet** folding that must not split a multibyte character, escaping the commas
`Number::currency` puts in every title — serving nothing else in the app.

`- [ ]` Markdown pastes into Todoist, Apple Notes, Obsidian, Things, Notion, Linear or a text
file, costs no server code and no conformance tests, and behaves the same everywhere. It falls
back to a hidden-textarea selection when `navigator.clipboard` is absent, which is this app's own
plain-http dev mode until LAN HTTPS lands.

**CSV is also declined**, despite `CsvWriter::downloadRows()` making it nearly free: a six-row
checklist is not ticked in a spreadsheet, and every extra format is another surface to keep in step.

Two plain buttons rather than an Export modal — the report needed one because Export was a single
control in a crowded toolbar, and there is nothing to choose between here. Nothing chains, so this
does **not** count towards the confirm-handoff rule's third-instance trigger.

## The `@page` note

Fixing this feature's print output uncovered a latent bug worth remembering: `@page` takes no
selector and applies **document-wide**, so the bare one inside `app.scss`'s *"budget report's own
print rules"* block had put every page in the app into landscape. It is now `@page report` plus
`main.print-landscape { page: report }`, opted into through the report's `main-class` — the seam
the wide-grid rule already established for a page saying something about its own box.
Nothing pins that no other page opts in any more: `GridLayoutTest`, which did, was removed
2026-08-31 with the other markup-only tests.
