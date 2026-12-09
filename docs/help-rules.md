# Help and guided setup rules

What the app tells a user *about itself*: the help corpus and its chapters, and the
needs-analysis wizard. Shipped 2026-09-13; the `/import` front door that shipped with it was
retired 2026-09-23 and its layout became the help chapters.

Read this before adding a help topic, before writing copy that states something about a
third-party product, and before adding a second guided flow (whose mechanics are `docs/wizard-rules.md`).

## What it is, and what it is not

There are now three things in this app that say something to a reader, and keeping them apart
is the whole design:

| | Answers | Reads user data | Lives in |
|---|---|---|---|
| **Explain** (`/explain/{key}`) | *How was this number reached?* | Yes — that is all it does | `app/Explain/Explainers/*.php` |
| **Guidance** (`/guidance`) | *What should I do next?* | Yes | `app/Guidance/Rules/*.php` |
| **Help** (`/help/{key}`) | *What is this, and why?* | **No** | `resources/help/*.md` |

`docs/explain-rules.md`'s narration rule forbids an explainer from teaching — it narrates an
already-computed value object and never recalculates — and its "what does not get a link"
section refuses the affordance anywhere it would be cheapened. That is correct and is why help
had to be a second thing rather than a widening of the first.

The practical test when writing: **if the sentence would be false for a different user, it is
not a help topic.** "Your mortgage is $285,000" is explain. "A liability is a debt still owed
that the payout has to clear" is help.

## Content is Markdown, and that is the one real departure from ExplainRegistry

An explainer has to reach `RetirementProjector::outlook()`, so it must be code. A topic is
prose. Documentation for release means volume plus editing by somebody who is not writing PHP,
so the corpus is `resources/help/<key>.md` with frontmatter and the key is the filename.

`league/commonmark ^2.8.1` is already a Laravel dependency, so `Str::markdown()` needed no new
package. Rendering is `html_input: escape` and `allow_unsafe_links: false`. Every byte of the
corpus is in-repo, so that is belt and braces rather than a boundary — but the rendered body is
**the one string in this app assigned to `innerHTML`** (`resources/js/help.js`), and
`HelpRegistryTest::test_raw_html_in_a_body_is_escaped` is cheaper than re-deriving why that is
safe in a year.

Frontmatter is hand-parsed (`App\Help\HelpParser`). Five keys is not a YAML problem, and a real
parser would invite frontmatter to grow structure the registry then has to validate anyway. It
**throws rather than guesses**: an unknown key, a missing required one, an unknown category, or
half a CTA is an exception, and `HelpRegistryTest` runs the parser over the whole corpus so the
throw lands in CI rather than in front of a reader.

## Nothing is filtered, and that is deliberate

`ExplainRegistry` and `GuidanceRegistry` both carry an `available()` that drops
`requiresAccounts()` entries for a user with the ledger off. **`HelpRegistry` has no
`available()`.**

It shipped with one, for about an hour. `import-ledger-csv.md` declared `requires_accounts` and
was correctly withheld — and `HelpPageTest` immediately caught the consequence: every ungated
topic that *links to it in prose* now carried a dead link, because an inline Markdown link is
not something a registry filter can reach.

The fix was not to reword around it. Hiding was the wrong call in the first place:

- The filter exists so a **figure computed from a ledger the user cannot see** is not offered,
  and so a **route that 404s** is not linked. A help topic is neither.
- A topic about the transaction ledger is exactly what somebody reads **while deciding whether
  to turn it on**. Hiding it answers that question with silence.
- A page that silently shrinks looks complete, which is the failure mode — a reader would
  conclude the ledger importer does not exist rather than that they had turned it off. The
  right move for something unusable is to **say why and point at the switch**, never to vanish.

So `import-ledger-csv.md` states its prerequisite in prose and names the setting. If a topic
ever genuinely must be withheld, add the filter back **with the reason written down**; do not
reintroduce it speculatively.

`HelpController::related()` still drops unknown keys, which is worth keeping with nothing
filtered: `related` is hand-written frontmatter, and a renamed topic would otherwise leave a
dead link on every article naming it. `HelpRegistryTest` is the earlier line of defence, and it
checks **inline `/help/…` links in the prose too** — most cross-references live in the body
rather than in frontmatter, and those break silently.

## Never state a third party's file format from memory

