# Giving

The giving tool (0.4.0) answers two questions a year at a time: how much to give, and how to
split it. It is an optional tool (`App\Modules\GivingModule`, `docs/module-rules.md`). It covers
`app/Giving/`, the four `giving_*` tables and `resources/views/giving/`.

## The shape

- **A cause is a lasting record; an allocation is one year's.** `giving_causes` names who or
  what the money goes to. `giving_allocations` (unique on cause + year) says what it gets that
  year. A cause given to every year is entered once, and its history reads down the years. Not:
  copying a whole plan into each year (the health comparison copy), which duplicates the cause
  every year and scatters its history.
- **A plan is the year's pool** (`giving_plans`, unique on user + year). It has three tabs:
  Overview, How much and Causes, declared once in `giving/partials/_header`.
- **The year is read from the budget's remembered year and never written to it.** Giving is
  planned against a budget year, but visiting `/giving` must not move the year the planner,
  worksheet and report open on (the remembered-year rule in `docs/budget-planner-rules.md`). So
  a bare `/giving` calls `YearParam::resolve(null)`, and an explicit year is only `clamp()`ed.
  The header switches years with plain links rather than `<x-year-nav>`, which carries Manage
  Budgets and the planner's own script.

## The pool-recipe rule

`pool_amount` is authoritative and every reader takes it. `pool_source`
(`App\Enums\GivingPoolSource`) and `pool_derivation` are the recipe stored **beside** it. This is
the savings-goal derived-target rule, for the same reason: a change to the budget must never
silently move what someone decided to give.

- The server works the figure out **on save** from the recipe (`GivingPoolAdvisor::resolve()`).
  A posted pool figure is ignored for any recipe the server can read; only a fixed amount is
  taken as typed.
- A recipe that cannot be read is **refused rather than guessed**: a share of a budget income
  that is empty, or "what my budget says" with no line or no amount.
- When the recipe would now give a different figure, the Overview says so
  (`GivingPoolAdvisor::drift()`) and offers *Update to $X*. It never updates by itself.
- **The income base is the user's choice** (`App\Enums\GivingIncomeBase`): the budget's Cash In
  for the year (take-home for most people), that less the lines marked as taken out of a paycheck
  (offered only when there are some), or a typed gross figure, stored in the derivation.
  Every reference point names the base it is a share of.

## The lines rule

A plan can come out of more than one budget line: donations and community giving budgeted apart
are still one year of giving. There is **one plan and one total**, split across lines, and each line stands
beside its own budget. `GivingPlanCalculator::lines()` is the one statement of the split and
answers with a `GivingLines`. Not:

- **several plans a year, one per line**, which gives each its own total, percentages and over-plan
  state, and a plan picker on every page;
- **a line on each cause and nothing on the plan**, which counts nothing until causes exist and
  leaves unallocated money belonging nowhere.

How the split works:

- **Every line is a `giving_plan_lines` row and none is the main one.** The How much tab and the
  Overview each draw them as one table, which for most people has one row. **Not:** one line on the
  plan and the others in a table, which was built first and made the reader keep track of which
  line was which. `giving_plans.category_id` is what held the one line before 0.6. Nothing reads or
  writes it, and it stays until 0.7.0 so that a rollback to 0.5 still works (`ROADMAP.md`).
- **One line at most takes the rest of the plan** (`GivingLineSource::Rest`), and a plan's first line
  starts that way, which is why a plan is on its lines in full by default. The form greys the
  choice out on the others and the save refuses a second. **Not:** several splitting what is left
  evenly, which leaves the reader working out where a figure came from.
- **A line's share** (`App\Enums\GivingLineSource`) is a percentage of the plan, a percentage of
  income, a fixed amount, what its own budget holds, or the rest. `amount` is authoritative with the recipe
  beside it, as the pool's is, so a budget change is offered on that line (*Update to $X*) and never
  applied. The exceptions are the rest and a share of the plan, which store no amount because they
  move with the plan. A share of income uses the plan's one income choice, so a fixed plan keeps `base` and
  `gross` in its derivation while a line needs them.
- **Lines may not come to more than the plan** (`ensureLinesFit()`), on a save and on a line's own
  update. This is the opposite of the over-plan rule on purpose: lines are how the plan is divided,
  while causes are what the reader hopes to give. A plan that later shrinks under its lines is not
  refused. The line taking the rest gets what is left, down to nothing, and the Overview says so.
- **Money on no line is fine to leave.** It appears only when no line takes the rest, and reads as "over and above what you budgeted", in plain text: no amber, no
  move offered. It still counts in the plan and in Budget Remaining.
- **A plan that is "what my budget says" is the sum of its lines' budgets**, so its lines state no
  shares, and refreshing the plan refreshes them together.
- **A cause picks its line per year**, on the allocation, and null is on no line. Read it through
  `GivingLines::lineFor()`. Causes may run past their line, in amber, like the plan.
