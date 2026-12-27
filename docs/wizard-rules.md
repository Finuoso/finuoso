# Wizard rules

The shared engine behind the app's step-by-step guided flows: `app/Wizards/` (`WizardSequence`,
`WizardStep`, `Carry`) and `resources/views/wizards/` (`_progress`, `_next-step`, `_back`,
`_carry`). Use it for any new guided flow.

Five flows use it today:

| Flow | Steps come from | Content rules |
|---|---|---|
| Needs analysis setup (`InsuranceNeedsWizardController`, `App\Insurance\NeedsWizard`) | `InsuranceLineItemKind::cases()` | `docs/help-rules.md`, seed-never-invent and the two writers |
| Next-year budget (`BudgetPlanWizardController`, `App\BudgetPlanning\NextYearPlan`) | the cash-flow sections the user has lines in | the next-year wizard rule in `docs/budget-planner-rules.md` |
| First-run setup (`StarterSetupController`, `App\BudgetPlanning\StarterSetup`) | `StarterStep::cases()`, less Accounts while Accounts is off, and less Tools when no tool is left to offer | the first-run setup rule in `docs/budget-planner-rules.md` |
| Budget review walk-through (`BudgetWalkthroughController`, `App\BudgetPlanning\BudgetWalkthrough`) | `ReviewStop::cases()`, less Where to Focus for an unbudgeted year | the walk-through rule in `docs/budget-planner-rules.md` |
| Offer analyzer (`TransferAnalyzerController@step`, `App\DebtPlanning\OfferWizard`) | `OfferStep::cases()`, each screen's fields and labels by `OfferKind` | the transfer analyzer rule in `docs/debt-rules.md` |

`/backfill`'s estimate → review is **not** one of them, and is not a candidate. It is a
two-screen form with its own routes and a `formaction` Back, and no step index, progress bar or
step field. It shares only the posted-state idea below. Not: moving it onto the engine, which adds
a progress bar to a form that does not need one.

## A flow says what its steps are; the engine owns how they move

`WizardSequence::of()` takes the middle steps, each a `payload` (what the screen is about: a
kind, a cash-flow section) and a `label` (how the Next button names it: "Next: expenses"). The
intro and the review are implied. Index 0 is the intro, 1..n are the middle steps in the order
given, and n+1 is the review.

- **Steps are derived, never enumerated in a view.** A flow builds its sequence from the model's
  own shape: an enum's cases, or the sections a user actually has. A sixth line-item kind grows
  a sixth step with no edit anywhere else. A user with no transfer categories is never walked
  through an empty Transfers screen.
- **An instance, not statics**, because the budget wizard's steps depend on the user. The needs
  wizard's happen to be fixed, and it builds the same kind of object.
- **An out-of-range step clamps rather than 404s.** A reader who double-submits Back off the
  front of the flow lands on the intro, not on an error page.
- **Progress counts every screen**, the intro and review included (`number()`, `total()`),
  because that is what the reader clicks through. Counting only the middle steps would fill the
  bar one screen early.

## State is posted hidden fields, with no session key and no draft table

- **Back and Next are the same controller action.** The posted `step` is where to go, not where
  you were, so neither direction needs a branch. `WizardSequence::fromRequest()` reads it.
- **`wizards/_next-step` carries the default step, and a pressed button's own `name`/`value`
  overrides it.** PHP takes the last of a repeated key, and a submit button's value is appended
  after the field, which is how Back wins when it is pressed.
- **Enter presses the form's first submit button, so that button is a nameless, visually hidden
  one in `_next-step`.** Implicit submission clicks the *default button*, the first submit button
  in the form, not "no button at all". In a step screen that was Back, so Enter in a figure box
  went backwards. The hidden button has no name, so it submits only the hidden field: forward. It
  is `visually-hidden` rather than `display: none` (an unrendered default button is not reliably
  clicked), `tabindex="-1"` and `aria-hidden`, since it duplicates the visible Next. A feature test
  cannot see browser behaviour, so `BudgetPlanWizardTest` pins only the markup order. **Include
  `_next-step` before any other button in the form.** The intro draws no hidden button: it has no
  Back, so its visible Next is already the default. A screen whose visible button does not say
  `nextLabel()` passes its own words as `$nextLabel`, so the two agree.
- **`wizards/_back` is `formnovalidate`**, so going back is never blocked by something
  half-typed. It takes a `formaction` when the form's own action is the final write, as on both
  reviews.
- **The carried fields are everything *except* what the step on screen renders as real
  inputs.** A field posted twice would take the stale copy. `Carry::fields()` flattens a nested
  array of scalars into `name[a][b]` pairs and keeps keys, so `rows[7]` comes back as `rows[7]`.
  Turning enums and booleans into scalars is the flow's job, since only the flow knows which way
  round they go. A checkbox's state rides as an explicit 0/1, because an unticked checkbox posts
  nothing.
- **Intermediate steps are tolerant and only the final write is strict.** Rejecting a
  half-typed figure three screens before Finish is the worst moment to refuse it. Each flow reads
  posted state leniently (an unknown choice falls back, an unparseable figure reads as blank) and
  decides what is writable once, on the review's submit.
- **An abandoned wizard leaves nothing behind to clean up**, because nothing is written until
  the review's final button.
- **A flow that writes nothing is a GET form**, as the budget review walk-through is. Its state
  is only the step and what it is about (a month), so each screen is an address, and nothing
  above changes: `_next-step` still goes first and Back's own `step` still wins.

- **A flow whose answer is a computation may post its last screen straight to it.** The offer
  analyzer's review is the analysis itself, so its last screen's form action is `analyze` and its
  Back takes `formaction`, as the reviews' Finish does. The step action never draws the review: asked
  for it, it draws the last screen. That flow also refuses to draw anything past the balances screen
  while none is ticked, a clamp rather than a validation, since every later screen is about "these
  balances".

## Each flow lives outside the surface it writes to

A guided flow you run once does not belong beside the live screens forever. The needs wizard is
not a fourth insurance tab, and the budget wizard sits under Manage Budgets rather than in the
planner's year navigation, since the year it plans does not exist yet. Each opens with the same
`<x-page-header>` as the surface it belongs to, and leaving it (`_progress`'s link) costs nothing.

The offer analyzer is the exception, because it writes nothing to any surface: the walk-through
*is* its front door, and the single form stays beside it for changing an offer already analyzed.