`ROADMAP.md` already recorded this before any of it was built, and it is the rule most likely
to be broken by someone trying to be helpful: **a confidently wrong column mapping is worse than
no guess, because the preview looks plausible.** The first draft of that roadmap section stated
Monarch's layout from memory and got it wrong.

Every `import-from-*.md` topic is therefore written as *what to ask the other app to export* —
a CSV of transactions with a date, an amount, a description, and a category if it has one — and
then hands off to `guessMapping()` and `import_layouts`, which is the mechanism that actually
solves the problem. The source-app topics are grouped (`group: From another app`) and carry **no
layout data at all**.

Anything a topic asserts about a third-party export must be verified against a real file or
written as "look for" rather than "it is". Mint's topic goes further and says the product is
shut down, because a topic that reads as current advice about a dead product is its own kind of
wrong.

## The wizard seeds from the user's own data, and never invents a figure

`App\Services\InsuranceNeedsStarter`, in the `RetirementSpendEstimator` / `GoalTargetEstimator`
mould. Every row it offers with a figure carries a **source sentence naming where the figure
came from**, and `InsuranceNeedsStarterTest::test_no_row_carries_a_figure_without_saying_where_it_came_from`
is the invariant.

`App\Support\StarterLineItem::$amount` is nullable and that nullability *is* the rule. Costs at
death get no figure, because nothing in the app implies a funeral bill — they arrive named,
blank, unticked, with a prompt on how to find out. A national-average figure would read as a
fact about this household whatever caption sat under it, which is the same ground
`docs/retirement-rules.md`'s allocation rule stands on when it deleted the unsourced rate
tables.

A blank row costs nothing because `base_amount` is required, so it is simply not written
(`InsuranceNeedsWizardController::isWritable()`). An unanswered prompt is a legitimate outcome.

The household-expenses figure reuses **`RetirementSpendEstimator::groupSpend()`**, which is the
same waterfall — tracked, then budgeted, then the bare category groups at zero — rather than a
second implementation. It answers monthly and this question is annual; the ×12 is pinned by a
test, because a factor-of-twelve error there is invisible on screen.

## The wizard is outside the tab strip, and carries its state in hidden fields

**Not a fourth tab.** `docs/insurance-rules.md`'s tabs rule makes those three one surface with
one width, and a flow you run once does not belong beside three live analysis screens forever.
It is the Manage Scenarios arrangement: its own route, reached from the needs grid, opening with
the same `<x-page-header>` the tabs use so the surface still reads as one thing.

**State is posted hidden fields, with no session key and no draft table.** The step mechanics
(Back and Next as one action, the hidden `step` field and why Enter needs it, the carried fields,
clamping) are the shared wizard engine since 2026-11-29, and live in `docs/wizard-rules.md`. What
is this flow's own: `insurance/wizard/_carry` turns each row's enums and its `checked` flag into
scalars for `App\Wizards\Carry` and leaves out the kind on screen (`$skip`).

Steps are **derived from `InsuranceLineItemKind::cases()`** (`App\Insurance\NeedsWizard`), not
enumerated, so a sixth kind grows a sixth step with no other edit. Teaching copy is the enum's
own `description()` and `effect()`, never a second copy, which is what keeps the wizard, the
line-item modal and the help topics saying the same thing about a kind.

## The two writers share one set of rules

`App\Support\InsuranceLineItemInput::normalize()` was extracted from
`InsuranceLineItemController::validated()` when the wizard became a second writer. It holds the
post-validation rules that null or zero a field the kind or the link makes meaningless — every
one of which fails *silently* if the two writers drift.

It began as an **extraction, not a redesign**: it meant exactly what it meant inside the
controller, and that is why one rule was missing from it at first. **Growth on a liability** —
the app's one growthless kind, whose shape comes from being paid down rather than inflated — was
forced to `0` by the modal **in JavaScript alone**, so folding it in would have changed what the
modal's server half did. For a while the wizard zeroed it in its own row reader instead.

That gap was closed in 0.2.3 as a change of its own rather than inside the extraction: the rule now
lives in `normalize()` for both writers, and `InsuranceNeedsProjector` independently treats a
liability's growth as zero, so a row written by anything else (a seeder, a future import) still
projects flat. No writer keeps a local copy of any of these rules.