- **The app picks a cause's line only when there is one to pick.** With a single line a new amount
  goes on it, and with several it starts on none, since either would be a guess. A removed line's
  causes go to the one line left, or to none. A plan's first line gathers up the causes that were
  waiting for it; after that, a cause on none stays there.
- **The Causes tab asks only when there is a choice** (`GivingLines::hasChoice()`): several lines, or
  one and money that is not on it.

## The percent-of-pool rule

A percentage allocation is a share of the **pool**, never of income. The pool is the decision
already made, and a percentage of it is what "split my giving" means. It follows that a
percentage row moves when the pool does and a dollar row stays put. The grid's footer says
this in one line. A dollar row carries a cadence (`GivingCadence`: one-time, monthly, yearly);
a percentage row does not, so its cadence select is disabled.

Switching a row between $ and % **keeps what it comes to over the year** ($500 of a $2,000 plan
becomes 25%, not 500%). The server does the conversion (`GivingAllocationController::converted()`)
so the grid never has to.

## The one-engine rule

`App\Giving\GivingPlanCalculator` is the only place the arithmetic lives. It is query-free and
returns a `GivingSummary`. `GivingYear::load()` is the one loader, used by every page, the
autosave endpoint and the fit-to-plan move. The autosave answers with the whole summary, and
`resources/js/giving.js` only writes those figures into the page (the health care tab's
arrangement). The one thing the browser computes is the How much step's **preview**, standing in
for a save that has not happened: `previewPool()` mirrors `GivingPoolAdvisor::remainingAfter()`,
and `previewLines()` mirrors `GivingPlanCalculator::lines()`.

## The over-plan rule

Allocating more than the plan is **allowed and shown, never blocked**. No validation compares
the total to the pool, and the calculator clamps nothing. Over the plan reads amber
(`text-warning-emphasis`, `bg-warning`), never red, in the savings goals' fill-and-split bar.
Two moves are offered and neither is taken for the reader:

- **Raise the plan to match**, behind a `data-confirm` that says the plan becomes a fixed amount.
- **Scale every cause to fit**: one factor, pool ÷ allocated, applied to every row's value. A
  percentage row's dollars are linear in its value just as a dollar row's are, so a single
  factor scales the total by exactly that. The confirm modal lists every row's new figure up
  front and says rounding can leave the total a few cents off.

The percentages-past-100% case gets its own line, because it is the mistake people actually make.

## The budget-write rule

The plan and its budget lines are **reconciled, not coupled**: the Overview shows them side by
side, and neither recomputes from the other. *Set as my budget* (`GivingBudgetController`) is the
one write the tool makes outside itself. It writes one line at a time, only on a confirmed press,
and only when that line is not itself read off its budget.

- An **itemized** line is refused, as `BudgetEntryController` refuses it, because its amount is
  the sum of its items. The Overview sends the reader to the planner instead.
- Only Cash Out and Transfer lines can be linked. Linking validates ownership and refuses an
  income line.
- *Budget Remaining after* counts what the plan's lines already hold as giving the budget has
  already planned for, so only the difference moves it.

## The neutral reference rule

The How much step shows three reference points as **facts set side by side**: what US
households give (`GivingBenchmarks::TYPICAL_SHARE_PCT`), what the user gave last year (tracked
giving on the plan's lines, and on last year's plan's lines, ÷ tracked Cash In), and a tithe. None is ranked, recommended or
highlighted. The tax note states the year's charitable-deduction rules
(`GivingBenchmarks::taxYear()`) and computes nothing for the user's own return, which would need
filing status, a marginal rate and the itemizing decision. Every figure is **bundled, dated and
cited**, as in `IrsHealthLimits`. Those provisions are permanent law, so a later year carries the
newest bundled year forward and says so. An earlier, unbundled year says nothing.

## Copying a year

*Start {year} from {year − 1}* copies the plan's recipe, **re-read for the new year** (so 5% of
next year's income, not last year's figure), its budget lines the same way, and every allocation
of a cause that is not archived, on the line it came out of. It is refused once the year holds a plan or any allocation, so it can never overwrite
work. A recipe that cannot be read for the new year keeps last year's figure.

## The cause order

The Causes tab's rows are dragged into order (the list order rule in `docs/frontend-rules.md`), and the
order is the **cause's**, one for every year, since a cause is a lasting record. The Overview and the MCP
figures read it through `GivingYear` and have no sorting of their own: two orders for one list would be a
second thing to set. A year's page leaves out archived causes it has nothing for, so a save puts those
after the rest instead of refusing the list. Cause, Over the year and Share also sort by their headings;
the columns of fields do not, and a saved amount updates its sort value without moving the row.

## Archiving

Archiving a cause takes it off the grid only for years where it has nothing. A year with an
amount still lists it, marked archived (`GivingCause::scopeShownIn()`), so archiving never hides
money. Deleting removes every year's amounts, and the confirm says so.

## Not built yet

Giving actually made per cause, pace, a year-end summary, a widget, guidance and an explainer are
in `ROADMAP.md`, "Optional tools".
