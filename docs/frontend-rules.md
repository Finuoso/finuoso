# Front-end mechanics

Load-bearing reasoning for the shared UI machinery under `resources/`. Read it before changing
anything in that tree.

Each of these records why a simpler-looking implementation was tried and failed. Do not "simplify"
one without reading its paragraph first.

- **Content-Security-Policy rule**: the policy is **enforced**, and `script-src` admits
  `'self'` and the request's nonce and nothing else. Three things follow, and each fails
  *silently* — a blocked script does not throw, it simply never runs, so the page looks
  merely broken rather than misconfigured.
  **Every hand-written `<script>` needs `@cspNonce`** (the Blade directive registered in
  `AppServiceProvider`, emitting the whole `nonce="…"` attribute). `@vite`'s own tags get it
  automatically.
  **No inline event-handler attribute, ever** — `onclick`, `onsubmit`, `onchange`, `onfocus`.
  An attribute cannot carry a nonce, so there is no version of one that works. A destructive
  form uses `data-confirm="…"` and the delegated listener in `resources/js/confirm-submit.js`;
  anything else wants a listener in a page module.
  **Alpine is the CSP build** (`@alpinejs/csp`), whose evaluator resolves a property or method
  *name* and nothing else. So `x-data` must name a component registered with `Alpine.data()`
  and **cannot be called with arguments** — server-rendered state arrives as data attributes
  the component reads off `$el` in `init()`, which is safe because Alpine defers directive
  handlers and flushes the root's before any child's, so no `x-model` has bound yet. And
  `x-show="!recovery"`, `x-text="a ? 'b' : 'c'"`, `x-on:click="x = null"` are all expressions:
  each one becomes a getter or a method on the component. `CspTest` scans the Blade *sources*
  for the first two — over sources rather than rendered pages, because the thirteen handlers
  this replaced all sat on delete buttons an empty account never draws. Nothing pins the
  Alpine half but a real browser, which is why `.claude/skills/verify` is the check after
  touching one of those four views. Two concessions stay and are not oversights:
  `'unsafe-inline'` in **style-src** (a nonce admits a `<style>` element, never a style
  attribute, and there are ~38 of those) and `data:` in **img-src** (Bootstrap draws its own
  select chevron that way). The policy itself is `App\Support\ContentSecurityPolicy`.
  **One page may widen it, and only one way**: a third-party widget the page genuinely hosts
  (a bank provider's connect widget, on the Accounts page; none today) is admitted by its controller through
  `App\Support\CspAllowances` — https origins on a fixed set of directives, refused if it is a
  keyword, spent by the one response it widens. It is never a reason to add a source to the
  app-wide policy; see the widget rule in `docs/bank-sync-rules.md`.

- **Category pickers**: every grouped category `<select>` (ledger filter, ledger transaction
  modal, both import-preview selects) renders `<x-category-options>`
  (`resources/views/components/category-options.blade.php`). A `<select>` can't nest optgroups, so
  the cash-flow section and the category group share one label — `Cash Out · Housing` — joined by
  `config('finuoso.category_option_separator')`. `import-preview.js` rebuilds the same labels when
  a category is created inline, so both sides must read that one config value. Its
  `importCategories` Alpine component serves both import previews and finds pickers by
  `select[data-cat-key]:not([data-distinct])` — a new picker needs that attribute to be updated
  when a category is created inline. The component draws **two orders**, chosen by the
  category-sort rule in `docs/architecture.md`: grouped as above, or **alphabetical**, where the
  optgroup is the cash-flow section alone and the options are sorted by name inside it — the
  sections never interleave, since a list mixing income and spending invites the wrong pick. A
  name used in two groups would then read as two identical options, so those and **only** those
  carry their group in parentheses (`Insurance (Auto)`); suffixing every option instead would
  widen a select the filter-width rule caps at 10rem, to fix a problem most names do not have.
  The browser half is `insertCategoryOption()` in `import-preview.js`, which reads the mode from
  the previews' `data-config` and repeats the duplicate check off each option's
  `data-name`/`data-group` — present in alphabetical mode only, so the grouped markup the
  ledger repeats once per row grows by nothing. `ledger-bulk.js` and `ledger-splits.js` copy
  `#txnCategory`'s `innerHTML`, so they follow the mode without knowing it exists.
- **Modal form rule**: a Bootstrap modal posting a Blade form carries `data-modal-form` on its
  `<form class="modal-content">`, and `resources/js/modal-form.js` (wired once from `app.js`) takes
  the submit over: it posts the form's own body with `Accept: application/json` and `X-Modal-Form: 1`,
  so a rejection comes back as a 422 (`shouldRenderJsonWhen` in `bootstrap/app.php` already honours
  that Accept header — **no controller knows about any of this**) and is painted onto the fields of
  the **still-open modal** instead of reloading the page and discarding everything typed. Five things
  are load-bearing. The `submit` listener is **delegated from `document`**, never bound per form, so a
  page's own form-level handler — the needs page packs `#itemLink` into two hidden fields in one —
  has already run when `FormData` is read. Nothing is prevented ahead of the **browser's own
  constraint validation**: a `submit` event only fires once the form is valid, which is why no rule
  is reimplemented in JS and why pushing one into the markup (the insured picker's `required`) stops
  the round trip outright — the server rule stays the backstop, never the only check. Success is
  still a **redirect, not a payload**: `App\Http\Middleware\RedirectAsJson` hands the target back as
  `{redirect: url}` for a request carrying that header, which keeps controllers on one shape
  (`redirect()->back()`/`->route()` `->with('status', …)`) and leaves the flash **unspent** — a
  followed 302 burns it on a page nobody sees, and `redirect: 'manual'` cannot read the target at
  all, which the forms redirecting somewhere other than back need (a new scenario goes to its own
  URL, a line item to the needs tab). It is *appended* to the `web` group so it rewrites the response
  inside `StartSession`. The client navigates with `assign()` for a different page, and for the **same
  document** calls `replace(target)` **then** `reload()` — in that order, and both are needed when the
  target carries a fragment: a fragment change never loads, while `reload()` restores whatever scroll
  position the page was at and **ignores the fragment**, so reloading first drops the user at the top.
  With **no** fragment — which is every form since the insurance anchors were retired — it is a bare
  `reload()`, and restoring the scroll position is exactly what you want: a save from deep in the
  needs grid comes back where you were. Keep the fragment branch anyway; the ordering is subtle and
  costs nothing. Injected messages carry `.invalid-feedback.d-block`,
  because Bootstrap only reveals that class as a *sibling* of `.is-invalid` and every money field
  sits inside an `.input-group`; an error whose field is unmatched or currently collapsed goes to a
  summary alert atop the `.modal-body` rather than nowhere. The pages' top-of-page
  error alerts stay, as `<x-flash-errors>` (dismissible, with an X; `FlashErrorsTest` fails on a
  hand-written copy) — they still serve the ordinary non-modal posts on those pages,
  and never made the modals work without JS, which they never did (`#policyForm` has no `action` in
  markup, and every edit action is set from `data-*`). `ModalFormTest` carries the roster of pages
  whose modals must keep the attribute; the AJAX modals listed under the next rule are **not**
  candidates, since their success paths patch the DOM rather than navigate. They do share the
  *error* half: `apiFetch` throws an `ApiError` carrying `status`/`errors`/`message`
  (`resources/js/api.js`), and those modals call `applyFormErrors()`/`clearFormErrors()` through
  `window` — the page scripts are inline `<script type="module">` blocks Vite never sees and so
  cannot import them. A rejection therefore lands on the field that caused it wherever a modal
  posts. Two consequences: an `apiFetch` caller may now print `err.message` directly, and a form
  opting into `applyFormErrors` must clear its own marks when it reopens, since `modal-form.js`'s
  `show.bs.modal` listener only does that for forms carrying `data-modal-form`. Only a **4xx**
  body is allowed to speak — a 500 renders HTML and its message is a stack trace. Error copy
  states the failure and stops (*"This name already exists."*); no "try again", which a red box
  already says.
- **Explain-modal rule**: the "show my math" dialog (`#explainModal`, rendered once by
  `layouts/app.blade.php` as `<x-explain-modal>`, filled by `resources/js/explain.js`) is
  **one dialog per page, not one per figure**, and its body is fetched when it opens. The
  server half and the whole design — the narration rule, the three kinds, folding — is
  `docs/explain-rules.md`; what follows is only the browser's share. Six things.
  It is **not** a `data-modal-form`: that attribute is for a POST whose redirect comes back
  as JSON so the dialog survives a rejection, and this posts nothing at all. It is the
  fourth exemption, alongside the ledger's filter and export modals and the budget report's
  Export — and the first that is neither a download nor a GET form, so do not look for
  either reason here. **Fetched on open rather than rendered into the page**, which is not
  about page weight: the retirement Overview's two sliders recompose their figures live, and
  a modal is *modal* — the handles sit behind the backdrop and cannot move while it is up,
  so that instant is the one at which a fetched answer is exactly what the reader is looking
  at. Anything else means a second copy of the compose loop `RetirementAxis` and
  `retirement-chart.js` already pay a pinned test to keep in agreement.
  **Live handle positions are read off the page at open, never from the link's own data
  attributes** — a value rendered into `data-explain-params` is the one the page *loaded*
  with, so an explanation opened after a drag would describe a course nobody is looking at.
  `data-explain-live="retirement"` opts a link into that, and the names collected are the
  ones `RetirementController@simulation` validates, read from the very hidden inputs that
  endpoint posts (`[data-curve-contribution]`, `[data-curve-spend]`). **Every node is built
  with `textContent`**: an insurance line item's name is user input and reaches this module
  through the receipt, which is why nothing here assembles markup from a string.
  **A failure toasts rather than opening an empty dialog** — a reader who pressed *how is
  this worked out?* and got a blank box cannot tell whether the app broke or the answer is
  genuinely nothing. And the **formula is always rendered**, with no switch gating it: the
  footer used to carry a `ViewPreference` control (`explain.show_formulas`) that hid it by
  default, and that is gone — an explainer only carries a formula where the formula says
  something its rows do not, so the toggle defaulted to hiding the one part of the dialog
  that answers the question the link was pressed to ask. Do not reintroduce it as a CSS
  class on the dialog; the reasoning is in docs/explain-rules.md under "The arithmetic is
  always shown", and it is a rule about what to *offer*, not about how to wire it.
  `initExplain()` returns a `destroy()` because both listeners are delegated from `document`,
  which outlives a jsdom test's DOM; `app.js` calls it once and never disposes.
  `resources/js/explain.test.js` pins the parameter collection, the failure path, the
  escaping and the cache.
- **Page-module rule**: `app.js` publishes its `window.*` helpers **before** it calls any
  page-specific initialiser, and every initialiser owns ids that cannot collide with another
  page's. Both halves come from one failure. `debt-advisor.js` is wired from `app.js` on *every*
  page, and `initPlanModal()` guarded on `#planModal` — an id the insurance Coverage Plans page
  also uses. On that page it found the wrong modal, threw on the first control that modal does not
  have, and because a throw during module evaluation **abandons the rest of the module**, every
  `window.*` export below the call — `apiFetch`, `applyFormErrors`, `showToast`,
  `releaseModalScrollLock` — was never assigned. The visible symptom was two features away from
  the cause: inline page scripts on an unrelated page failing with *"window.showToast is not a
  function"*. So the debt modal's ids are prefixed (`#debtPlanModal`, `#debtPlanForm`, …), and the
  assignments moved above the init block. A guard on the *right* element is still the first line of
  defense; the ordering only means the next one to get it wrong breaks one page instead of all of
  them. `ModalFormTest` carries the id roster, so a rename has to be made there too.
- **Guest bundle rule**: `layouts/guest.blade.php` loads `resources/js/guest.js`, never
  `app.js`. A security scan of `/login` listed 25 `window` globals — `renderInsuranceChart`,
  `recomputeTrackingTotals`, `initRetirementChart` — because the sign-in page was shipping the
  entire application to anyone. The globals were never the leak (their source is a public static
  file either way, and no bundle carries a secret); the finding was that a signed-out visitor got
  every feature's client code. Deleting the `window.*` lines would have broken the inline blocks
  that need them and hidden nothing, so the fix is a second Vite entry holding only what a guest
  page uses: Bootstrap, Alpine plus the 2FA challenge component, `passkeys.supported/login`, the
  theme listener, the session-expiry warning and the scroll lock. Rollup splits the shared modules
  into common chunks, so the browser cache still carries across sign-in. A guest page that needs
  more imports it into `guest.js`; it does not switch back. The prod nginx
  (`docker/nginx/internal.conf`) also 404s `/build/manifest.json`, which would otherwise name the
  app bundle's hashed URL — obscurity, stated as such. `GuestBundleTest` pins the layout.
- **Modal scroll-lock rule**: `resources/js/modal-scroll-lock.js` pins the page behind an open
  modal by taking `<body>` out of flow (`position: fixed`, offset by `-scrollY`), because
  Bootstrap's own `overflow: hidden` is ignored on mobile Safari. It is not cosmetic there: while
  the document slides under a `position: fixed` dialog, Safari hit-tests the dialog against a
  stale position, so taps land inches from the controls they are drawn on, and every field focused
  knocks it out of alignment again by scrolling the layout viewport to clear the keyboard.
  Delegated from `document` like the rule above, on `show`/`hidden` rather than `shown`/`hide`, so
  a **confirm handoff never drops the lock** — the second modal's `show` is dispatched from inside
  the first's `hidden` handler and so reaches this listener before the first's `hidden` arrives,
  which is why the state is a *set* of open modals rather than a boolean. Three things are
  load-bearing. The restore is `scrollTo({ behavior: 'instant' })`, never a bare `scrollTo` —
  Bootstrap's reboot sets `scroll-behavior: smooth` on the root, so the page would *animate* back
  from the top every time a modal closed. A locked page reports `window.scrollY` as 0 and that
  zero is what the browser files away to restore, so **anything navigating while a modal is open
  releases first** (`navigate()` in `modal-form.js` does; `window.releaseModalScrollLock` is there
  for the inline scripts, and a `pagehide` handler is the best-effort backstop) — otherwise the
  reload that `modal-form.js` deliberately prefers over a fragment comes back at the top of the
  page, losing the position it reloads in order to keep. And it is applied on **every** device
  rather than behind a touch query: with the scrollbar already gone and compensated for, a desktop
  browser measures identically either way, and one path that can be driven in any browser beats
  two that agree only in theory. `.modal`'s `overscroll-behavior: contain` is the CSS half — a
  scroll that runs out of dialog must not chain to a page that cannot move.
- **Note popover rule**: a note is written once and read many times, so clicking a note icon that
  **has** a note opens a dismissible popover showing it, carrying an **Edit** button that goes on
  to wherever that icon already went. `resources/js/note-popover.js` (wired once from `app.js`)
  serves all seven sites — the ledger's Memo icon (`.note-btn` in `ledger/index.blade.php`, whose
  Edit hand-off re-fires its own click into the transaction's own autosaving `#memoModal`, the
  planner's `#noteModal` pattern re-targeted at `PUT /transactions/{id}/memo`) is the newest;
  `<x-note-badge>` renders the icon on cards and table rows, replacing four
  copies of a bare `<span class="text-info" title>` — which was hover-only, i.e. **unreadable on a
  phone**, and truncated by the browser on notes that run to 2000 characters. The contract is three
  attributes resolved at click time, so a repainted row needs no re-wiring: `data-note-popover`
  opts a `<button>` in, the text is `data-note` on the trigger *or on the nearest ancestor
  carrying it* (which is how the planner's row serves its own button), and `data-note-edit` is a
  selector for the element the Edit button clicks — **absent means "click me again"**, with a
  one-shot pass-through flag, so the planner's and the needs cell's own handlers open their editors
  and **no page's click handler was modified**. Six things are load-bearing. **Empty text falls
  straight through**, which is what lets a trigger carry the opt-in attribute unconditionally while
  "Add a note" stays one click — the icon's two duties are split by data, not by markup. The
  trigger listener is on `document` in the **capture** phase, the one deliberate inversion of the
  bubble convention `modal-form.js` and `modal-scroll-lock.js` follow: both pages owning a note
  button delegate from something much closer to it (`#categoryTable`, `.insurance-grid tbody`), so
  on the way up they have already fired and opened their modal, and only capturing can still claim
  the click. `trigger: 'manual'`, **not** Bootstrap's documented `.popover-dismiss`
  `trigger: 'focus'` — a focus-triggered popover cannot hold a button, since pressing Edit blurs
  the trigger and `focusout` removes the popover before the click lands; dismissal is therefore
  ours (outside click, Escape, `show.bs.modal`, `pagehide`). `container: 'body'`, because every
  grid trigger sits inside a `.table-responsive` that would clip it, and body containment also
  leaves it un-scaled inside a `<x-grid-zoom>`-zoomed grid. `content` is a **function returning a
  fresh element**, evaluated per show, so the planner's autosave repaint needs no `setContent()`
  bookkeeping, and the note is written with `textContent`, which is what makes `sanitize: false`
  safe. And **a note never sits in a trigger's `title`** — Bootstrap moves `title` into the
  popover's *header*, so it would appear twice; triggers are named by `aria-label`, and the module
  strips any stray `title` before constructing. Two markup consequences: the needs grid's line-item
  badge had to move **out** of `.item-name-btn` (a nested `<button>` is invalid and the item
  modal's toggle would swallow its click) into an `.item-name-cell` flex span — flexed on a span
  rather than on the cell, which must stay a table-cell for the frozen column to line up; and the
  plans/policy/scenario Edit buttons carry `id`s purely so a popover can name them.
  Deliberately excluded: the planner's `.note-preview` in `.detail-col`, and the ledger's
  `.memo-preview` at `≥xl` (see the ledger columns rule), both of which already show the note, so a
  popover revealing the same text would only add a step — clicking either goes straight to its
  editor.
- **Ledger popover rule**: the tracking grid's `.cell-ledger-btn` (`resources/js/ledger-cell-popover.js`,
  wired once from `app.js`) lists the transactions behind a cell's ledger figure, each linking to
  its row in its own account's ledger (`?highlight=` + `#txn-`). It follows the note popover rule
  in everything that rule makes load-bearing — manual trigger, `container: 'body'`, `textContent`
  only, one open at a time, the same four dismissals, `aria-label` and never `title` — with three
  differences, each for a reason. It listens in the **bubble** phase, since no page handler sits
  closer to this button. Its content arrives **later**, so `content` returns a holder element that
  shows "Loading…" and the list is filled **into that node in place** (then `update()` re-places the
  tip), and the answer is dropped if the reader has closed or moved on by then. **Never
  `setContent()` on a shown manual popover**: it re-runs `show()`, whose completion callback finds
  `_isHovered === false` and calls `_leave()`, which hides a popover with no active trigger — the
  first build did, and the popover faded out half a second after opening, in a real browser only
  (the vitest fake now reproduces it). The list
  is **cached per page** (failures are not), since the ledger cannot change under the worksheet; the
  header — what the ledger totals, what the reader tracked if different, and the cell's budget hint
  from `data-budget-hint` — is rebuilt at every open from the cell's input, which *can* (an autosave
  rewrites the hint, since an edit moves the running YTD figure). That hint is why a cell with this
  button carries no `title`: the popover is where it reads, on a phone too, and a hover tooltip
  over an open popover only repeats it. A cell without the button keeps the `title`. And because the note popover claims its click in the
  capture phase and stops it, "one open at a time" across the two kinds is kept by closing on any
  other popover's `show.bs.popover`, which still reaches the document.
- **Account-number rule**: the app offers **no field for an account number anywhere**, and that is a
  policy rather than an omission — bank sync brokers the connection through a third party and
  still stores none (`docs/bank-sync-rules.md`, the Teller note). `resources/js/account-number-hint.js` is the guardrail for the
  free-text fields a user could type one into anyway (a name, an institution, a payee, a memo, any
  of the nine notes): a `.form-text.text-warning-emphasis` line under the field reading *"This looks
  like an account number. Finuoso never needs one — the last 4 digits are plenty."* It is
  **advisory and nothing else** — never blocks a save, never rewrites a value, and has no
  server-side half at all — which is the footing `HistoryPlausibilityService` already stands on and
  is what licenses a loose heuristic; a false positive must cost a glance, not a save. **Fields opt
  out, not in**, so a modal added next year inherits the guard rather than quietly missing it, and
  the exclusion is markup that already exists rather than a roster: `[inputmode]` — a field
  declaring one is stating that digits are its content. Every money field in the app carries
  `inputmode="decimal"`, both the `.money-input` modal fields and the bare `.currency-input` grid
  cells `money-cell.js` owns (they share no class, which is why the *attribute* is the signal), and
  the only `inputmode="numeric"` fields are the 2FA codes; `type="search"` and `type="number"` fall
  outside the selector on their own. That leaves two fields needing the explicit
  `data-allow-digits` hatch — the 2FA recovery code and the bank sync setup token — and
  `AccountNumberHintTest` pins **both**
  halves, since a money field losing its `inputmode` would start warning users about their own
  amounts. Three things in the detection are deliberate: a **masked last-4 never warns** (`…4821`,
  `****4821`), because that is the safe habit the copy points at and punishing it is the one failure
  this must not have; a run adjacent to `$`, `,` or `.` is rejected, which is the whole of the money
  exclusion (`$1234567`, `1,250,000`, `1234567.89`); and the *grouped* form is validated at twelve
  digits rather than eight so a spaced pair of years stays quiet, accepting that a spaced eight-digit
  number is missed. Evaluated on `input` and again on **`shown.bs.modal`** — `shown`, not `show`,
  because the pages populate their modals on `show` and `app.js` registers first, so a `show`
  listener would read the previous row's value; that sweep is what surfaces an account number
  **already stored**, which is most of the point. The ledger CSV import path is deliberately not
  covered (see ROADMAP): bank memos routinely carry check numbers, and those are bank-generated
  rather than a user choosing to store one.
- **Autosaving currency cells**: `resources/js/money-cell.js` (`createMoneyCells`) owns the
  debounce → save → toast loop for every inline money grid — debounced `input`, flush on blur,
  Enter to commit + advance, Escape to revert, numeric no-op check so reformatting costs no
  request, and one refcounted `createAutosaveIndicator()` per page (a failed save reports the
  failure rather than "All changes saved"). Callers supply `save`/`onResult` and a `blank`
  policy: `'revert'` (budget planner) or `'null'` (tracking's delete rule). The insurance grid
  still hand-rolls its own copy. The ledger's `.category-select` (see the transfer-link rule above)
  is a **deliberately lighter sibling**, not a generalization of this module: a `<select>` has no
  debounce, blur-commit, Enter/Escape or numeric-formatting question, just a `change` event and a
  revert-on-failure, so it follows the ledger's own `.cleared-toggle` handler instead — forcing it
  through `createMoneyCells` would mean stubbing out most of what that factory does.
  **The indicator speaks for the *save*, never for the repaint**: `onResult` is called through
  a `repaint()` wrapper, so a throw in a caller's callback is logged and the save still reports
  success — the data did land, and claiming otherwise invites the user to retype what is
  already stored (the page may show a stale total until a reload; the console says why). Both
  branches now `console.error`, which is the only record of a failure that does not reproduce.
  And **every `end()` must carry `{ failed }`** — the parameter defaults to `false`, so an
  omitted flag toasts "All changes saved" over a rejected request, which `toast.js` itself calls
  worse than saying nothing. The needs grid and the ledger's cleared toggle each shipped that
  omission for a while; `budget/index.blade.php` and both settings tabs always passed it.
  **A repaint never rewrites the text of a cell that still has focus.** The debounce fires
  mid-entry, so a pause after "8" saves 8. The worksheet's `onResult` used to write the server's
  "8.00" back into the box the reader was still typing in. The next digit then made "8.000",
  which `cleanMoneyValue()` clamps to two decimals, so every digit typed after that was lost.
  `repaint()` therefore puts back the typed text and caret after `onResult` runs, and the rest of
  the repaint (totals, tints) still lands. **Not:** a guard in each caller. The planner had one
  and the worksheet did not. A read-only cell is exempt, since the planner rewrites a row it has
  just itemized.
  **One cell never has two saves on the wire at once**, and the guard is a tracked in-flight
  value rather than the `saved` baseline, because that baseline only moves when the response
  lands — so for the whole round trip it still reads as the *old* value and the no-op check
  waves a re-entry straight through. Re-entering mid-flight is the normal case, not an edge
  one: **Enter commits and then moves focus, moving focus fires blur, and blur commits again**,
  all before the first response returns. That put two identical writes on the wire for every
  Enter. It looked harmless and was not: in dev they also raced SQLite's single writer through
  the rate limiter's own `cache` table, and the loser came back a 500 that toasted a failure
  over data that had in fact saved — the failure mode the `{ failed }` rule above exists to
  prevent, arrived at from the other side.
  A genuinely **newer** value committed mid-flight is the other half, fixed 2026-10-20: it is
  **queued as a value** (`queued` in `attach()`) and sent when the save on the wire lands, the
  newest commit replacing an older queued one. Two things about that are load-bearing. The queue
  holds the *value* and never re-reads the box — the obvious fix, await the first save and then
  read the cell, was written, measured losing the edit and reverted, because while the cell is
  unfocused the caller's repaint owns that box and has already overwritten it with the value that
  just landed (`applyBudgetResponse` calls `rebase` alongside), so the newer edit read as a no-op.
  And a response a queued value is about to supersede **does not repaint**, or the planner paints
  the stale figure into the box for a round trip. Mid-flight, a commit is measured against what
  the server *will* hold (`queued ?? inFlightValue`), not `saved`, so retyping the original value
  writes it back rather than reading as a no-op; a failed first save still sends the queued one.
  `resources/js/money-cell.test.js` pins all of it — the first JS test in the repo; its two
  Enter cases fail against the unguarded module and its six queue cases against the unqueued one.
- **Cell-history rule**: Ctrl+Z / Ctrl+Shift+Z (⌘, and Ctrl+Y) step back and forth through a
  page's *saved* cell edits — `resources/js/cell-history.js`, opted into per instance with
  `createMoneyCells({ history: true })`, today on the tracking worksheet and the planner's amount
  cells. Four things are load-bearing. **An undo is a save**: it writes the earlier value through
  the cell's own `save`, so there is no endpoint, no table and no second repaint path, and a
  failed undo is exactly a failed edit (red cell, failure toast, entry kept so pressing again
  retries). That is also why it is **in memory per page view** and stores nothing: a reload drops
  it, and the pages that reload are the ones whose figures changed underneath it anyway.
  **Refuse rather than guess**: an entry applies only while the cell's baseline still equals the
  value that entry left (`holds()`), so anything else having moved it — the planner's
  annual/monthly toggle rebasing every cell, a row becoming itemized, a removed row — drops the
  entry with a toast instead of skipping to an older one the reader is not looking at. The entry
  records the baseline **after** the repaint, because the planner rebases a saved 0 to an empty
  box. **One step at a time, and none while a tracked save is on the wire** — Enter then an
  instant Ctrl+Z would otherwise undo the edit *before* the one still in flight. **The browser
  keeps its own undo** in any other text field, in a cell holding an unsaved edit (Escape is this
  module's way back from one), and while a modal is open — which is also what keeps the
  itemize modal's cells out. The page may veto a step with `refuseUndo`: the worksheet refuses
  writing a blank into a cell that has gained a note, since blank deletes the row and the row
  carries the note. It restores amounts only — a note a *clear* already deleted stays deleted.
  The history is wrapped so it can never reach the save's own report. `cell-history.test.js`
  pins all of it, driven through real `createMoneyCells` instances.
- **Confirm-handoff rule**: Bootstrap has no stacked modals, so a modal needing a confirmation
  **closes and reopens as the confirm** on its own `hidden.bs.modal` with `{ once: true }`. Two
  instances, both in `budget/index.blade.php`: `#editCategoryModal` → `#deleteCategoryModal`, and
  `#createYearModal` → `#confirmResetModal`. Both are deliberately **one-directional** — Cancel
  closes and returns to the page rather than reopening the first modal, because `hidden.bs.modal`
  fires on cancel *and* confirm and telling them apart needs a flag that is the whole bug surface
  (`settings/general.blade.php` carries a comment about being bitten by exactly that). Both quote a
  **live count** of what they destroy rather than a guess — `CategoryDeletionImpact` and
  `YearNavigationService::budgetCountsByYear()` — and both keep the destructive button
  `btn-danger`. A third instance is the point at which a shared `<x-confirm-modal>` +
  `confirm-modal.js` owning the lifecycle once would be worth building; two do not need one, the
  same rule the CSV seams follow.
- **Frozen-column grids**: every grid in the `.sticky-col` selector list in `app.scss` shares one
  block — pinned first column, its edge
  shadow, and `.section-heading` for the colspan section rows (the *cell* cannot stick when it
  already fills the table's width, so an inline-block inside it does). Read that selector list
  rather than a roster here; the `media-breakpoint-down(md)` narrowing repeats it, so a new grid
  must be added in *both* places. Only the month-input width
  is worksheet-specific. Note markers on both use `<x-icon-notepad>`, which inherits `currentColor`;
  an emoji glyph renders at fixed colors and vanishes on the dark surface. Some of them have row
  *variants* (the report's `.table-secondary` subtotals, the preview's `.table-danger` problem
  rows), and Bootstrap applies those as plain
  `background-color` through `--bs-table-bg` — which `.sticky-col`'s own background outranks, hence
  the one extra rule restoring it. Hover and stripe tints need no such help: they arrive as an
  inset `box-shadow` that paints over any background. Only the cell at `left: 0` can pin, which is
  why the preview's Import checkbox lives *inside* its Category cell — a second sticky cell would
  slide under the first, and a second fixed offset is one more thing every width rule would have to
  know about.
- **Sticky-header rule** (`resources/js/sticky-head.js`): a grid opts in by carrying `.sticky-head`
  beside `.zoomable-grid` (the worksheet, the report, the insurance needs analysis and the tracking
  import preview do; the debt payoff schedule deliberately does not — it is a capped-height box
  mid-card, so a plain sticky `thead` pins against its own scroller, see the comment in
  `debts/partials/_schedule.blade.php`). They keep their
  column headings on screen, parked under the navbar, via a **copy** of the `thead` in its own
  fixed-position table (`.grid-head-clone`), shown only while the real one is out of view. The real
  header stays in the document and keeps the semantics; the copy is `aria-hidden`,
  `pointer-events: none`, and exists to be looked at. Why a copy, since two simpler things were
  tried first and both failed: `position: sticky` on the real `thead` **cannot** work, because
  `.table-responsive` is `overflow-x: auto` and the spec computes the other axis to `auto` when one
  is not `visible` — so the scroller is a scroll container in *both* directions and the header pins
  to the table's own scrollport, riding off the top of the screen with it (measured, not assumed).
  Attempt one capped the scroller's height so it became the vertical scroller: correct, but it stops
  the chrome above from scrolling away and so spends the very screen space the headings were meant
  to make useful. Attempt two dropped `overflow` to `visible` whenever the table happened to fit:
  correct, but only on screens wide enough not to need it — below ~1380px the feature silently did
  nothing, which is indistinguishable from being broken. The copy works whether or not the table
  fits and whether or not it is scrolled sideways. Details that matter: the park offset is the
  navbar's **measured** `getBoundingClientRect().bottom`, never a hardcoded 3.5rem — `body`'s
  4.5rem padding is that plus air, and a navbar rendered taller than the guess parks the copy
  *behind* it (z-index 1030 vs 1020), invisibly; it is 0 when the navbar is static, the
  short-landscape case. The copy carries the grid's `zoom`, so every length written to it is in
  *its* pixels and device measurements are divided back out, while `offsetWidth` and `scrollLeft`
  are already local and are not. `table-layout: fixed` plus per-column widths copied from the real
  cells is what stops the copy renegotiating widths against its own much shorter content. And it
  draws its own border and shadow, because `border-collapse: collapse` leaves the cell borders with
  the table the copy was lifted out of.
  The horizontal half is `bar.scrollLeft = grid.scrollLeft` — the copy is **scrolled**, never
  dragged with a `transform`, and on these grids the difference is the whole frozen column.
  `.grid-head-clone` is `overflow: hidden`, which is still a scrollport, so scrolling it reproduces
  the real scroller exactly and the copied `.sticky-col` heading pins at the left edge as the real
  one does. A transform moves that cell too: `position: sticky` then resolves against a scrollport
  that never scrolls, so the frozen heading slid away with everything else and every remaining
  heading sat one frozen-column-width out of line with its data — invisible until a grid is
  scrolled sideways, which is *always* on the forty-column needs analysis.
  It binds **one grid per page** — a bare `querySelector`, not a loop.
- **Sticky year header**: `<x-year-nav class="sticky-year-nav">` follows the reader down a long
  page so the year cannot be lost track of — the budget planner's category list while it is being
  filled in, and the budget report, where the year is the **vantage point every comparison is made
  from** and so is worth even more on screen than on the planner. It needs none of the above —
  `<main>` is not a scroll container and the header is not inside a table, so a plain
  `position: sticky` works. Its `top` is `var(--navbar-height, 3.5rem)`, published by
  `sticky-head.js` from the same measurement, because `top: 0` parks it *behind* the fixed navbar
  and it simply disappears. Opt-in, and the tracking worksheet stays out of it — that page already
  parks a cloned `thead` under the navbar (the sticky-header rule), and a second sticky band above
  it would spend the very screen the column headings were pinned to make useful. Anything filling
  the slot on a sticky band takes its natural width, never `w-100`.
- **Ledger columns rule**: the ledger is the app's other wide table, and its problem is column
  *count* rather than container width — nine columns of which four were auto-sized text, so the
  browser starved Payee (the one column anybody scans) to feed Memo. It therefore drops columns,
  cheapest-per-pixel last, so **every tier fits with no horizontal scroll**: `<576` Date (`n/j/y`) ·
  Payee (its category and any memo icon on a line beneath) · Amount · icon actions; `≥576` + Balance,
  ✓ and Memo (icon);
  `≥768` + Category and the full `M j, Y` date; `≥992` Amount splits back into Debit/Credit.
  Memo is **not** part of that ladder any more — it used to be the last column restored, `≥lg`
  text only, invisible below 992px. An icon costs a fraction of a text column's width, so it is
  present from 576px (`.note-btn`, the note-popover rule's affordance) and only
  trades up to an inline, ellipsis-truncated preview (`.memo-preview`) once the viewport reaches
  `≥xl` (1200px) — the one point in the ladder driven by *want*, not *need*: every tier below it
  already has Memo, just as an icon. It still takes `.container-columns`,
  because a page that pays for width in *columns* cannot also afford `.container`'s margin: at 852px
  the box was 720 and Category was being cut to fit a container the screen was not asking for.
  Full-bleed below `lg` buys that column back and roughly doubles Payee; above `lg` the tier is
  `.container` exactly, since a wider box there would only stretch Payee — Memo's preview is capped
  at a fixed width, not fluid — which is the claim that made this page look like it did not want
  width at all. Three things about that ladder. Every
  step is a `d-none d-*-table-cell` pair that must stay matched between `<th>` and `<td>` — a head
  dropping one tier off its body shifts every cell in the row and the page still renders, so
  `LedgerTest` pins the counts. The Debit/Credit merge is drawn at **lg**, not sm, because 768–991px
  is where `.container` caps at 720 and the columns have to give even though the viewport has not.
  And Balance is the last to go and only in portrait, because the page header already carries this
  account's balance in type twice the size — it is the one figure duplicated rather than lost.
  `.payee-col`'s `min-width: 9rem` is the floor that stops the starving; the rest of the last 20px
  comes off type and button padding in `down(sm)`, which is safe here in a way it is not on the
  worksheet, since the only field in this table is a checkbox.
  **Below sm, Cleared and Memo give up their columns too**, and that was measured rather than
  chosen: on a real 375px phone the table still scrolled sideways by ~80px, and taking ✓ alone
  bought 22 of them. Without both columns, an 8rem Payee floor in `down(sm)` and 0.3rem action
  padding, it fits at 360, 375 and 390px with nothing to spare at 360 — re-measure before adding
  anything to this tier. Neither fact is lost. A note that exists is an always-visible info-tinted
  icon at the end of the payee's subline (`.ledger-subline-memo`), opening the same popover, whose
  Edit names the row's own Edit button through `data-note-edit` — adding a note on a phone is the
  Edit dialog's memo field. It is deliberately **not** a second `.note-btn`: the memo dialog's save
  finds its icon by `.note-btn[data-id]`, and a second match earlier in the row would take the
  repaint. Cleared is set from bulk edit's **Mark**.
  **A dropped column's fact may come back as a subline inside a column that stays**, and
  Category does: below md the payee cell carries `.ledger-subline` (`d-md-none`), one small line
  naming the category, *Uncategorized* in the warning tint, or `Split · N categories`, and nothing
  on a transfer's inflow leg. It adds no cell, so the th/td counts above are untouched. Two things
  about it. It is **line-clamped, never `nowrap`** — the `.category-name` reasoning: a nowrap
  line's min-content is the whole string, and a long category name would push the table past the
  screen to honor it. And it is a **doorway rather than a second picker**: a tap opens the bulk
  category dialog for that one row (the bulk-edit rule below), and a split opens the split editor
  as the cell's own summary link does — an inline `<select>` here would be another
  category-options render per row, which `CategoryOptionsTest` counts.
- **Table-stack rule**: a table with no `table-layout: fixed` is never narrower than the sum of
  its columns' *narrowest* widths, so one cell that cannot wrap — a `text-nowrap` row of
  buttons, a `min-width` figure cell, a `<select>` sized to its widest option — sets that sum on
  its own. On a phone it outruns the screen, the table scrolls sideways inside its
  `.table-responsive`, and every prose column is cut to its longest word: one word per line.
  Review held transactions showed it worst (three answer buttons, ~290px, beside two text
  columns). `.table-stack` in `app.scss` is the fix, below **md** rather than sm because
  576–767px is every phone in landscape (the wide-grid rule's seam) and `/bank-review` was
  measured squeezing there by 104px exactly as in portrait: each row becomes a wrapping
  flex row of full-width cells, the heading row is visually hidden, a `data-label` on a cell
  restores the one heading its meaning depends on, `.stack-actions` lets its buttons wrap across
  the width (its one-button forms are `display: contents` so the button is the flex item), and a
  `.stack-lead` cell — a row's confirm checkbox — keeps its place beside the next cell. Today on
  `/bank-review` (both tables), `/settings/users`, Import Memory's Saved File Layouts, both
  `/balances` tables, `/settings/invitations`, `/accounts`, the life-insurance Coverage Plans
  tables, the debt Overview's plan comparison, the retirement Overview's course comparison and
  the health results grid — the last four found by a crawl measuring every page at 375 and
  667px, which is the way to find the next one. Stacking also put Minimum payment back on a
  phone (it had been `d-none` below sm and could not be edited there at all), and it does the
  same for any table that answered the squeeze with a column ladder: Coverage Plans' Years and
  premium and the debt comparison's Interest and Fees came back once their rows stacked, so a
  stacked table drops its ladder rather than keeping both. A labelled figure among several
  takes `.stack-half`, half a line, so six figures read as three pairs rather than six lines;
  a row's `<th scope="row">` stacks as its first line like any cell. `.table-stack-lg` is the
  same treatment below lg, for a table with more columns than a tablet's 720px container
  holds — the retirement account list's nine, whose sortable headings also wrap there,
  since `.sort-btn`'s nowrap alone kept it wider than 1140px. Both are one mixin,
  `table-stack-rows`. And **a script repainting a stacked cell toggles its classes, never
  assigns `className`**: the course comparison's "Money lasts until" lost `.stack-half` to
  `retirement-chart.js` writing `runs.className` on every slider move. Three things. **One copy of the
  markup**, restyled — not a card list rendered beside the table, which would be the
  toolbar-collapse trick's double rendering spent on content that can drift rather than on a
  label. **A width that needs releasing is a class, not a `style` attribute**, since a stacked
  row has to be able to let go of it (the `/balances` figure cells' `min-width` moved out of
  inline styles for exactly that). And it is **not for a scanning grid**: the ledger answers
  the same pressure with its column ladder and sublines, and the ledger import preview keeps its
  columns and caps the one `<select>` that was deciding its width at 10rem below md — the filter
  width rule's cap, for the filter width rule's reason. Where to Focus is a ranked
  scanning grid too and keeps its columns, its "Spent / budget" cell arriving at lg rather than
  sm. Rows that are plain flex rather than tables (Security's passkeys, linked accounts, connected apps, sessions) take
  `flex-wrap gap-2` instead, the suggestion review's pattern.
- **Toolbar collapse rule**: a toolbar that runs out of room **moves** its controls into a menu
  rather than wrapping them onto a second row or deleting them. Wrapping makes the header *taller*
  exactly when the screen is smallest, and deleting — which is what the ledger did until 2026-09 —
  left Import and Export not merely hidden below `md` but unreachable. `<x-toolbar-actions>`
  (`resources/views/components/toolbar-actions.blade.php`) is the shared half: it takes a list of
  `['label' => …, 'href' | 'modal' => …]` and a `collapse` breakpoint, and renders **each action
  twice** — an inline `.btn` carrying `d-none d-{bp}-inline-block`, and a `.dropdown-item` inside a
  `.dropdown` carrying `d-{bp}-none`. CSS cannot move a DOM node, so rendering both *is* what
  collapsing means here; it is the ledger Date column's own trick, where `Mar 1, 2026` and `3/1/26`
  are both in the markup and the viewport picks. A module that measured the row and moved the
  overflow was rejected twice over — it paints once at the wrong layout before it runs, and jsdom
  implements no layout, so it could not be covered the way every module under `resources/js` is.
  Five things. The breakpoint is a **prop**, stated once and reaching both halves, because a pair
  drawn at two different breakpoints leaves a band of widths showing both or neither. It is also
  **measured, not chosen** — the ledger's is `md` because at 992–1199 the header has 902px inside
  it and the bar plus two inline buttons leaves 165px against a 159px readout, and because at 768
  with every filter set that readout gets squeezed past reading. Whether an action appears at all
  is the **caller's** business (the ledger's Export is behind a has-rows check), so there is no
  `when` key to get wrong and no way for a menu entry to name a modal the page did not render.
  Every action exists twice, so **a page script must never reach one by `id`** —
  `data-toolbar-action="<label>"` is on both copies for that, and is also what lets
  `LedgerTest`/`ToolbarActionsTest` assert the pair stayed matched, which nothing else would catch.
  And the toggle carries no `.dropdown-toggle`: that class exists to draw a caret, and the ⋯ is
  already the affordance. The row's own yielding child takes `.toolbar-shrink`, whose `flex: 1 1 0`
  matters more than it looks — see its comment in `app.scss`.
- **Action chooser rule**: when a page's **primary** command has two paths, they fold into one
  **Add** below a breakpoint, and Add opens a chooser: a modal of big `list-group-item-action`
  rows, each a title and a sentence, in the category setup modal's style. The Needs Analysis
  header is the first caller: *Add common items* (the guided setup) and *Add Line Item*.
  `<x-action-chooser>` (`resources/views/components/action-chooser.blade.php`) uses the toolbar's
  trick: each action is declared once and rendered twice, with `collapse` (default `sm`) as a
  prop that reaches both halves. **Not** `<x-toolbar-actions>`. Its ⋯ suits secondary commands,
  but folding the page's main command behind a bare ellipsis hides it, and a dropdown item has
  no room for the sentence that tells the two paths apart. A `modal` row hands over through
  Bootstrap's own data API, which hides the open chooser before it shows the target. The row is
  the show event's `relatedTarget`, so a `data-mode` in the action's `attrs` reaches the target's
  handler exactly as it did from the inline button, and the component carries no script. The
  dialog is pushed to the layout's `modals` stack, since its usual place is a card header. The
  same trap as the toolbar applies: query `data-chooser-action="<label>"`, never an `id`.
  Below 430px the folded Add drops to its **+**, with the label visually hidden and kept as the
  `title`. 430px is measured rather than a Bootstrap tier: "+ Add" needs ~361px of Needs Analysis
  header and the + alone ~327px, so 390–429px phones keep one row. At 375px and under the row
  still wraps (10–25px short); shrinking the ? or the zoom control to reach it was not worth a
  smaller tap target. `ActionChooserTest` pins the pair.
- **Ledger filter ladder rule**: the filter bar sheds **one control per breakpoint**
  rather than wrapping or vanishing wholesale, and `App\Support\LedgerFilterLadder` is the
  single declaration of which *unset* fields a given width can still afford to draw. What
  renders on the bar at each width, before any field is active:

  | width | on the bar |
  |---|---|
  | ≥xl | from · to · category · search |
  | lg | from · to · category |
  | md | category |
  | <md | *(nothing — the bar is a button)* |

  Status never appears there (`ALWAYS_HIDDEN`) at any width — see below. Neither does the sixth
  field, **review** (synced rows with no category yet, `Transaction::scopeNeedsCategory()`): it is
  a checkbox in the modal, usually set by the header's "N need a category" link rather than by
  hand, and where bank sync is off it is carried as a hidden input instead of drawn, so the roster
  stays whole in both forms without offering a filter about a feature the server does not have.

  **A field's own bar control disappears the moment it is active, at every width, not just
  a narrow one** — see the chip row below, which is a separate concern from the ladder
  above. This is what stops a live filter's dropdown from being edited on the bar without a
  submit: before 2026-09, a reader could open an active Category `<select>`, pick a
  different value, and the page would *look* filtered to it although nothing had been
  posted yet. Once an active field draws no control anywhere on the bar, that ambiguity
  cannot arise; changing an active filter's value goes through `#ledgerFilterModal` instead,
  which always draws every field. `resources/views/ledger/partials/_filter-fields.blade.php`
  computes this per field, straight off the current `$filters` array — `from`/`to` count as
  one field for this purpose, same as they are one chip.

  Four things are load-bearing. **Cutting a control is not cutting a filter**: every field is
  rendered into *both* forms at every width, hidden ones with `d-none`, and a display:none field
  still posts — so a filter the width could not afford (or one that is simply active) keeps its
  value and rides along on the next submit. Never "optimize" that into rendering only the visible
  fields; the ones hidden would silently reset, which is the failure this whole page's rules exist
  to prevent. **Status is off the bar at every width** (`ALWAYS_HIDDEN`) because it is a mode a
  reader sets once and leaves, so a control earns none of the ~130px it costs on the tightest row
  in the app — which is also why the funnel button into `#ledgerFilterModal` carries no
  breakpoint: with something permanently behind the modal there is no width at which that button
  is dead weight. **The bar's class and the collapsed button's are complements drawn from the same
  method** (`barClass()`/`collapsedClass()`); they were written down separately once, drifted a
  breakpoint apart, and left 576–767px with no bar *and* no button — a ledger that could not be
  filtered at all, and only there. And **search is cut first, not last**: it is the field you
  arrive at meaning to type a sentence into, which suits a dialog better than a 128px box between
  two date pickers, and it is the widest single control on the bar — cutting it first is what pays
  for Import/Export keeping their inline reach down to md. That trade is the point of the ladder:
  the bar gives a control up early so the row keeps something else.
- **Ledger filter chip rule**: every active filter is listed as its own clearable chip
  (`App\Support\LedgerFilter::chips()`), unconditionally — not gated by width the way the
  ladder above is, and not folded into one sentence the way a single collapsed-button summary
  used to be. A chip's clear link is `queryParamsWithout()` the chip's own fields, so clicking
  one drops exactly that filter and leaves the rest of the query string untouched; from/to are
  one chip, matching how `describe()` already phrases the range as one clause and how the
  ladder above treats them as one field. The row lives on its own line under the toolbar
  (`w-100` inside `.card-header`'s own `flex-wrap`), deliberately **not** squeezed into the
  tight `nowrap` bar row — a reader can have four filters active at once now that a control's
  disappearance is unconditional, and a single-line ellipsis (the old `.toolbar-summary`, since
  removed) cannot hold four. Chip wording reuses `describe($categories, $fields)` per group,
  the same method the Export modal's "Current filter" line calls, so a chip can never say
  something that line would disagree with.
- **Ledger filter width rule**: `.ledger-filter` is a plain flex row with `flex-wrap: nowrap` and
  `flex-shrink: 0`, so the bar keeps its size rather than wrapping — a squeezed date input or a
  wrapped filter row is the header growing taller, which is what the ladder exists to stop. It is
  deliberately **not** a Bootstrap `.row`: `.row` wraps by default, and a wrapping filter bar was
  the original complaint. The `select` and search caps (10rem, 8rem below xl) are load-bearing
  rather than a phone nicety — a `<select>` sizes itself to its widest option, and one
  `Cash Out · Homeowners Insurance & HOA` was deciding the whole bar's width. The modal's copy of
  the fields is uncapped: it has a dialog's whole width and nothing to compete with. Breakpoints on
  this page are **measured, not chosen** — the binding width is 992–1199, where `.container-columns`
  clamps to 960 and the header has 902px inside it, *less* than the fluid band below it.
- **Ledger filter modal rule**: `#ledgerFilterModal` renders the whole field set unconditionally,
  which is what makes every rung of the ladder safe **and** is the one place left to change an
  already-active filter's value in place, now that the bar drops that control entirely once a
  field is set (see the ladder rule above). The fields are **one partial rendered twice**
  (`ledger/partials/_filter-fields.blade.php`, `$stacked` picking labels-vs-`aria-label` and
  `$idPrefix` keeping the two sets of ids apart — sharing a `name` across two `<form>`s is fine,
  sharing an `id` is not). That partial exists because a sixth filter added to
  `App\Support\LedgerFilter` and wired to only one of the forms would work at one viewport width
  and silently vanish at another; `LedgerTest` drives its assertion off `LedgerFilter::rules()` and
  `LedgerFilterLadderTest` off the ladder, for the same reason. It is deliberately **not** a
  `data-modal-form` — that attribute is for a POST whose redirect comes back as JSON so the dialog
  can survive a rejection, and this is a GET form whose whole job is to navigate. It is the page's
  third exemption and the first that is not a file download, so do not go looking for that reason
  here. Nothing releases the scroll lock before it submits and nothing should: the navigation is to
  a new URL and lands at the top whatever position was filed away, and `modal-scroll-lock.js`'s
  `pagehide` backstop clears the lock anyway. The summary comes from
  `LedgerFilter::describe($categories, $only)`, whose `$only` argument is what lets one sentence
  serve both this page and the Export modal's "Current filter" — passing nothing describes the lot
  and says "Everything" when nothing is set, while passing the hidden fields describes only those
  and returns **empty** when none of *them* is set, since "Everything" would be a claim about the
  whole filter made by a line that speaks for part of it.
- **Ledger status rule**: the filter is `App\Enums\LedgerStatusFilter` (All / Cleared / Uncleared),
  not the `uncleared` boolean it replaced in 2026-09 — a checkbox could only ask one of the two
  questions a reader has, and "show me only what settled" had no way to be said. It is deliberately
  **not** `TransactionStatus`: both have three cases but they are not the same three, and
  `Uncleared` here means *not cleared*, which is how the boolean always behaved and so carries
  `Pending` rows with it. Mapping this onto `TransactionStatus` would hide every pending row from
  the one filter a reader would use to go find them. `LedgerFilter::fromRequest()` translates a
  legacy `?uncleared=1` because `validate()` simply drops a key it does not know, so an old
  bookmark would come back as an unfiltered page with nothing saying the filter had been
  discarded — four lines against a silent wrong answer. It can go once no such link can plausibly
  survive.
- **Ledger bulk-edit rule**: selecting rows is a **mode you enter and leave**, and that is
  why it is a class on `#ledgerCard` rather than a key in `ViewPreference`. That registry is
  for *how a page draws itself* and persists per user across browsers, so a bulk toggle
  stored there would greet a reader next week with a checkbox column they asked for once,
  in a session that ended. It fails the registry's own test — see the view-preference rule's
  two exclusions, which this joins. The entry point is instead a third
  `<x-toolbar-actions>` action, and the component grew a **plain-button form** (neither
  `href` nor `modal`) to carry it; the old `@else` rendered `data-bs-target=""`, a toggle
  wired to nothing, which fails by *doing nothing when pressed* and so hides in a menu
  until somebody tries it. Select sits behind the same has-rows check as Export and
  collapses into the ⋯ menu with it, so the tightest row in the app pays nothing.
  Four things are load-bearing. **Both columns are always in the markup** and `.bulk-mode`
  picks between them — `.bulk-col` shown, `.row-actions` hidden — the same "CSS cannot move
  a DOM node" trick the toolbar itself uses. It buys a class flip instead of a round trip,
  so entering the mode cannot lose the filter, the page or the scroll position; and because
  the two columns **trade one for one**, no tier of the column ladder gives anything up,
  which is the only reason a tenth column is affordable here at all. Neither carries a
  `d-*-table-cell` class and neither may: they are not rungs of that ladder, `LedgerTest`
  counts those exactly, and it now also counts *these* two, since a `<th>`/`<td>` pair that
  drifts apart is as invisible here as it is there. **The bulk bar is its own strip between
  the card header and the table**, never inside the header — that row is already measured
  to the pixel (see the toolbar collapse and filter width rules) and a mode's controls have
  no business bidding against the filter for it. It is **sticky** at the same measured
  `--navbar-height` and z-index `.sticky-year-nav` uses, and that is load-bearing rather
  than polish: a bulk edit is something you scroll *down* to do, so a bar parked at the
  top of the card is off screen by the time the rows are ticked. Scrolling back up to
  reach Categorize then leaves the page at the top, the reload lands there, and the rows
  that did change are below the fold — a write that worked, read as a write that did
  nothing. It needs an opaque background of its own, since `.card-body` is transparent
  and the rows would scroll through it. **The category picker is cloned from
  `#txnCategory`, never rendered**: a fourth `<x-category-options>` on this page breaks
  `CategoryOptionsTest`, which counts grouped labels exactly — the same reason the split
  editor's rows clone — and if the source picker is missing the action disables itself
  rather than offering an empty list. And a write **reloads rather than patches**: the
  running balances, the pagination totals, the filter summary and the row set itself all
  move, and this page's `.cleared-toggle` / `.category-select` handlers are bound per
  element at load, so a patch would have to rewire them. The success message is therefore
  stashed in `sessionStorage` and flushed by `flushBulkMessage()` on the page that comes
  back — a toast shown to a document about to be replaced is a toast nobody reads. **The
  mode rides across on the same one-shot note**, which is not a contradiction of the
  transience above: `sessionStorage`, read once and spent, survives exactly the reload
  this module caused and nothing else — a preference would follow the reader between
  browsers, and this does not outlive a tab. It earns its place twice over. Dropping out
  of the mode removes the bar, so the *restored* scroll position is then off by the bar's
  height and the rows that just changed sit a little above the fold — the same "did that
  do anything?" the scroll lock caused, in miniature. And one batch is rarely the only
  batch. The selection is still cleared; only the mode carries. For the
  same reason the module stays **in flight after a success**: the buttons do not come back,
  because a second batch fired into a reloading page is a write whose result nobody sees.
  A *rejected* batch is the opposite and keeps the mode and the selection — fifty ticks are
  not something a failed request gets to spend, and the lock stays **on** there, since the
  modal is still open for the retry.
  That reload must **release the modal scroll lock first**, and this shipped without it.
  The dialog pins `<body>` out of flow, so `window.scrollY` reads 0 and that zero is what
  the browser files away to restore: the ledger came back at the *top*. Everything about
  the write was correct and every test still passed — but a bulk edit is something you
  **scroll down to do**, so the reader landed on fifty rows they had not touched and read a
  write that had in fact landed as one that did nothing. It is the exact failure the
  scroll-lock rule above already describes and `modal-form.js`'s `navigate()` already
  avoids; the lesson is that this module reloads *without* going through `navigate()`, so
  it has to do that release itself. `ledger-bulk.test.js` asserts the **ordering**, not
  just the call, because release-after-reload would read as correct in a diff.
  The same reload has a second trap: a browser **restores form controls** on a reload of
  the same history entry, so every row's `.category-select` came back on the category the
  batch had just replaced — and a manual refresh did the same, while applying a filter (a
  navigation, not a reload) showed what was stored. Every row control on this page — the
  category picker, the cleared toggle and both bulk checkboxes — therefore carries
  `autocomplete="off"`, which is how Blink and Gecko are told not to restore it.
  `LedgerTest` pins all four, since dropping the attribute leaves the write correct and the
  page wrong.
  **The category dialog has a one-row entry** that is not the mode: below md a row's
  category subline (the ledger columns rule) opens `#bulkCategoryModal` with that row's id
  standing in for the selection — same endpoint, same skip report, same reload. Three
  edges are pinned in `ledger-bulk.test.js`: it posts that one id whatever is ticked, it is
  ignored while the mode is on (the subline is also `pointer-events: none` there), and it
  does **not** set the mode-carry note, since a reader who never entered the mode must not
  come back in it. The dialog's `hidden` event hands it back to the selection.
  Server half, including why three of the four actions are a single query and rename is
  not, is the bulk-edit rule in the root `docs/architecture.md`.
- **Ledger export rule**: Export's modal is `#ledgerExportModal` (prefixed ids, per the
  page-module rule) and is likewise not a `data-modal-form` — a file download is neither a redirect
  nor JSON, the same exemption the budget report's Export modal takes. Its button *and* its modal
  are behind the has-rows check, which is why `initLedgerExport()` guards rather than assuming, and
  why the `<x-toolbar-actions>` action list is built with `array_filter` rather than written out:
  an empty ledger must not name a modal that was never rendered.
- **Ledger transfer link and inline category rule**: the Category column no longer badges a
  transfer — the badge's label was always `'Transfer '.direction.' '.peer`, byte-for-byte what
  `App\Services\TransferService` already writes into `payee` on both legs (regenerated on every
  edit), so it was a pure repeat with nowhere it could drift from Payee. Payee carries that signal
  now instead: a transfer's Payee is a link to the peer account's ledger, at `?highlight={peerId}`
  plus a `#txn-{peerId}` anchor, with a small muted `⇆` as the only remaining visual flag — quieter
  than a colored badge by design. `LedgerController::index()` resolves which page the target row is
  on (transactions paginate 50/page and the peer is rarely on page 1) by counting newer rows in that
  account's own unfiltered set — this link is always a fresh navigation, never carrying the viewer's
  own filters — and forces `paginate()` there; `highlight` is deliberately kept **out of** the
  `$filters` array so it never trips `$filtered`/the Clear link. The page's own inline script reads
  `?highlight=` on load, scrolls the row into view and flashes it via the `.row-highlight` keyframe
  in `app.scss` (themed off `--bs-warning-bg-subtle`, so no separate dark-mode rule is needed). The
  Category cell itself is now a live `<x-category-options>` `<select>` (`.category-select`) for
  every editable leg, saving on `change` to `PUT /transactions/{id}/category` and reverting on
  failure — see the next rule for why it is not built on `money-cell.js`. A transfer's inflow leg is
  locked to null server-side, so it renders a plain `—` rather than a picker with nothing to pick.
- **Split editor rule**: splitting a transaction happens **inside `#transactionModal`**, in the
  Category slot — a **Split** button beside the picker (Add *and* Edit), and a row already split
  opens straight into the editor. `resources/js/ledger-splits.js` owns the slot; the row's
  "— Split —" option and `.split-summary` link open the same modal with that row's Edit button as
  `relatedTarget` and `data-open-split` set. There used to be a separate `#splitModal`, reached by
  an **Edit split…** handoff, and it was retired (2026-09) because the handoff was a dead end:
  closing the split modal left no way back to the edit form. **Why the editor could not live here
  before, and why it can now**: `#splitModal` committed its batch through `apiFetch` on its *own*
  Save, while `#transactionForm` (`data-modal-form`) writes nothing until Save, so nesting the two
  would have left split rows written behind a *cancelled* transaction edit. The rows are now plain
  fields of the form — `split_mode` plus `splits[n][id|category_id|amount]` — posted with the
  transaction and written with it in one `DB::transaction` (`TransactionController` +
  `App\Services\TransactionSplitWriter`), so Cancel writes nothing and the reason is gone rather
  than worked around. The JSON split endpoints and `TransactionSplitPayload` went with the modal.
  Six things are load-bearing. **`transactions.category_id` is dormant, not absent**, while split
  rows exist — splitting never writes it and un-splitting brings it back — so in split mode
  `#txnCategory` is **disabled** (a disabled field is not posted) and the server unsets
  `category_id` anyway. **`#txnCategory` is hidden, never removed**: its wrapper
  `#txnCategoryField` carries the `d-none`, because the split rows and `ledger-bulk.js`'s
  `seedCategoryPicker()` clone its `innerHTML` rather than render a picker, and a further
  `<x-category-options>` here would be another copy of every grouped label, which
  `CategoryOptionsTest` counts exactly. **`split_mode` has three states on the server, and absent
  is not `0`**: `1` replaces the rows with the posted set, `0` is an explicit un-split (rows
  deleted, the picker's category written — "Remove split"), and *absent* — a stale form, a
  hand-rolled post — leaves the split alone, dropping `category_id` and refusing an amount edited
  below the allocated total, naming the figure. The form always posts `0` or `1`; the third reading
  is what stops a post that never heard of splits from un-splitting a row by omission. **The rows
  are judged as a final set against the amount posted beside them**, never the stored one, so
  rebalancing two rows is never refused over a total reached mid-edit, and editing the amount and
  the split in one save just works; over-allocation is refused (keyed `splits`, so it lands in the
  modal's summary alert) and the live "Over by" readout says so before Save. **A row with no amount
  loses its `name`s rather than being disabled**, so it is not posted and can still be typed into,
  and **row indexes only grow within a sitting**, so an error keyed `splits.3.amount` still lands on
  the row it is about (`modal-form.js`'s `findField()`). And the module's `show.bs.modal` handler
  **reads the trigger's dataset, never a form field**: `app.js` is a head module and normally binds
  before the page's inline script, so its handler runs first and the form still holds the previous
  row — which is also why the picker's value is set by the module and nowhere else. The Edit button
  carries the rows as `data-splits` JSON and is never rewritten in place, since every split change is
  now a save of the form and the page reloads. The row's own summary sentence keeps its PHP owner,
  `Transaction::splitSummarySentence()`. `ledger-splits.test.js` pins the posted names, the three
  open paths and the readout; `TransactionSplitTest` pins the three server states.
- **Grid zoom rule**: `<x-grid-zoom>` + `resources/js/grid-zoom.js` let the reader shrink a grid to
  fit; on a phone in landscape it is the *only* thing that fits twelve months on screen, since the
  per-column budget there is 57px and "9999.99" is ~49px of glyphs before padding. CSS `zoom` on the
  `.table-responsive` scroller — never on the table, or the column would stick in one scale to a
  scrollbar counting in another — because `zoom` is a *layout* scale: a `width: auto` block resolves
  against its parent divided by the zoom and still fills it, so the table gets more local px and the
  fixed `px` widths, padding and borders all scale for free. `transform: scale()` cannot do this; it
  leaves the scroller reserving the un-shrunk box. Fit resets to 1 before measuring, because once
  the table fits `scrollWidth` collapses to `clientWidth` and the ratio answers 1 at any level.
  The level is per **device** in `localStorage` — the one deliberate exception to the color-mode
  rule, because a zoom level measures the screen in front of you and 60% chosen on a phone would be
  a bug on a 27-inch monitor — applied before first paint by the component's `@once` script, the
  `theme-boot` pattern, which is why the control renders *above* its grid. **One key** —
  `finuoso-grid-zoom` — for every grid taking the component, however many that is; they are read on
  one screen. 80% is the last comfortable *editing* level (~25px targets),
  documented rather than enforced, since the report is read-only and belongs at the low end.
  **Whether the control appears at all is a measurement, not a breakpoint**: `evaluate()` compares
  `scrollWidth` to `clientWidth` and hides it on a screen the grid already fits, re-running from a
  `ResizeObserver` on the scroller's *parent* (observing the grid itself would loop — applying a
  level changes its own local width). One media query could not serve all four: the worksheet
  crosses that line at ~1380px, the report wherever its year count puts it (one column per tracked
  year), the needs analysis never, and a longer category
  name moves the worksheet's. Both `evaluate()` and its measurement run at 100% first, since a
  stored level can make a grid fit and "it fits" has to mean "at full size" or the control would
  hide itself and strand the page shrunk. Every level the module picks for itself is applied with
  `persist: false`, so a wide screen borrows 100% without overwriting the level chosen on a narrow
  one. Separately and unconditionally, `.zoomable-grid > table` is `width: auto` rather than
  Bootstrap's `100%`: the month inputs are a fixed width, so every pixel of container a table does
  not need lands in the cell padding, and the same defect shows at both ends — a 1358px worksheet
  spread across a 1776px monitor at 100%, and below 100% it sprang back to the scroller and undid
  what zooming out was for. Left-aligned **inside its scroller**, because the frozen column reads
  from the scroller's left edge. Nothing is lost when the table *does* overflow, since `100%`
  resolves to the
  container and max-content then forces it wider anyway. `.grid-stack` then wraps the toolbar *and*
  its grid in one `width: fit-content` box, so the CSV buttons track the table's right edge rather
  than an 1800px container's — `fit-content` is the table's max-content while it fits and the
  available width once it does not, which is exactly the two cases and needs no measurement. It
  shrink-wraps, which is why the worksheet's CSV pair is written twice: the empty state has no table
  to wrap, and wrapping its alert instead would squeeze it to the width of two buttons.
  **Centering belongs on that box and nowhere else**: `.grid-stack`'s `margin-inline: auto` splits
  the leftover space either side instead of trailing all of it off to the right — single-month
  tracking is the extreme case, two months' worth of columns inside an 1800px container. The table
  still starts at *its scroller's* left edge, so the frozen column and its shadow are untouched, and
  once the grid outgrows the container `fit-content` resolves to the available width and the auto
  margins collapse to zero, so nothing moves on the screens that were already full.

- **Narrow-width wrapping rule**: on a phone a command moves, it never breaks. A flex row
  shrinks every item in it before it wraps the row, and a button's label is the thing that gives
  way, so "New Goal", "Add Plan" and "Connect a bank" each broke over two lines beside a heading
  squeezed to one word a line. Five parts, all in `app.scss` beside `.page-header`:
  - **`.btn` is `white-space: nowrap`.** The exceptions keep wrapping because they are not
    commands: a card-like choice (`.btn.text-start`), a full-width button (`.w-100`, which has
    nowhere else to go), a link drawn as text (`.btn-link.p-0`, and `.explain-link`), which reads as
    part of its sentence and sits in narrow table headings, and **`.btn-wrap`**, the opt-out for a
    sentence-length label. Three carry it today: *Set $X as my monthly amount*, *Raise it to
    your $X/mo budget* and *Enable two-factor authentication*, each wider than its card at 320px.
    A new long label needs it too.
  - **An explain or help link in a header takes `collapse`** (`sm`, `md` or `lg`) instead of
    wrapping. Below that breakpoint its label is visually hidden and the ? stands alone, with a
    2rem hit area and the label as its `title`. It still reads aloud, and it moves rather than
    going, since the explainer is the only route to the math. "How is this worked out?" broke over
    three lines beside the Needs Analysis title. A link inside a sentence never takes it, because
    there the label *is* the text. Where the link is a header's only action, its title takes
    `.toolbar-shrink`, so the title wraps beside the ? rather than leaving the ? alone on a row
    (the health Care tab). `HeaderLinkCollapseTest` pins it.
  - **A heading with actions beside it is `.section-head`**, never a hand-written
    `d-flex justify-content-between align-items-center`. It wraps, with a gap, and pushes its last
    child right, so where the two do not fit the actions drop beneath the heading. The Next Steps
    widget's "flex-wrap + text-nowrap" row was this rule written once by hand, which is why the
    problem kept returning everywhere else. An action row that can outgrow its container is
    `flex-wrap` for the same reason (the guidance nudge and banner).
  - **Headings and card headers are `text-wrap: balance`**, so one that must wrap breaks into even
    lines rather than leaving its last word alone.
  - **Below `sm` the page title is 1.375rem**, with the two switcher headings that stand in its
    place. Bootstrap's fluid h1 is still ~27px at 360px. `<x-year-nav>`'s row is `flex-nowrap` and
    its title column may shrink, so a long title wraps between the arrows rather than leaving the
    next-year arrow alone on a line.

  **How it was checked:** a sweep of every page at 320, 360, 375, 768 and 1280px for a button,
  heading or tab whose text takes two lines, a button past its card's edge, and a page wider than
  the window. Re-run it before adding a long button label. The header-link and chooser
  breakpoints came from a second sweep at 320–1280px: Needs Analysis collapses its explain link
  below `md` and its pair below `sm`, and every other header link below `sm`. *Not:* `text-nowrap` on the button
  alone, which turns the wrap into a row that runs off the card.
- **Chart marker-label rule**: the names over a chart's dashed marker rules (the payment axis, the
  retirement chart) are laid out by `placeLabels()` in `resources/js/viz.js`, never by alternating
  two heights. Alternating keeps *two* neighbours apart, and the debt Overview routinely puts
  today's payment, a plan's own payment and the funded ceiling within $75 of each other, so three
  labels printed as one smudge. Each label is measured in the chart's own CSS (cached per chart,
  since both charts redraw on every slider step), then laid left to right into the lowest row
  where it clears its neighbours. The first row tries centered on its rule, then starting at it,
  then ending at it. Higher rows prefer *starting* at the rule, so stacked labels form a staircase,
  each opening on its own rule. The rows come **off the top of the plot**, never onto the drawing,
  because the SVG's height is reserved in `app.scss`. The retirement chart is held to the **two**
  rows its margin already had, because its spend slider is sized to the plot.
  `viz.test.js` and `payment-curve.test.js` pin it.
- **Range-input rule**: the app has **four** `<input type="range">`s; three share one contract
  and the fourth is the stated exception. The health Overview's `#healthCurveReach` picks a zoom
  level rather than pointing at a curve, so it is **index-based** over the server's ladder of round
  reaches (`HealthCostCurve::reaches()`), one step per stop — its `max`/`value` are still
  server-rendered, and its `aria-valuetext` still names the dollars. Everything below is about the
  other three, whose handles sit on a curve's own axis.
  The offer analyzer's `#paymentSlider`, owned by `resources/js/payment-curve.js`, is where it was
  written; `/retirement`'s `#contributionSlider` and `#spendSlider`, owned by
  `resources/js/retirement-chart.js`, obey all of it. Each one's `min`/`max`/`value` is
  **server-rendered**, the no-flash half of the view-preference rule applied to an analysis input —
  the handle is in the right place before the module runs. Four things are load-bearing. It is
  **value-based, not index-based**, because the chart's x axis is linear in dollars while the
  sampled grid is not evenly spaced (the payments whose figures get printed are inserted as exact
  samples), and an index-based slider's handle would drift away from the curve it is pointing at;
  every `input` **snaps to the nearest sampled point and writes that back**, which is what keeps
  every printed figure a real simulation rather than an interpolation. Arrow keys are handled
  **manually and move by one sample**, not by the `step` of one dollar — without that a keyboard
  user presses Right repeatedly and nothing happens until the value crosses the midpoint between
  two points. `aria-valuetext` is rewritten on every change, or a screen reader announces a bare
  number with no unit. And the `aria-live` readout is **debounced ~400ms** while everything else
  updates immediately: a polite region re-read on every arrow-key repeat is unusable, and a drag
  should announce once, when it stops — which is exactly why that paragraph **must not name the
  payment**. It opened with "$2,500 a month." for a while, one line under an impact row printing the
  same figure live, so every drag showed the two disagreeing until the debounce caught up; the
  amount is the impact row's job on screen and `aria-valuetext`'s for a screen reader, and the
  readout is left saying only the thing nothing else says — which pool pays for it. That
  sentence names **one headroom, and it is always the headroom of the pool the payment is currently
  in** — the unspent remainder of the debt budget below the budget ceiling, the unallocated income
  left before savings above it. Naming every pool at every level piles three clauses onto something
  read aloud; naming none is what left `debt_budget` as the only tier carrying no figure at all.
  Which pool comes *next* is not a constant: with no savings goals `tierAt()` returns `Unfunded`
  rather than `Savings` above the funded ceiling, so the sentence checks `capacity.savings` before
  promising savings next. `resources/js/payment-curve.test.js` pins every tier's copy. There is deliberately **no transition or animation** in that
  module, so `prefers-reduced-motion` has nothing to honour — a comment in the file says so, since
  the first person to ease the crosshair will need to add the query.
  Two things are true of `#contributionSlider` alone. Its **track carries the funding bands** as a
  gradient, because that chart's x axis is time and the slider is the only contribution axis there
  is; every position on it — the gradient's stops and the marker scale both — is inset by half a
  thumb (`--range-thumb`, Bootstrap's own `$form-range-thumb-width`), since a handle's center never
  reaches 0% or 100% and a boundary drawn as if it did puts the tier chip and the band under the
  handle in visible disagreement. And its **marker labels are packed from measured widths**, up to
  three rows, dropping words rather than overlapping them. Both are documented in full in
  `docs/retirement-rules.md`; `resources/js/retirement-chart.test.js` pins the chip and the key.
  Neither retirement slider is owned by the page that commits it: `retirement-chart.js` holds the
  two handles, `retirement-model.js` holds the form and its pending state, `retirement-spend.js`
  holds the guided worksheet, `retirement-simulation.js` holds the Run button, and the four meet at
  `retirement:change` / `retirement:set-spend` / `retirement:reset` / `retirement:simulation` on
  `document` rather than reaching into each other. That contract — including why a pushed figure is
  *inserted* as an exact sample rather than snapped to the nearest one, and why the chart answers
  `retirement:simulation` with `draw()` rather than `apply()` (which would echo a change back at the
  module that just sent the fan, clearing it) — is in the model-commit and Monte Carlo rules.
  `retirement:simulation` is the one event on this page carrying **values** rather than something to
  compose, because a Monte Carlo percentile fan is the one thing on the chart the browser cannot
  work out for itself. Two ticks are also **live** rather than server-fixed — "Makes the money
  last" on each slider is a fact about the *opposing* handle, so it tracks that handle as it moves;
  the retirement-axis rule carries the cancellation algebra that makes recomputing it in the browser
  exact, and it is the one place in the app where a marker may move at all. Each of the two is a
  *threshold*, so it also shades the losing side of itself — a translucent fill on the bare spend
  track, diagonal stripes on the contribution track where red already means `unfunded` and the
  funding bands have to read through. The line and the region are two elements written from one
  percentage in one call; the off-scale cases invert between the two axes and are tabulated in the
  retirement-axis rule, along with why both are rendered `hidden` rather than withheld.

## Dashboard widget empty states

`DashboardController`, `DashboardWidgetController` — the dashboard is user-customizable: `dashboard_widgets` rows (type key + JSON `settings` + `sort_order`) drive which cards render and in what order. Widget types live in `app/Dashboard/Widgets/` (one class each: label/description, per-type settings validation, data builder) registered in `WidgetRegistry`, with a matching Blade partial in `resources/views/dashboard/widgets/`; adding a type = class + partial + registry line. The first visit seeds `WidgetRegistry::DEFAULTS` once, marked by `user_settings.dashboard_seeded_at`; removing every widget used to reseed on the next visit, which undid a deliberate act, so an emptied dashboard now stays empty and shows `#dashboardEmpty` (Add widget / Restore defaults) — outside edit mode only, where the header already carries both buttons. Edit mode (button top-right) enables add (modal with per-type picker), remove, SortableJS drag-reorder and Restore defaults behind a `data-confirm`. `#dashboardHint` is a tip tile, deliberately **not** a widget type — a `WidgetRegistry::TYPES` key can never be removed, and a tip should be able to go — and not `.dashboard-widget` either, so it is neither draggable nor in the order payload; its × shows only in edit mode, and any add, remove, reorder or change removes it from the page as the server records the dismissal. A configurable widget (the three spotlights) carries `data-widget-type` and `data-widget-subject` on its frame and a **Change** button in its header in edit mode; `#configureWidgetModal` copies its choices from the add modal's picker for that type when it opens, so the two lists cannot disagree, and the answer's rendered frame replaces the card where it stands. A spotlight whose subject is deleted or finished passes `choose` to `_empty` and offers the same picker as a *Choose another* button — outside edit mode too, since it is the fix the card is offering rather than an edit. Every "nothing here yet" state goes through `dashboard/widgets/_empty.blade.php`, which renders **its own `card-body`** so it can be the flex container that centers in it — `.card` is `flex/column` and `.card-body` is `flex: 1 1 auto`, so it fills whatever height `h-100` stretched the card to. Each widget's branches therefore open and close their own `card-body`; do not put the empty state inside a shared one, which is what made every placeholder sit pinned to the top of a mostly-blank card

## Dashboard widget fit

**Widget fit rule**: a dashboard widget's copy, figures and badges are fitted to the **widget's
own width**, never the viewport's. The same card is 296px across at a 1100px window (three
columns), 336px at 800px (two, `row-cols-md-2`) and 416px at 1400px, so a viewport breakpoint
cannot describe it, and the md band made that worse rather than better. Each `.dashboard-widget >
.card` is therefore a size container (`container: widget / inline-size`) and every threshold is an
`@container widget` query in `app.scss`. There are two, **measured** against the default widgets
plus the spotlights rather than chosen: `$widget-compact` (22rem) takes lg's 296px, md's 336px and
phones under ~375px, while xl's 356px still fits every full sentence and keeps them; `$widget-tight`
(19rem) only trims card padding for the 296px case. Re-measure before moving either. Seven things.

**The first move is to say a thing once, not to abbreviate it.** "Home Insurance — 278% of
prorated budget" repeated its longest clause on every row; the clause is now the list's column
heading and the rows are a name and a percentage, which needed no second copy at all. Reach for
the next tool only when that is not available.

**Shorter copy is rendered, not computed.** `<x-fit>` (`components/fit.blade.php`) takes the
full text in its default slot and a compact one in a `compact` slot and renders **both** as
sibling spans, with CSS showing exactly one — the toolbar collapse rule's trick, for the same
reasons: no script, no paint at the wrong length, and the hidden copy is `display:none` and so out
of the accessibility tree. The two spans are written with no whitespace between them, because an
inline space beside the hidden one renders. `DashboardWidgetFitTest` pins that every full span
has its compact sibling. Keep the meaning in the compact copy: debt payoff's still says
*Targets met* or *Debt-free*, retirement's still says *Projected*, because a bare figure in a
narrow card is a figure nobody can read.

**Figures are whole dollars, on the dashboard only.** Every `x-money` under
`dashboard/widgets/` and in `components/budget-progress.blade.php` passes `:precision="0"`. Cents
were the single largest width cost and say nothing on a summary; the ledger, the worksheet and the
reports, where a figure is reconciled rather than glanced at, keep them. The costs are accepted
and stated: a remainder under a dollar reads `$0`, and rounded parts may differ by a dollar from a
rounded total. A badge that still cannot fit abbreviates through the money component's `compact`
prop (`App\Support\Money::compact()`: `$416K`, `$1.2M`), which takes its symbol and placement
from `Number::currency()` rather than a literal `$`. Relatedly, `components/money.blade.php` ends
with **no trailing newline**: Blade keeps the newline after an echo, so every amount carried a
trailing space, and `$629 /mo` and `($5 )` were showing app-wide.

**Hero figures shrink rather than wrap.** `.widget-hero` is `clamp(1.75rem, 11cqi, 2.5rem)` with
`white-space: nowrap` — `cqi` is a percentage of the *container's* width, which is the whole point.
At `fs-1` a seven-figure balance broke across two lines at 296px.

**A badge beside wrapping text must not stretch.** A `d-flex` row's default
`align-items: stretch` drew the life insurance badge two lines tall whenever the scenario's text
wrapped. Its rows are `flex-wrap align-items-start`, the text block takes `flex: 1 1 12rem`, and
the badge is `ms-auto`, so it sits beside the text when there is room and drops beneath it when
there is not. That widget also ranks its scenarios most-urgent first and shows three, plus a
"+ N more" line; the hero already reads across all of them, so a capped scenario is never the
worst news left unsaid.

**Lone words are prevented, not left to chance.** Widget `.card-body` text is
`text-wrap: pretty`, hero captions `text-wrap: balance`, and a number stays with its unit
(`11&nbsp;months`). A no-break space does **not** hold a hyphenated word: "self-insured 2038"
broke at its own hyphen and left the year alone on a line, so that clause is a `.text-nowrap` span.

**A row's height is the widest content in it, so content height is evened out at the source.**
Cards are `h-100` and a row stretches to its tallest. A widget that leads with one figure puts the
hero and its caption in `.widget-lead`, which takes the spare height and centers in it, so a short
card beside a tall one reads as a tile rather than as a card cut off half way down (the empty
state's reasoning, above). The Next Steps carousel stacks every slide in one grid cell
(`visibility` rather than `display` toggles which shows), so the card is always as tall as its
tallest suggestion; with Bootstrap's own `display:none` slides it changed height on each page, and
through `h-100` so did its whole row. The hidden slides' buttons are out of the tab order because
`visibility: hidden` removes them from it. `components/budget-progress.blade.php` is the one
definition of "$X of $Y budgeted through N months" and its bar: figures first, the qualifier
beneath in small type, the bar clamped at **both** ends. The category spotlight's own copy had
clamped at 100% only and painted a negative width for a net credit.