## Guidance rules gained `helpKey()`

One method on `GuidanceRule`, defaulting null, in the `Explainer::related()` shape: additive, no
migration, nothing in the evaluator to change. Surfaced on two of the three nudge surfaces — the
banner and the `/guidance` rows — and deliberately **not** on the dashboard at all: neither the
Next Steps widget nor the banner when it lands there (a user who removed the widget). The dashboard
is a summary, and "What is this?" belongs to the detail pages it links to.

It is read **off the rule, not the nudge**, for `dismissible()`'s reason: which feature a
scenario is *about* does not change between firings.

It sits **before** Later and Dismiss on every surface that carries it. "What is this?" is a question about the
suggestion and the other two are answers to it — a reader should be able to find out what is
being asked before being offered a way to make it go away.

About half the rules name a topic (a count kept here went stale twice, so there is none). **Null is a legitimate answer** and the
remaining rules keep it: the ones worth a link are the onboarding ones, where the reader is
least likely to know what is being asked, not a rule about a feature the user is demonstrably
already using. `HelpRegistryTest::test_every_guidance_help_key_resolves` checks every non-null
one, because a stale key would 404 from two surfaces and nothing in the PHP suite renders
those surfaces for every rule.

## Help is read in chapters, and `/import` became the first of them

`/help` is a shelf of chapter cards — one per `HelpCategory`, empty ones dropped — and each
chapter is its own page at `/help/chapter/{chapter}` (`HelpController::chapter()`, the enum
bound by value, so an unknown chapter 404s before the controller runs, and an empty one 404s
because `HelpRegistry::chapter()` answers null). The index used to list every topic on one
page, which read as a table of contents to scroll rather than somewhere to start.

The chapter layout is the one `/import` had, and that is where it came from. `/import`
("Bring data in") was retired 2026-09-23: every door on it already existed elsewhere — the
ledger importer on the ledger, the worksheet importer on the worksheet, `/backfill` behind the
other two — and three of its four "ways in" buttons led to the same page. What it had that the
help index lacked was the *shape*, so the shape moved and the page went:

- The topic whose key **is the chapter's slug** (`getting-started.md`, `bringing-data-in.md`)
  is the chapter's overview, drawn as the lead-in alert rather than as a row.
- Every other topic is a row: title, summary, its own CTA if it has one, and Read.
- Topics sharing a frontmatter **`group`** are siblings of one kind — the six source apps, the
  five line-item kinds — and render as a grid of names under the group's label, which is what
  the hub's "From another app" row was.
- **`order`** (a whole number; unset sorts after every topic that sets one, then by key) is
  reading order within a chapter. Alphabetical alone put *Adding the years before you arrived*
  at the head of Budgeting, ahead of the planner it assumes you have met.

What the hub did that nothing does now is report *per user* why a door was shut (Accounts off,
no account, no categories). That is deliberate: a chapter is prose and reads no user data, and
each importer states its own prerequisite in its topic and on its own page.

## Help pops out into its own window

Every help page — the index, a chapter, a topic — carries a pop-out button at the top right of
its header (`help/_popout-button.blade.php`), which opens the same page in a small minimal window
so a topic can sit beside the page it describes. Shipped 2026-10-15. Five things are deliberate.

**The window is the same page with `?popout=1`, drawn on `layouts/popout`.** The flag is a query
parameter read by `HelpController::popout()` rather than anything remembered, so the server leaves
the navbar out of the HTML instead of a script hiding it after paint. The layout keeps the
authenticated bundle, the user's color mode and density, and the idle-session warning (a window
left open for hours is exactly when the session runs out under it), and drops the navbar, guidance
banner, footer and the three global dialogs. The button is never drawn inside the window. A
pop-out offering to pop out would be a loop.

**The window stays a window.** `resources/js/help-popout.js` rewrites every same-origin `/help`
link inside it to carry `popout=1`. That is done in JS rather than a Blade helper because most
cross-references live in the rendered Markdown body, where no view helper reaches, and it rewrites
the `href` rather than intercepting the click, so a middle-click carries the flag too. Every
*other* link of ours, mostly a topic's call to action, navigates the **opener** and focuses it,
falling back to a new tab once the opener is closed. The window only ever holds help. That is why
`window.open` passes no `noopener`; `Cross-Origin-Opener-Policy: same-origin` permits the
reference between our own pages. The features string is `popup,width=…,height=…`: `popup` is the
HTML-spec request for a minimal window, and the dimensions ask for the same thing in older
engines. The window has a name (`finuoso-help`), so a second pop-out reuses it instead of
stacking windows, and the button is a real link aimed at that name, so it still works with
scripting off.

