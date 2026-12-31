# Help and guided setup rules

What the app tells a user *about itself*: the help corpus and its chapters, the legal pages, and the
needs-analysis wizard. Read this before adding a help topic, before writing copy that states
something about a third-party product, and before adding a second guided flow (whose mechanics are
`docs/wizard-rules.md`).

## What help is, and what it is not

Three things in this app say something to a reader, and keeping them apart is the whole design:

| | Answers | Reads user data | Lives in |
|---|---|---|---|
| **Explain** (`/explain/{key}`) | *How was this number reached?* | Yes, that is all it does | `app/Explain/Explainers/*.php` |
| **Guidance** (`/guidance`) | *What should I do next?* | Yes | `app/Guidance/Rules/*.php` |
| **Help** (`/help/{key}`) | *What is this, and why?* | **No** | `resources/help/*.md` |

`docs/explain-rules.md`'s narration rule forbids an explainer from teaching (it narrates a computed
value object and never recalculates), which is why help is a second thing rather than a widening of
the first. The test when writing: **if the sentence would be false for a different user, it is not a
help topic.** "Your mortgage is $285,000" is explain; "a liability is a debt still owed that the
payout has to clear" is help.

## Content is Markdown, the one real departure from ExplainRegistry

An explainer must reach `RetirementProjector::outlook()`, so it is code; a topic is prose, written in
volume and edited by people who do not write PHP. So the corpus is `resources/help/<key>.md` with
frontmatter, and the key is the filename.

`Str::markdown()` (league/commonmark, already a Laravel dependency) renders with
`html_input: escape` and `allow_unsafe_links: false`. The corpus is in-repo, so that is belt and
braces, but the rendered body is **the one string in this app assigned to `innerHTML`**
(`resources/js/help.js`), and `HelpRegistryTest::test_raw_html_in_a_body_is_escaped` pins it.

Frontmatter is hand-parsed (`App\Help\HelpParser`): a handful of keys is not a YAML problem, and a
real parser invites structure the registry would then validate anyway. It **throws rather than
guesses** on an unknown key, a missing required one, an unknown category or half a CTA, and
`HelpRegistryTest` runs it over the whole corpus so the throw lands in CI.

## The no-filter rule

`ExplainRegistry` and `GuidanceRegistry` carry an `available()` that drops `requiresAccounts()`
entries for a user with the ledger off. **`HelpRegistry` has no `available()`**, and nothing in help
is filtered by module either (`docs/module-rules.md`).

- That filter exists so a **figure computed from a ledger the user cannot see** is not offered and a
  **route that 404s** is not linked. A help topic is neither.
- A topic about a feature is exactly what somebody reads **while deciding whether to turn it on**.
- A page that silently shrinks looks complete: a reader concludes the ledger importer does not exist
  rather than that it is off. For something unusable, **say why and point at the switch**.
- An inline Markdown link cannot be filtered, so withholding one topic leaves dead links in every
  topic that mentions it (`HelpPageTest` caught that the one hour a filter existed).

So `import-ledger-csv.md` states its prerequisite in prose and names the setting. If a topic ever must
be withheld, add the filter back **with the reason written down**.

`HelpController::related()` still drops unknown keys, since `related` is hand-written and a renamed
topic would leave a dead link on every article naming it. `HelpRegistryTest` is the earlier line, and
checks **inline `/help/…` links in the prose too**, where most cross-references live.

## The third-party rule (no invented layouts)

