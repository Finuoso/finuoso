# Your situation

What is true of the person rather than of any one tool: a birth date, a household, how they work, how
they are taxed, when they mean to retire. It covers `App\Models\Situation`, `App\Situation\`,
`/situation`, the `<x-situation-ask>` component, and every tool that reads a fact from there. Read it
before asking a user for anything about themselves.

## The one-place rule

- **A fact more than one tool needs is asked once and kept once**, on `situations`, one row per user or
  none. Read it through `Situation::current()`, which answers an unsaved, all-null row for someone who
  has said nothing.
- **What only the retirement projection reads stays on `retirement_plans`** (retirement age, horizon,
  target, inflation, tax in retirement, drawdown mix). `/situation` shows both, and `SituationFact::onPlan()`
  says which row a fact lives on. **Not:** one table for everything. "There is a retirement plan" is how
  some twenty-five readers ask whether a projection can run, and a half-filled row would answer yes.
- **Retirement spending is not here.** It is worked out by the planner's worksheet and slider, which own it.
- **A tool may keep its own copy when it means a moment.** A health comparison's tax rates belong to its
  plan year, so it opens on the profile's and stores its own. `Situation::rememberIfBlank()` carries an
  answer the other way, and only ever fills a blank.

## The birth-date rule

`birth_date` is on both rows, because 0.4.x reads the plan's and must survive a rollback, and because a
reader may give it with no retirement plan. `Situation::birthDate()` is the one reader: **the plan's copy
wins while there is a plan**, since every projection uses that one. `SituationController` is the one
writer, and writes both.

## Null is "never said"

- **Never said is not no.** `has_partner` false and `child_birth_years` `[]` are answers. A tool that
  meets a null behaves exactly as it did before the profile existed, and no figure is ever computed from
  a guess at one.
- **Nothing is inferred, with one exception**: filing as married answers the partner question
  (`hasPartner()`), because it says so.
- **Children are years of birth.** No names and no dates, since no tool needs more.

## The ask-in-place rule

A tool that needs a fact asks for **that fact, on its own page**, and never sends the reader to the profile.

- **`<x-situation-ask>`** is one quiet line saying what the answer changes, *Tell us* (a modal holding
  only the facts still missing) and *Don't ask*. It renders nothing once every fact is answered or
  declined. Pass it the facts the page reads, and show it only while the answer would change something on
  that page: the employer question appears only beside an account with no match recorded.
- **A line, not an alert.** The app works without the answer. The exception is Retirement, which cannot
  draw anything without a birth date and an age, so it asks outright with a form on the page.
- ***Don't ask* is kept** (`situations.declined`), because this is personal and a question that returns on
  every visit is pressure. It lapses when the fact is answered, not when a card is saved with it blank.
- **It carries two forms and a modal**, so place it outside any form. Modals do not stack, so a question
  cannot be asked from inside one: ask on the page behind it. The modal goes to the `modals` stack.
- **One endpoint.** `PUT /situation` names the facts it carries in `facts[]` and touches nothing else, so
  the profile's cards, the planner's modal and every question share it. `ask=1` makes a blank an error.
  It goes back to the page it came from, and forgets the guidance snapshot (the guidance cache rule).

## Who reads what

| Fact | Changes |
|---|---|
| Birth date | the retirement projection; whether a new health comparison starts with the age-55 HSA catch-up ticked |
| Partner | whether the needs setup offers a surviving partner's income; who *Add your household* lists on a comparison; who the insured picker offers |
| Children | the same three, for childcare and children up to 26; the years on the childcare row; `life-insurance-dependents` |
| Employment | `no-employer-match` goes quiet with no employer; a new months-of-expenses goal opens with income tax left out for the self-employed |
| Income pattern | `emergency-fund-variable-income` |
| Filing status | which deduction limit Giving shows |
| Tax rates | what a new health comparison opens on, and an unanswered one's Settings |

## Adding a fact

Add it only with a reader: **a question nothing uses is not asked.** Then a nullable column, a case in
`SituationFact`, its field in `situation/_fields.blade.php`, its rule in `SituationController`, its section
in `SituationSection`, its place in `UserDataManifest`, and a row above. Housing is left out on purpose:
`assets` and the debt advisor already record a home and its loan.