**The tab that launched it moves on,** so the same article is not left open twice.
`resolveReturn()` is the rule:

1. By default the tab goes back to **the last page in this tab that was not help**. Reached from
   a help link's "Open the full page", that is the page holding the link, which is the page the
   article is beside.
2. If the reader **browsed around help first** (the page popped out is not the first help page
   they opened in this tab), and the topic has a call to action, the tab goes there instead.
   Having browsed means the starting point was just wherever they were when they opened the Help
   menu, and the CTA says more about what they are reading.
3. With nothing remembered (a bookmark, refused storage), the tab goes to the landing page `/`.

The two facts behind this rule are kept in **`sessionStorage`**, not the server session:
`finuoso-return-to` and `finuoso-help-entry`, written on every page load in an ordinary tab and
never inside the window. The session is shared by every tab, and the question is about this one,
so two tabs on two pages must each come back to their own. A stored URL naming another origin is
ignored. If `window.open` is blocked, the tab stays where it is and a toast says so, because moving
it would leave the reader with no help open anywhere.

**Hidden below `md`.** A phone opens a "popup" as an ordinary tab, and this tab navigating away
behind it would read as a bug rather than a convenience.

**The window restores the lead.** It opens at 760px, below the `md` line where the page-header
rule drops the lead as a phone's dead weight. This is a narrow desktop window rather than a phone,
and the lead is the topic's summary, the line the help modal deliberately keeps. It also takes
`container-fluid`, since the stock container's 540px step would leave a fifth of the window as
margin.

## The menu's Help opens on the page you are on

The account menu's **Help** used to open the shelf of chapters wherever it was pressed, which
made every visit start one hop away from the article the reader wanted. It now opens on **the
topic about the page in front of them**: Help pressed on the budget planner lands on *The budget
planner*. Shipped 2026-10-15. Four things are deliberate.

**A topic claims its pages in frontmatter**: `pages: [budget.index, budget.manage]`, as route
names. That keeps adding a topic one file, and the claim sits beside the prose it points
at. `HelpRegistry::forPage()` answers the claimant. `HelpRegistryTest` refuses a name that is not
a route, a claim on a `help.*` route, and **a page claimed twice**. Two claimants would make the
answer depend on filename order, which nobody chose.

**It is not the call to action read backwards.** `cta_route` is where a topic *sends* the
reader, and `getting-started` sends them to the planner without being what the planner is about.
Deriving one from the other would have pointed the planner's Help at the wrong article.

**Resolved on the click, not while the navbar renders.** The link is `GET /help/for/{page}`
(`HelpController::forPage()`), carrying the current route name, which redirects to the topic or
to the index. The navbar renders on every page, and answering "which topic?" means the registry
parsing and rendering the whole corpus. A redirect does that work only when somebody actually
presses Help, and lands the reader on the topic's one URL. On a help page the link stays the plain
index, and an unclaimed or unknown name falls back to the index rather than 404ing.

**Unclaimed is a legitimate answer.** Settings, the follow-ups page, *Update your balances* and
the categories page have no topic about them yet, and they open the index, as before.
Claim a page when an article genuinely describes it. Do not stretch a neighbouring one over it.

The pop-out composes with this unchanged. The redirect's landing is the first help page of the
visit, so popping it straight out sends the tab back to the page Help was pressed on.

Opening Help straight into the pop-out from the menu was considered and **tabled**: whether
Help opens in a window or in the tab is a user preference, and the preference is its own piece of
work.

## A trail above the title leads back up

Once the menu's Help began landing readers in the middle of an article, the only way back up to
the chapter and the shelf was the line at the foot of the page. A chapter and a topic now carry
a small trail (`help/_trail.blade.php`), *Help › Bringing your data in*, under the header and
just above the content. Shipped 2026-10-15. Three things are deliberate.

**Ancestors only, every one a link.** The page itself is the title just above, so naming it in
the trail too would say it twice. The index has no trail, since nothing sits above it. The
foot-of-page links stay: they are where a reader is when they finish an article.