**Never state a third party's file format or screens from memory: a confidently wrong column mapping
is worse than no guess, because the preview looks plausible.** (A first draft of the ROADMAP section
stated Monarch's layout from memory and got it wrong.)

- Every `import-from-*.md` topic says *what to ask the other app to export* (a CSV of transactions
  with a date, an amount, a description, and a category if it has one) and hands off to
  `guessMapping()` and `import_layouts`, which actually solve the problem. These topics are grouped
  (`group: From another app`) and carry **no layout data at all**.
- Anything a topic asserts about another product's export or screens is verified against a real file
  or written as "look for" rather than "it is". The same holds for bank providers' and assistants'
  signed-in screens, which change without us.
- Mint's topic says the product is shut down: current-sounding advice about a dead product is its own
  kind of wrong.

## The seed-never-invent rule

Any flow that offers a starting figure offers **the user's own data, with a sentence naming where it
came from, or nothing**. The model is `App\Services\InsuranceNeedsStarter`, in the
`RetirementSpendEstimator` / `GoalTargetEstimator` mould, and
`InsuranceNeedsStarterTest::test_no_row_carries_a_figure_without_saying_where_it_came_from` is the
invariant.

- `App\Support\StarterLineItem::$amount` is nullable, and that nullability *is* the rule. Costs at
  death get no figure, because nothing in the app implies a funeral bill: they arrive named, blank,
  unticked, with a prompt on how to find out. **Not:** a national average, which reads as a fact about
  this household whatever the caption says (the ground `docs/retirement-rules.md`'s allocation rule
  stands on).
- A blank row is not written, since `base_amount` is required
  (`InsuranceNeedsWizardController::isWritable()`). An unanswered prompt is a legitimate outcome.
- **Debts are asked about by name when none are entered**: Mortgage and Other loan, blank and unticked,
  with optional rate and payment fields so the balance can fall. One debt in the advisor and they go,
  since the real ones are listed.
- Household expenses reuse **`RetirementSpendEstimator::groupSpend()`** (tracked, then budgeted, then
  the bare category groups at zero), not a second implementation. It answers monthly and this question
  is annual; the ×12 is pinned by a test, since a factor-of-twelve error is invisible on screen.
- **Tax marked as taken out of a paycheck is left out of living expenses**, and the prompt names it
  (the paycheck rule in `docs/budget-planner-rules.md`). Unmarked tax stays, whatever it is called.
- **Childcare the household already pays for is moved, not copied.** Categories whose name or group
  means childcare (`CategorySynonyms`), read from the same tier by
  `RetirementSpendEstimator::conceptSpend()`, are taken out of the living-expenses figure and seed the
  Childcare row, ticked, whose prompt asks for a last year. Left in both rows it would be counted
  twice; left only in living expenses it would run to the end of the scenario. The living-expenses
  prompt says so, and to add it back if the Childcare row is unticked. **Not:** reading the wizard's
  tick live — the steps are server-rendered, and the prompt carries the one dependency.
- **People the reader has said they do not have are left out** (`docs/situation-rules.md`): no partner, no
  surviving partner's income; no child under 18 and no childcare spending, no Childcare row. Never said
  keeps every row. With a child, the prompt gives the years the youngest turns 13 and 18 and leaves the
  last year to the reader.

## The needs-analysis wizard

- **Outside the tab strip.** `docs/insurance-rules.md`'s tabs rule makes those three one surface, and a
  flow run once does not belong beside three live analysis screens forever. It is the Manage Scenarios
  arrangement: its own route, reached from the needs grid, opening with the same `<x-page-header>`.
- **State is posted hidden fields**, with no session key and no draft table; the step mechanics are
  the shared engine (`docs/wizard-rules.md`). This flow's own part: `insurance/wizard/_carry` turns each
  row's enums and `checked` flag into scalars for `App\Wizards\Carry`, leaving out the kind on screen
  (`$skip`).
- **Every step can add a row** (`resources/js/needs-wizard.js`), cloned from a `<template>` holding the
  same `wizard/_row` partial the server draws, so the two cannot differ. A row left wholly blank is
  dropped rather than listed as unnamed.
- **Steps are derived from `InsuranceLineItemKind::cases()`** (`App\Insurance\NeedsWizard`), so a new
  kind grows a step with no other edit. Teaching copy is the enum's own `description()` and `effect()`,
  so the wizard, the line-item modal and the help topics say the same thing about a kind.

## The two-writers rule

`App\Support\InsuranceLineItemInput::normalize()` holds the post-validation rules that null or zero a
field the kind or the link makes meaningless, and **both writers** (`InsuranceLineItemController` and
the wizard) call it. Every one of those rules fails *silently* if two writers drift, so no writer keeps
a local copy. That includes **growth on a liability**, the one growthless kind (paid down, not
inflated), once zeroed only in the modal's JavaScript. `InsuranceNeedsProjector` independently treats
a liability's growth as zero, so a row from any other writer (a seeder, a future import) still
projects flat.

## Guidance rules have `helpKey()`

One method on `GuidanceRule`, defaulting null, in the `Explainer::related()` shape. It is read **off
the rule, not the nudge**, for `dismissible()`'s reason: what a scenario is *about* does not change
between firings.

- Shown on the banner and the `/guidance` rows, **not** on the dashboard (neither Next Steps nor the
  banner there): the dashboard is a summary, and "What is this?" belongs to the pages it links to.
- It sits **before** Dismiss: "What is this?" is a question about the suggestion, and Dismiss's two
  choices are answers to it.
- **Null is a legitimate answer.** The rules worth a link are the onboarding ones, where the reader is
  least likely to know what is asked, not rules about a feature the user is already using. (Do not
  keep a count of how many name one here; it went stale twice.)
  `HelpRegistryTest::test_every_guidance_help_key_resolves` checks every non-null key, since a stale
  one would 404 from two surfaces no test renders for every rule.

## Help is read in chapters

`/help` is a shelf of chapter cards, one per `HelpCategory` with empty ones dropped, and each chapter
is its own page at `/help/chapter/{chapter}` (`HelpController::chapter()`, the enum bound by value, so
an unknown chapter 404s before the controller runs and an empty one 404s because
`HelpRegistry::chapter()` answers null). The layout came from the retired `/import` hub, whose doors
all existed elsewhere; only its shape was worth keeping.

- The topic whose key **is the chapter's slug** (`getting-started.md`, `bringing-data-in.md`) is the
  chapter's overview, drawn as the lead-in alert.
- Every other topic is a row: title, summary, its own CTA if any, and Read.
- Topics sharing a frontmatter **`group`** (the six source apps, the five line-item kinds) render as a
  grid of names under the group's label.
- **`order`** (a whole number; unset sorts after every set one, then by key) is reading order within a
  chapter. Alphabetical put *Adding the years before you arrived* ahead of the planner it assumes.

A chapter reads no user data, so it does not say *per user* why a door is shut; each importer states
its own prerequisite in its topic and on its page.

## Help pops out into its own window

Every help page (index, chapter, topic) carries a pop-out button at the top right of its header
(`help/_popout-button.blade.php`), opening the same page in a small minimal window beside the page it
describes.

- **The window is the same page with `?popout=1`, drawn on `layouts/popout`.** The flag is a query
  parameter read by `HelpController::popout()`, so the server leaves the navbar out rather than a
  script hiding it after paint. The layout keeps the authenticated bundle, color mode, density and the
  idle-session warning (a window left open for hours is when the session expires), and drops the
  navbar, guidance banner, footer and the global dialogs. The button is never drawn inside the window.
- **The window stays a window.** `resources/js/help-popout.js` rewrites every same-origin `/help` link
  inside it to carry `popout=1`, in JS because most links live in the rendered Markdown, and on the
  `href` so a middle-click carries it too. Every *other* link (mostly a CTA) navigates the **opener**
  and focuses it, falling back to a new tab once the opener is closed. So `window.open` passes no
  `noopener` (`Cross-Origin-Opener-Policy: same-origin` permits the reference between our pages). The
  features string is `popup,width=…,height=…`. The window is named (`finuoso-help`), so a second pop-out
  reuses it, and the button is a real link aimed at that name, so it works without scripting.
- **The launching tab moves on**, so the article is not open twice. `resolveReturn()`:
  1. By default the tab returns to **the last page in this tab that was not help**: the page the
     article is beside.
  2. If the reader **browsed around help first** and the topic has a CTA, the tab goes there: having
     browsed, the starting point was just wherever they opened the menu.
  3. With nothing remembered (a bookmark, refused storage), the landing page `/`.

  Both facts are kept in **`sessionStorage`** (`finuoso-return-to`, `finuoso-help-entry`), written on
  every load in an ordinary tab and never in the window, because the server session is shared by every
  tab and the question is about this one. A stored URL naming another origin is ignored. If
  `window.open` is blocked, the tab stays put and a toast says so.
- **Hidden below `md`**: a phone opens a "popup" as an ordinary tab, and this tab navigating away
  behind it would read as a bug.
- **The window restores the lead.** It opens at 760px, below the `md` line where the page-header rule
  drops the lead, but it is a narrow desktop window, and the lead is the topic's summary. It takes
  `container-fluid`, since the stock container's 540px step would waste a fifth of the window.

## The menu's Help opens on the page you are on

The account menu's **Help** opens on **the topic about the page in front of the reader**: pressed on
the budget planner, it lands on *The budget planner*.

- **A topic claims its pages in frontmatter**: `pages: [budget.index, budget.manage]`, as route names,
  so adding a topic stays one file. `HelpRegistry::forPage()` answers the claimant. `HelpRegistryTest`
  refuses a name that is not a route, a claim on a `help.*` route, and **a page claimed twice**, which
  would make the answer depend on filename order.
- **It is not the CTA read backwards.** `cta_route` is where a topic *sends* the reader, and
  `getting-started` sends them to the planner without being about it.
- **Resolved on the click, not while the navbar renders.** The link is `GET /help/for/{page}`
  (`HelpController::forPage()`), carrying the current route name and redirecting to the topic or the
  index: answering "which topic?" parses the whole corpus, so it happens only when somebody presses
  Help, and the reader lands on the topic's one URL. On a help page the link is the plain index; an
  unclaimed or unknown name falls back to the index rather than 404ing.
- **Unclaimed is a legitimate answer.** Claim a page when an article genuinely describes it; do not
  stretch a neighbouring one over it.

The pop-out composes unchanged: the redirect's landing is the first help page of the visit, so popping
it out sends the tab back to the page Help was pressed on. Opening the menu's Help straight into the
pop-out was **tabled**: window or tab is a user preference, its own piece of work.

## A trail above the content leads back up

A chapter and a topic carry a small trail (`help/_trail.blade.php`), *Help › Bringing your data in*,
under the header at the content's left edge, where the eye starts reading.

- **Ancestors only, every one a link.** The page itself is the title just above. The index has no
  trail. The foot-of-page links stay: that is where a reader is when they finish.
- **Not above the title**, which would change the page header component and the height every page
  opens at (the page header rule).
- **Inside the pop-out it needs nothing of its own**: `help-popout.js` already rewrites its links.

## A contents panel beside the page

A chapter or topic carries a **Contents** toggle at the top left of its header, the pop-out button's
mirror (`help/_contents-button.blade.php`). It opens every chapter and topic, the current page marked,
in a card **beside** the article (`<x-help-shell>`).

- **It pushes, it does not cover.** **Not:** Bootstrap's offcanvas, which slides over the page when
  the point is reading the list and the article side by side. The panel takes a 16rem grid column and
  the article narrows. It is sticky under the navbar with its list scrolling under a fixed heading, and
  `help-contents.js` scrolls **the list, never the window** to bring the current entry into view
  (`scrollIntoView()` would move the page off the top of the article).
- **The toggle is a view preference with no code of its own to save**: a `btn-check` checkbox on the
  `view-prefs.js` contract (`help.show_contents`, target `#helpLayout`, class `show-contents`). One key
  serves every help page, since the panel must stay open as the reader moves between topics. The
  panel is drawn on every chapter and topic and only shown by the class.
- **`lg` and up only.** Below 992px the button is hidden and the CSS ignores the class, so a
  preference saved on a laptop never squeezes a tablet. A pop-out widened past the line gets the
  toggle.
- **Not on the index**, which is the contents already.
- **No slide animation**: animating the column width re-wraps the article on every frame, and
  `display: none` cannot transition without a script to stage it.

## The legal pages rule

`/privacy` and `/terms` are `LegalController` over `resources/legal/*.md`, rendered through
`App\Support\Markdown`, the renderer `app/Help/` uses. They share the renderer, not the corpus, and sit
**outside the `auth` group**, because an invitee reads a privacy policy while deciding whether to
accept.

- Both carry `{{operator}}`, naming who runs the instance from `about.operator_name`; a blank one says
  so rather than leaving a gap (the `{{support}}` convention). The terms also carry `{{fees}}` and
  `{{governing_law}}`, whole sections rendered from `about.fees` and `about.governing_law` and absent
  while blank.
- **They are the operator's agreement with their users, not Finuoso's.** The bundled text may say only
  what is true of the software on any server, or what the reader should ask the operator. A price, a
  backup schedule, a provider or an alert is one operator's promise, and it goes in their own `fees.md`
  or `hosting.md`, in the directory `FINUOSO_LEGAL_PATH` names. **Not:** another `about.fees` preset,
  which put one operator's commercial terms in everybody's copy and made changing them a release.
  `grandfathered` was one, removed in 0.6. Wording to start from goes in `docs/fees-examples.md`.
  `fees.md` wins over the one preset left, `free`; a page is dated by the newest of its parts; and a
  configured directory that is missing is refused, so a mount left out of a deploy cannot quietly drop
  a promise.
- Each opens with an `updated:` front-matter date, which is what "Last updated" prints. **Change it with
  the wording.** Never use the file's mtime, which every build resets.
- `config('finuoso.about.links')` defaults to these pages, so the footer and About link real documents
  with no configuration.
- The guest layout's `guest-column` section exists for them: its column is a sign-in card elsewhere,
  and a policy at 230px is unreadable.

## Adding a topic

1. Write `resources/help/<key>.md`. Frontmatter: `title`, `summary`, `category` (a `HelpCategory`
   case, the chapter it appears in), optional `order` and `group`, optional `related`, optional `cta`
   + `cta_route` (+ `cta_params`), optional `pages` (route names of the pages the topic is about).
2. That is all: no registry line, no route, no controller change. The directory *is* the registry.
3. Run `HelpRegistryTest`. It checks the file parses, the category exists, every `related` key and
   every inline `/help/…` link resolves, every `cta_route` is a real route, and every `pages` entry is
   a real route no other topic claims.

Link to it with `<x-help-link key="…" />`. Whether the link appears is the **caller's** business (the
`<x-explain-link>` / `<x-toolbar-actions>` rule), so there is no `when` prop to get wrong.