**Below the header, left-aligned, not above the title.** It first shipped centered over the
title through a slot on `<x-page-header>`. It moved to the content's left edge, which is where
the eye starts reading the article, and that left the page header component as it was. Every page
still opens at the same height (the page header rule), since nothing sits above the title.

**Inside the pop-out it needs nothing of its own.** Its links are ordinary `/help` links, so
`help-popout.js` already rewrites them to keep the window bare.

## A contents panel beside the page

A chapter or topic carries a **Contents** toggle at the top left of its header, the pop-out
button's mirror (`help/_contents-button.blade.php`). It opens the whole table of contents, every
chapter and every topic with the page being read marked, in a card **beside** the article
(`<x-help-shell>`). Shipped 2026-10-15. Five things are deliberate.

**It pushes, it does not cover.** Bootstrap's offcanvas was considered and rejected: it slides
over the page, and the point is reading the list and the article side by side. The panel takes a
16rem grid column inside the page's own width and the article narrows to make room. It is sticky
under the navbar, with its list scrolling under a fixed heading, and `help-contents.js` scrolls
**the list, never the window** to bring the current entry into view. `scrollIntoView()` would
also have moved the page away from the top of the article just opened.

**The toggle is a view preference, and needs no code of its own to save.** It is a `btn-check`
checkbox carrying the `view-prefs.js` contract (`help.show_contents`, target `#helpLayout`,
class `show-contents`). The class is server-rendered from the preference and the script carries a
change back: the view-preference rule. One key serves every help page, because the reader is
moving between topics and the panel has to stay open as they do, and it follows them between
browsers. The panel is drawn on every chapter and topic and only shown by the class.

**`lg` and up only.** Below 992px the button is hidden, and the CSS ignores the class, so a
preference saved on a laptop never squeezes a tablet. The 760px pop-out falls under the line
too, but a pop-out widened past it gets the toggle. Its links are ordinary help links, so
`help-popout.js` keeps them in the window.

**Not on the index.** The index is the contents already, which is why it also carries no trail.

**No slide animation.** Opening reflows the grid at once. Animating the column width would
re-wrap the article's text on every frame, and `display: none` cannot be transitioned without a
script to stage it. Revisit only if the instant version reads as abrupt.

## Legal pages share the renderer, not the corpus

`/privacy` and `/terms` are `LegalController` over `resources/legal/*.md`, rendered through
`App\Support\Markdown`, the renderer `app/Help/` uses. They sit **outside the `auth` group**,
because an invitee reads a privacy policy while deciding whether to accept, and the whole help
corpus is behind auth.

- Both carry `{{operator}}`, naming who runs the instance from `about.operator_name`; a blank one
  says so rather than leaving a gap, the `{{support}}` convention. The terms also carry `{{fees}}`
  and `{{governing_law}}`, whole sections rendered from `about.fees` and `about.governing_law` and
  absent while blank.
- Each document opens with an `updated:` front-matter date, which is what "Last updated" prints.
  **Change it with the wording.** Never use the file's mtime, which every build resets.
- `config('finuoso.about.links')` defaults to these pages, so the footer and About link real
  documents with no configuration.
- The guest layout's `guest-column` section exists for them: its column is a sign-in card
  everywhere else, and a policy rendered at 230px is unreadable.

## Adding a topic

1. Write `resources/help/<key>.md`. Frontmatter: `title`, `summary`, `category` (a
   `HelpCategory` case — the chapter it appears in), optional `order` and `group` (see the
   chapters section), optional `related`, optional `cta` + `cta_route` (+ `cta_params`),
   optional `pages` (route names of the app pages the topic is about, which is where the menu's
   Help lands from them — see above).
2. That is the whole of it — no registry line, no route, no controller change. The directory
   *is* the registry.
3. Run `HelpRegistryTest`. It checks the file parses, the category exists, every `related` key
   and every inline `/help/…` link resolves, every `cta_route` is a real route name, and every
   `pages` entry is a real route that no other topic claims.

Link to it from wherever it belongs with `<x-help-link key="…" />`. Whether the link appears is
the **caller's** business — the `<x-explain-link>` / `<x-toolbar-actions>` rule — so there is no
`when` prop to get wrong and no way to offer a link whose topic would 404.
