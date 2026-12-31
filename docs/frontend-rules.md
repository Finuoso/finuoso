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
  (a bank provider's connect widget, Plaid Link, on the Accounts page) is admitted by its controller through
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
  `#txnCategory`'s `innerHTML`, so they follow the mode without knowing it exists. Every such
  `<select>`, and every one a script fills by copying, carries **`data-category-picker`** (the
  category search rule below); `CategorySearchTest` scans the templates for a picker without it.
- **Category search rule**: a marked picker opens a filter panel instead of the browser's list
  (`resources/js/category-search.js`). Every word typed must appear in an option's name or its
  optgroup label, so "housing" keeps the whole group. **The native `<select>` stays the real
  control.** The panel is drawn from the select's *current* options on every open, and a pick sets
  `select.value` and dispatches `input` and `change`, as a native pick does. **Why:** page scripts
  write to the select directly: the import previews' `fanOut` and `insertCategoryOption`, the
  `innerHTML` copies in bulk edit, splits and suggestion review, and the ledger row's autosave on
  `change`. A widget that replaces the control would need each of them taught to re-sync it.
  **Not:** Tom Select, sized and deferred once for that reason, and because it would also change
  the control's width, which the filter-width rule caps. Listeners are delegated from `document` on
  the capture phase, so a select added later needs no wiring. The panel mounts on the open
  `.modal` when there is one, because Bootstrap's focus trap pulls focus back from anything outside
  it, and otherwise on `<body>`, because the ledger's scroller would clip it. Its Escape stops
  propagating, so it shuts the panel and not the modal.
  **It stands down by itself**, leaving the event alone, so the browser's list opens:
  - when `FINUOSO_CATEGORY_SEARCH=false` (`config('finuoso.category_search')`, default on), which
    drops `data-category-search` from the app layout's `<body>`;
  - on a touch or pen tap, or a device whose primary pointer is coarse, where the phone's own
    picker beats a list half-hidden by the keyboard;
  - on a list under `MIN_OPTIONS` (12);
  - on a disabled select (the ledger row, while it saves);
  - once the tab has **tripped**: anything that throws while the panel opens or runs removes the
    panel, sets `sessionStorage` `finuoso-category-search-off`, and hands the same gesture to
    `select.showPicker()`, so the reader's click still opens a list. Every later open in that tab
    is native.

  Plain arrow keys on a focused select keep their native behaviour. Enter, Space, F4, Alt+Down and
  any printable key open the panel, and a printable key seeds the filter.
- **Modal form rule**: a Bootstrap modal posting a Blade form carries `data-modal-form` on its
  `<form class="modal-content">`, and `resources/js/modal-form.js` (wired once from `app.js`) takes
  the submit over: it posts the form's own body with `Accept: application/json` and `X-Modal-Form: 1`,
  so a rejection comes back as a 422 (`shouldRenderJsonWhen` in `bootstrap/app.php` — **no
  controller knows about any of this**) and is painted onto the fields of the **still-open modal**
  instead of reloading the page and discarding everything typed. Five things are load-bearing.
  The `submit` listener is **delegated from `document`**, never bound per form, so a page's own
  form-level handler (the needs page packs `#itemLink` into two hidden fields in one) has already
  run when `FormData` is read. Nothing is prevented ahead of the **browser's own constraint
  validation**: `submit` fires only once the form is valid, so no rule is reimplemented in JS, and
  pushing one into the markup (the insured picker's `required`) stops the round trip outright; the
  server rule stays the backstop. Success is still a **redirect, not a payload**:
  `App\Http\Middleware\RedirectAsJson` hands the target back as `{redirect: url}`, which keeps
  controllers on one shape (`redirect()->…->with('status', …)`) and leaves the flash **unspent** — a
  followed 302 burns it on a page nobody sees, and `redirect: 'manual'` cannot read the target. It is
  *appended* to the `web` group so it rewrites the response inside `StartSession`. The client
  navigates with `assign()` for a different page; for the **same document** it calls
  `replace(target)` **then** `reload()` when the target carries a fragment (a fragment change never
  loads, and `reload()` alone ignores the fragment), and a bare `reload()` otherwise, which restores
  the scroll position — a save from deep in the needs grid comes back where you were. Injected
  messages carry `.invalid-feedback.d-block`, because Bootstrap reveals that class only as a
  *sibling* of `.is-invalid` and every money field sits inside an `.input-group`; an error whose
  field is unmatched or collapsed goes to a summary alert atop the `.modal-body`.
  The top-of-page error alerts stay, as `<x-flash-errors>` (`FlashErrorsTest` fails on a
  hand-written copy), for the ordinary non-modal posts. `ModalFormTest` carries the roster of pages
  whose modals must keep the attribute. The AJAX modals are **not** candidates, since their success
  paths patch the DOM, but they share the *error* half: `apiFetch` throws an `ApiError` carrying
  `status`/`errors`/`message` (`resources/js/api.js`), and those modals call
  `applyFormErrors()`/`clearFormErrors()` through `window`, because the page scripts are inline
  modules Vite never sees. A form opting into `applyFormErrors` must clear its own marks when it
  reopens, since `modal-form.js`'s `show.bs.modal` listener only does that for `data-modal-form`.
  Only a **4xx** body may speak — a 500's message is a stack trace. Error copy states the failure
  and stops (*"This name already exists."*); no "try again".
- **Explain-modal rule**: the "show my math" dialog (`#explainModal`, rendered once by
  `layouts/app.blade.php` as `<x-explain-modal>`, filled by `resources/js/explain.js`) is
  **one dialog per page, not one per figure**, and its body is fetched when it opens. The server
  half and the design are `docs/explain-rules.md`; this is the browser's share.
  It is **not** a `data-modal-form`, since it posts nothing. **Fetched on open rather than rendered
  into the page**: a modal holds the retirement Overview's sliders still behind its backdrop, so
  that instant is the one at which a fetched answer is exactly what the reader is looking at;
  anything else means a second copy of the compose loop `RetirementAxis` and `retirement-chart.js`
  already keep in agreement.
  **Live handle positions are read off the page at open, never from the link's own data
  attributes** — `data-explain-params` holds the values the page *loaded* with.
  `data-explain-live="retirement"` opts a link in, and the names collected are the ones
  `RetirementController@simulation` validates, read from the hidden inputs that endpoint posts
  (`[data-curve-contribution]`, `[data-curve-spend]`). **Every node is built with
  `textContent`**: an insurance line item's name is user input and reaches this module.
  **A failure toasts rather than opening an empty dialog**, since a blank box cannot say whether
  the app broke. The **formula is always rendered**, with no switch: see "The arithmetic is always
  shown" in `docs/explain-rules.md` before reintroducing a toggle in any form.
  `initExplain()` returns a `destroy()` because both listeners are delegated from `document`,
  which outlives a jsdom test's DOM; `app.js` calls it once. `resources/js/explain.test.js` pins the
  parameter collection, the failure path, the escaping and the cache.
- **Page-module rule**: `app.js` publishes its `window.*` helpers **before** it calls any
  page-specific initialiser, and every initialiser owns ids that cannot collide with another page's.
  A throw during module evaluation **abandons the rest of the module**: `debt-advisor.js`, wired on
  every page, once found the insurance page's `#planModal`, threw, and left `apiFetch`,
  `applyFormErrors`, `showToast` and `releaseModalScrollLock` unassigned on an unrelated page. So
  the debt modal's ids are prefixed (`#debtPlanModal`, `#debtPlanForm`, …) and the assignments sit
  above the init block. A guard on the *right* element is still the first defense; the ordering
  means the next mistake breaks one page instead of all of them. `ModalFormTest` carries the id
  roster, so a rename is made there too.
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
  **has** a note opens a dismissible popover showing it, with an **Edit** button that goes on to
  wherever that icon already went. `resources/js/note-popover.js` (wired once from `app.js`) serves
  every site — `<x-note-badge>` on cards and table rows, the planner and needs-grid note buttons, and
  the ledger's Memo icon (`.note-btn`, whose Edit opens `#memoModal`). **Not:** a `title` tooltip,
  which is hover-only, so unreadable on a phone, and truncated on long notes. The contract is three
  attributes resolved at click time, so a repainted row needs no re-wiring: `data-note-popover`
  opts a `<button>` in, the text is `data-note` on the trigger *or the nearest ancestor carrying it*,
  and `data-note-edit` is a selector for the element Edit clicks — **absent means "click me
  again"**, with a one-shot pass-through flag, so pages' own handlers open their editors unmodified.
  Six things are load-bearing. **Empty text falls straight through**, so a trigger carries the
  attribute unconditionally while "Add a note" stays one click. The listener is on `document` in the
  **capture** phase, the one inversion of the bubble convention: the pages delegate from something
  closer (`#categoryTable`, `.insurance-grid tbody`), so only capturing can still claim the click.
  `trigger: 'manual'`, **not** Bootstrap's `trigger: 'focus'` — pressing Edit blurs the trigger and a
  focus popover vanishes before the click lands; dismissal is therefore ours (outside click, Escape,
  `show.bs.modal`, `pagehide`). `container: 'body'`, because grid triggers sit inside a clipping
  `.table-responsive`, and body containment keeps it un-scaled in a zoomed grid. `content` is a
  **function returning a fresh element**, evaluated per show, and the note is written with
  `textContent`, which is what makes `sanitize: false` safe. And **a note never sits in a
  trigger's `title`** — Bootstrap moves `title` into the popover's header; triggers are named by
  `aria-label`, and the module strips any stray `title`. The needs grid's badge sits **outside**
  `.item-name-btn` (nested buttons are invalid), in an `.item-name-cell` flex span rather than a
  flexed cell, which must stay a table-cell for the frozen column.
  Deliberately excluded: the planner's `.note-preview` in `.detail-col`, and the ledger's
  `.memo-preview` at `≥xl`, which already show the note; clicking either goes straight to its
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
  over an open popover only repeats it. A cell without the button keeps the `title`. And because
  the note popover claims its click in the capture phase and stops it, "one open at a time" across the two kinds is kept by closing on any
  other popover's `show.bs.popover`, which still reaches the document.
- **Account-number rule**: the app offers **no field for an account number anywhere**, and that is a
  policy rather than an omission — bank sync brokers the connection through a third party and
  still stores none (`docs/bank-sync-rules.md`). `resources/js/account-number-hint.js` is the guardrail for the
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
- **Money-cell rule**: `resources/js/money-cell.js` (`createMoneyCells`) owns the debounce → save →
  toast loop for every inline money grid — debounced `input`, flush on blur, Enter to commit and
  advance, Escape to revert, a numeric no-op check so reformatting costs no request, and one
  refcounted `createAutosaveIndicator()` per page. Callers supply `save`/`onResult` and a `blank`
  policy: `'revert'` (budget planner) or `'null'` (tracking's delete rule). The insurance grid
  still hand-rolls its own copy. The ledger's `.category-select` is a **deliberately lighter
  sibling**: a `<select>` has no debounce, blur, Enter/Escape or formatting question, just `change`
  and revert-on-failure, so it follows the ledger's `.cleared-toggle` handler instead.
  **The indicator speaks for the *save*, never for the repaint**: `onResult` runs through a
  `repaint()` wrapper, so a throw in a caller's callback is logged (`console.error`) and the save
  still reports success — the data did land, and claiming otherwise invites a retype. And **every
  `end()` must carry `{ failed }`**: the flag defaults to `false`, so an omitted one toasts "All
  changes saved" over a rejected request.
  **A repaint never rewrites the text of a cell that still has focus.** The debounce fires
  mid-entry, so a pause after "8" saves 8. The worksheet's `onResult` used to write the server's
  "8.00" back into the box the reader was still typing in. The next digit then made "8.000",
  which `cleanMoneyValue()` clamps to two decimals, so every digit typed after that was lost.
  `repaint()` therefore puts back the typed text and caret after `onResult` runs, and the rest of
  the repaint (totals, tints) still lands. **Not:** a guard in each caller. The planner had one
  and the worksheet and giving grid did not. A read-only cell is exempt, since the planner
  rewrites a row it has just itemized.
  **One cell never has two saves on the wire at once**, guarded by a tracked in-flight value rather
  than the `saved` baseline, which only moves when the response lands. Re-entry mid-flight is the
  normal case: **Enter commits and moves focus, moving focus fires blur, and blur commits again**.
  Unguarded, that put two identical writes on the wire for every Enter, and in dev they raced
  SQLite's single writer into a 500 that toasted failure over saved data.
  A genuinely **newer** value committed mid-flight is **queued as a value** (`queued` in `attach()`)
  and sent when the save on the wire lands, the newest replacing an older queued one. The queue
  holds the *value* and never re-reads the box: while the cell is unfocused the caller's repaint
  owns it and has already written the value that just landed. A response a queued value is about to
  supersede **does not repaint**, or the stale figure flashes into the box. Mid-flight, a commit is
  measured against what the server *will* hold (`queued ?? inFlightValue`), not `saved`, so
  retyping the original value writes it back; a failed first save still sends the queued one.
  `resources/js/money-cell.test.js` pins all of it.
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
  beside `.zoomable-grid` (the worksheet, the report, the needs analysis and the tracking import
  preview; not the debt payoff schedule, a capped-height box whose plain sticky `thead` pins against
  its own scroller — see `debts/partials/_schedule.blade.php`). It keeps the column headings on
  screen, parked under the navbar, via a **copy** of the `thead` in its own fixed-position table
  (`.grid-head-clone`), shown only while the real one is out of view. The real header keeps the
  semantics; the copy is `aria-hidden` and `pointer-events: none`.
  **Not:** `position: sticky` on the real `thead`, which cannot work — `.table-responsive` is
  `overflow-x: auto`, the spec computes the other axis to `auto` too, and the header pins to the
  table's own scrollport, riding off the screen with it. **Not:** capping the scroller's height,
  which stops the chrome above from scrolling away and spends the screen the headings were meant to
  save. **Not:** dropping `overflow` to `visible` when the table fits, which works only on screens
  that do not need it.
  Details that matter: the park offset is the navbar's **measured** `getBoundingClientRect().bottom`,
  never a hardcoded 3.5rem (a taller navbar would hide the copy behind it, z-index 1030 vs 1020), and
  0 when the navbar is static. The copy carries the grid's `zoom`, so lengths written to it are in
  *its* pixels and device measurements are divided back out, while `offsetWidth` and `scrollLeft` are
  already local. `table-layout: fixed` plus per-column widths copied from the real cells stops the
  copy renegotiating widths, and it draws its own border and shadow, since `border-collapse` leaves
  them with the original table.
  The horizontal half is `bar.scrollLeft = grid.scrollLeft` — the copy is **scrolled**, never moved
  with a `transform`. `.grid-head-clone` is `overflow: hidden`, still a scrollport, so the copied
  `.sticky-col` heading pins at the left edge as the real one does; a transform would slide it away
  and leave every other heading a frozen-column-width out of line with its data.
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
- **Ledger columns rule**: the ledger's problem is column *count* rather than container width —
  auto-sized text columns let the browser starve Payee (the one column anybody scans) to feed Memo.
  It therefore drops columns, cheapest-per-pixel last, so **every tier fits with no horizontal
  scroll**: `<576` Date (`n/j/y`) · Payee (its category and any memo icon on a line beneath) · Amount
  · icon actions; `≥576` + Balance, ✓ and Memo (icon); `≥768` + Category and the full `M j, Y` date;
  `≥992` Amount splits into Debit/Credit. Memo is an icon (`.note-btn`) from 576px and trades up to an
  ellipsis-truncated `.memo-preview` at `≥xl`, the one tier driven by *want* rather than need.
  The page takes `.container-columns` (the wide-grid rule): full-bleed below `lg` buys Category back
  and roughly doubles Payee, and above `lg` it is `.container` exactly, since a wider box would only
  stretch Payee. Three things about the ladder. Every step is a `d-none d-*-table-cell` pair that
  must stay matched between `<th>` and `<td>` — a mismatch shifts every cell and still renders, so
  `LedgerTest` pins the counts. Debit/Credit merges at **lg**, because 768–991px is where `.container`
  caps at 720. And Balance is the last to go and only in portrait, since the page header carries this
  account's balance in large type. `.payee-col`'s `min-width: 9rem` is the floor; the last 20px comes
  off type and button padding in `down(sm)`, safe here because the only field is a checkbox.
  **Below sm, Cleared and Memo give up their columns too**, measured: at 375px the table still
  scrolled by ~80px. With both gone, an 8rem Payee floor and 0.3rem action padding, it fits at 360,
  375 and 390px with nothing spare at 360 — re-measure before adding to this tier. A note that exists
  is an info-tinted icon at the end of the payee's subline (`.ledger-subline-memo`), opening the same
  popover with Edit naming the row's own Edit button. It is deliberately **not** a second `.note-btn`:
  the memo dialog finds its icon by `.note-btn[data-id]`. Cleared is set from bulk edit's **Mark**.
  **A dropped column's fact may come back as a subline inside a column that stays.** Below md the
  payee cell carries `.ledger-subline` (`d-md-none`) naming the category, *Uncategorized* in the
  warning tint, or `Split · N categories`, and a transfer's category or *Add category* (nothing when the other side holds it); it adds no cell. It
  is **line-clamped, never `nowrap`**, since a nowrap line's min-content is the whole string. And it
  is a **doorway rather than a second picker**: a tap opens the bulk category dialog for that row (the
  bulk-edit rule), a split opens the split editor, and a transfer opens its own Edit on the picker — an inline `<select>` would be another
  category-options render per row, which `CategoryOptionsTest` counts.
  **A long name is one line with an ellipsis, and its full text is the element's `title`**, the
  planner's `.category-name` pattern. `.ledger-clip` does it for the payee and a transfer's category;
  the split summary, the memo preview and the subline clamp themselves and carry the `title` too. A
  transfer's says the payee and then the other account. `.ledger-clip` adds `word-break: break-all`,
  since one unbroken web address or reference number set the column's narrowest width and scrolled the
  table at every size (538px, measured), and a `max-width`, since a clamped box still asks for its
  full length and took it from Category. A phone has no hover: the row's Edit shows the whole payee.
- **Table-stack rule**: a table with no `table-layout: fixed` is never narrower than the sum of
  its columns' *narrowest* widths, so one cell that cannot wrap — a `text-nowrap` row of buttons, a
  `min-width` figure cell, a `<select>` sized to its widest option — sets that sum on its own. On a
  phone the table then scrolls sideways and every prose column is cut to one word per line.
  `.table-stack` in `app.scss` is the fix, below **md** rather than sm because 576–767px is every
  phone in landscape (the wide-grid rule's seam): each row becomes a wrapping flex row of full-width
  cells, the heading row is visually hidden, a `data-label` on a cell restores the one heading its
  meaning depends on, `.stack-actions` lets its buttons wrap (one-button forms are `display:
  contents`), a `.stack-lead` cell (a row's confirm checkbox) keeps its place beside the next cell,
  and `.stack-half` gives a labelled figure half a line, so six figures read as three pairs. A row's
  `<th scope="row">` stacks as its first line. `.table-stack-lg` is the same below lg, for a table
  with more columns than a tablet's 720px holds (the retirement account list). Both are one mixin,
  `table-stack-rows`. Grep `table-stack` for where it is used; the way to find the next one is a crawl
  measuring every page at 375 and 667px.
  A stacked table drops any column ladder it had, since stacking puts those columns back. **A script
  repainting a stacked cell toggles its classes, never assigns `className`** — the course comparison
  once lost `.stack-half` to `retirement-chart.js` on every slider move. Three more things. **One copy
  of the markup**, restyled — not a card list beside the table, which would be content that can drift.
  **A width that needs releasing is a class, not a `style` attribute**, since a stacked row has to let
  go of it. And it is **not for a scanning grid**: the ledger answers the same pressure with its column
  ladder and sublines, the ledger import preview caps its one wide `<select>` at 10rem below md (the
  filter width rule's cap), and Where to Focus keeps its columns. Rows that are plain flex rather than
  tables (Security's passkeys, linked accounts, connected apps, sessions) take `flex-wrap gap-2`.
- **Ledger footer rule**: **Add Transaction lives in the card footer**, right-aligned, sharing the
  row with the pagination links. Rows read newest-first down the page, so the foot of the list is
  where you are when you decide to add one, and the header gets its whole row back for the filter
  bar. `links()` renders nothing on a single page, so the empty div leaves the button at the right
  edge. Import and Export buttons are labeled **Import** / **Export** app-wide, never "Import CSV":
  the format is the file picker's business, and these are the tightest rows in the app.
- **Accounts menu rule**: the navbar's Accounts menu lists each account above **Manage Accounts**,
  for one-click ledger access. `Account::inMenu()` (visible + active + `show_in_menu`) is the one
  definition of that list, fed to `partials/nav` by a view composer in `AppServiceProvider` so no
  controller has to pass it. `accounts.show_in_menu` defaults on and is a checkbox beside Active in
  the Edit Account modal; a *closed* account leaves the menu regardless, as it leaves the ledger
  switcher. **Not:** honouring `show_in_menu` in the ledger's own switcher. Hiding an account from
  the navbar is decluttering, not a second Accounts-off toggle, and the switcher is how you reach
  the ones you hid.
- **List order rule**: a list the reader puts in order is **dragged by its handle, or moved with the up
  and down arrow keys on it**, and saved whole. `resources/js/reorder-list.js` runs every list that
  needs nothing else from a drag: mark the rows' parent `data-reorder-url`, each movable row
  `data-reorder-id`, and give it an `<x-drag-handle>`; the module's header is the full contract. The
  server half is `App\Http\Controllers\Concerns\SavesListOrder`, which takes exactly the rows the page
  drew or refuses, and writes without touching `updated_at`, since moving a row is not an edit of it and
  several nudges read that column. The planner, the dashboard and the insurance needs grid keep their own
  Sortable setup (groups, an edit mode, one list per section), and the last two share the trait.
  - **Accounts** (`accounts.sort_order`, `Account::scopeOrdered()`): null is "never placed" and goes last,
    A–Z. So every menu, picker and API list is alphabetical until the first drag and follows the reader's
    order after it. A new list of accounts uses `ordered()`, never `orderBy('name')`. Closing an account
    clears its place, which keeps closed ones below the open ones everywhere.
  - **A list drawn twice on one page** names its copy with `data-reorder-mirror`, so the navbar menu
    moves with the row that was dragged instead of waiting for the next page.
  - **The handle is a `<span role="button">`.** **Not:** a `<button>`, which Firefox will not start a drag
    from.
  - **Before making a list draggable, check what reads its order.** `health_care_needs.sort_order` is the
    order claims are run in, so moving a row would change what a plan costs. Debts (highest APR first)
    and savings goals (soonest first) have an order that says something, and stay sorted by it.
- **Column sort rule**: `<x-sort-th>` in a `table[data-sortable]` sorts the rows in the browser
  (`resources/js/sortable-table.js`), on a short list and only for a column of plain values: a column of
  fields gets a plain `<th>`. The sort is **never saved**, so a reload opens on the list's own order. While
  one is on, the table is `.is-sorted`: handles hide (`visibility`, so no column shifts), dragging and the
  arrow keys stand down, and `<x-sort-restore>` in the card header offers *Back to my order*, or *Original
  order* on a list the reader cannot drag. **Why it stands down:** a drop would save the sorted order over
  the reader's own. A stacked table hides its headings, so a phone gets the handles only. **Not:** the
  ledger, which is paginated, so the browser holds one page of it.
- **Toolbar collapse rule**: a toolbar that runs out of room **moves** its controls into a menu
  rather than wrapping them onto a second row or deleting them. Wrapping makes the header *taller*
  exactly when the screen is smallest, and deleting left the ledger's Import and Export unreachable
  below `md`. `<x-toolbar-actions>` (`resources/views/components/toolbar-actions.blade.php`) takes a
  list of `['label' => …, 'href' | 'modal' => …]` (or neither, for a plain button) and a `collapse`
  breakpoint, and renders **each action twice** — an inline `.btn` carrying `d-none d-{bp}-inline-block`,
  and a `.dropdown-item` in a `.dropdown` carrying `d-{bp}-none`. CSS cannot move a DOM node, so
  rendering both *is* collapsing (the ledger Date column's trick). **Not:** a module that measures
  the row and moves the overflow, which paints once at the wrong layout and cannot be tested in jsdom.
  Five things. The breakpoint is a **prop**, reaching both halves, because a pair at two breakpoints
  leaves widths showing both or neither. It is **measured, not chosen** — the ledger's is `md` because
  at 992–1199 the header has 902px, and the bar plus two inline buttons leaves 165px against a 159px
  readout. Whether an action appears at all is the **caller's** business (the ledger's Export is
  behind a has-rows check), so there is no `when` key and no menu entry naming a modal the page did not
  render. Every action exists twice, so **a page script must never reach one by `id`** —
  `data-toolbar-action="<label>"` is on both copies, and is what `LedgerTest`/`ToolbarActionsTest`
  use to assert the pair stayed matched. And the toggle carries no `.dropdown-toggle`; the ⋯ is
  already the affordance. The row's yielding child takes `.toolbar-shrink`, whose `flex: 1 1 0`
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
- **Ledger filter ladder rule**: the filter bar sheds **one control per breakpoint** rather than
  wrapping or vanishing wholesale, and `App\Support\LedgerFilterLadder` is the single declaration of
  which *unset* fields a given width can still afford to draw. What renders on the bar, before any
  field is active:

  | width | on the bar |
  |---|---|
  | ≥xl | from · to · category · search |
  | lg | from · to · category |
  | md | category |
  | <md | *(nothing — the bar is a button)* |

  Status never appears there (`ALWAYS_HIDDEN`). Neither does **review** (synced rows with no category
  yet, `Transaction::scopeNeedsCategory()`): a checkbox in the modal, usually set by the header's
  "N need a category" link, and carried as a hidden input where bank sync is off.
  **A field's own bar control disappears the moment it is active, at every width.** Otherwise a reader
  could change an active filter's `<select>` on the bar and the page would *look* filtered to it with
  nothing posted. Changing an active filter goes through `#ledgerFilterModal`, which always draws every
  field. `ledger/partials/_filter-fields.blade.php` computes this per field off `$filters`; `from`/`to`
  count as one field, as they are one chip.
  Four things are load-bearing. **Cutting a control is not cutting a filter**: every field is rendered
  into *both* forms at every width, hidden ones with `d-none`, and a display:none field still posts, so
  a filter the width cannot afford keeps its value on the next submit. Never render only the visible
  fields; the hidden ones would silently reset. **Status is off the bar at every width**, because it is
  a mode set once and left, not worth the ~130px it costs on the tightest row in the app — which is also
  why the funnel button into the modal carries no breakpoint. **The bar's class and the collapsed
  button's are complements drawn from one method** (`barClass()`/`collapsedClass()`); written
  separately they once drifted a breakpoint apart and left 576–767px with neither. And **search is cut
  first**: it is the field you arrive at meaning to type a sentence, which suits a dialog, and it is the
  widest control — cutting it first pays for Import/Export keeping their inline reach down to md.
- **Ledger filter chip rule**: every active filter is listed as its own clearable chip
  (`App\Support\LedgerFilter::chips()`), unconditionally — not gated by width, and not folded into one
  sentence. A chip's clear link is `queryParamsWithout()` its own fields, so it drops exactly that
  filter; from/to are one chip, as `describe()` phrases the range as one clause. The row lives on its
  own line under the toolbar (`w-100` inside `.card-header`'s `flex-wrap`), **not** in the `nowrap` bar
  row, since four filters can be active at once. Chip wording reuses `describe($categories, $fields)`
  per group, the method the Export modal's "Current filter" line calls, so the two cannot disagree.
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
  which is what makes every rung of the ladder safe **and** is the one place to change an active
  filter's value. The fields are **one partial rendered twice**
  (`ledger/partials/_filter-fields.blade.php`, `$stacked` picking labels-vs-`aria-label` and
  `$idPrefix` keeping the two sets of ids apart — a shared `name` across two `<form>`s is fine, a
  shared `id` is not), because a filter wired to only one form would work at one width and vanish at
  another; `LedgerTest` drives its assertion off `LedgerFilter::rules()` and `LedgerFilterLadderTest`
  off the ladder for the same reason. It is **not** a `data-modal-form`: it is a GET form whose job is
  to navigate. Nothing releases the scroll lock before it submits, since the navigation lands at the
  top anyway and the `pagehide` backstop clears the lock. Its summary is
  `LedgerFilter::describe($categories, $only)`: passing nothing describes the lot and says
  "Everything" when nothing is set; passing the hidden fields describes only those and returns
  **empty** when none of them is set, since "Everything" would be a claim about the whole filter.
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
- **Ledger bulk-edit rule**: selecting rows is a **mode you enter and leave**, so it is a class on
  `#ledgerCard` rather than a `ViewPreference` key, which would greet a reader next week with a
  checkbox column they asked for once (it joins that rule's exclusions). The entry point is a
  plain-button `<x-toolbar-actions>` action behind the same has-rows check as Export, collapsing into
  the ⋯ menu with it, so the tightest row in the app pays nothing.
  **Both columns are always in the markup** and `.bulk-mode` picks between them — `.bulk-col` shown,
  `.row-actions` hidden — so entering the mode is a class flip that cannot lose the filter, the page or
  the scroll position, and because the two **trade one for one**, no tier of the column ladder gives
  anything up. Neither carries a `d-*-table-cell` class; `LedgerTest` counts both pairs.
  **The bulk bar is its own strip between the card header and the table**, never in the header, whose
  row is measured to the pixel. It is **sticky** at the measured `--navbar-height` and
  `.sticky-year-nav`'s z-index, because a bulk edit is something you scroll *down* to do; it has an
  opaque background of its own, since `.card-body` is transparent.
  **The category picker is cloned from `#txnCategory`, never rendered** — a fourth
  `<x-category-options>` breaks `CategoryOptionsTest` — and the action disables itself if the source is
  missing. The same dialog carries the "From now on" rule tick, which `resources/js/ledger-rules.js`
  owns and `ledger-bulk.js` only hands the selection and asks for a payload; its rules are the
  ledger-rule rule in `docs/csv-import-rules.md`, and so are those of the edit dialog's rule section,
  whose fields (`ledger/partials/_rule-fields.blade.php`) the two dialogs share.
  A write **reloads rather than patches**: balances, totals, the filter summary and the row set all
  move, and the row handlers are bound per element at load. The success message is stashed in
  `sessionStorage` and flushed by `flushBulkMessage()` on the page that comes back, and **the mode
  rides across on the same one-shot note** — read once and spent, so it survives exactly this reload
  and not the tab. Without it the bar vanishes and the restored scroll is off by its height. The
  selection is cleared; only the mode carries. The module stays **in flight after a success**, since a
  second batch fired into a reloading page is a write nobody sees. A *rejected* batch keeps the mode,
  the selection and the scroll lock, since the modal is still open for the retry.
  **That reload releases the modal scroll lock first.** This module reloads without `modal-form.js`'s
  `navigate()`, so it has to: a locked page reports `scrollY` as 0, and the ledger came back at the
  top, above fifty rows the reader had not touched (the scroll-lock rule). `ledger-bulk.test.js`
  asserts the **ordering**, since release-after-reload reads as correct in a diff.
  **Every row control carries `autocomplete="off"`** — the category picker, the cleared toggle and
  both bulk checkboxes — because a browser restores form controls on a reload of the same history
  entry, and every `.category-select` came back on the category the batch had just replaced.
  `LedgerTest` pins all four.
  **The category dialog has a one-row entry** that is not the mode: below md a row's category subline
  (the ledger columns rule) opens `#bulkCategoryModal` with that row's id standing in for the
  selection. `ledger-bulk.test.js` pins that it posts that one id whatever is ticked, is ignored while
  the mode is on (the subline is `pointer-events: none` there), and does **not** set the mode-carry
  note. The dialog's `hidden` event hands it back to the selection.
  The server half is the bulk-edit rule in `docs/architecture.md`.
- **Ledger export rule**: Export's modal is `#ledgerExportModal` (prefixed ids, per the
  page-module rule) and is likewise not a `data-modal-form` — a file download is neither a redirect
  nor JSON, the same exemption the budget report's Export modal takes. Its button *and* its modal
  are behind the has-rows check, which is why `initLedgerExport()` guards rather than assuming, and
  why the `<x-toolbar-actions>` action list is built with `array_filter` rather than written out:
  an empty ledger must not name a modal that was never rendered.
- **Ledger transfer link and inline category rule**: a transfer's Payee is a link to the peer
  account's ledger, at `?highlight={peerId}` plus a `#txn-{peerId}` anchor, with a small muted `⇆` as
  the only flag. Its title is *Transfer to/from* the other account's current name, since the payee may
  be a bank's words or the reader's. **Not:** a Category badge, which only repeated the payee. `LedgerController::index()` resolves which page the target row is on (50 per page)
  by counting newer rows in that account's unfiltered set, since the link is always a fresh navigation;
  `highlight` is kept **out of** `$filters` so it never trips `$filtered` or the Clear link. The page's
  inline script scrolls the row into view and flashes it via `.row-highlight` (themed off
  `--bs-warning-bg-subtle`). The Category cell is a live `<x-category-options>` `<select>`
  (`.category-select`) for every editable leg, saving on `change` to `PUT /transactions/{id}/category`
  and reverting on failure (the money-cell rule says why it is not built on `money-cell.js`). A
  transfer gets no picker: a quiet *Add category*, or the category's name, opens its Edit dialog on the
  picker (`data-transfer-category`), and the side that does not hold it draws a `—`. The dialog keeps the
  picker behind the same link. `ledger-transfers.js` owns what the dialog shows and locks for a transfer;
  the rules are in `docs/transfer-rules.md`. **The amount is `readOnly`, never `disabled`**, when a bank
  recorded it, since a disabled field is not posted and the server compares it.
- **Split editor rule**: splitting a transaction happens **inside `#transactionModal`**, in the
  Category slot — a **Split** button beside the picker (Add *and* Edit), and a row already split
  opens straight into the editor. `resources/js/ledger-splits.js` owns the slot; the row's
  "— Split —" option and `.split-summary` link open the same modal with that row's Edit button as
  `relatedTarget` and `data-open-split` set. **Not:** a separate split modal reached by a handoff,
  which left no way back to the edit form. The rows are plain fields of the form — `split_mode` plus
  `splits[n][id|category_id|amount]` — posted with the transaction and written with it in one
  `DB::transaction` (`TransactionController` + `App\Services\TransactionSplitWriter`), so Cancel
  writes nothing.
  Six things are load-bearing. **`transactions.category_id` is dormant, not absent**, while split rows
  exist — splitting never writes it and un-splitting brings it back — so in split mode `#txnCategory`
  is **disabled** and the server unsets `category_id` anyway. **`#txnCategory` is hidden, never
  removed** (its wrapper `#txnCategoryField` carries the `d-none`), because the split rows and
  `ledger-bulk.js`'s `seedCategoryPicker()` clone its `innerHTML`; another `<x-category-options>`
  would break `CategoryOptionsTest`'s exact count. **`split_mode` has three states on the server, and
  absent is not `0`**: `1` replaces the rows with the posted set, `0` is an explicit un-split ("Remove
  split"), and *absent* — a stale form, a hand-rolled post — leaves the split alone, dropping
  `category_id` and refusing an amount edited below the allocated total. **The rows are judged as a
  final set against the amount posted beside them**, never the stored one, so editing the amount and
  the split in one save just works; over-allocation is refused (keyed `splits`, landing in the modal's
  summary alert) and the live "Over by" readout says so first. **A row with no amount loses its
  `name`s rather than being disabled**, so it is not posted and can still be typed into, and **row
  indexes only grow within a sitting**, so an error keyed `splits.3.amount` lands on the right row.
  And the module's `show.bs.modal` handler **reads the trigger's dataset, never a form field**:
  `app.js` binds first, so the form still holds the previous row — which is also why the picker's
  value is set by the module alone. The Edit button carries the rows as `data-splits` JSON. The row's
  summary sentence is `Transaction::splitSummarySentence()`. **On a deposit the editor offers *Break down
  paycheck*** (not on a liability): the first row becomes gross pay, read-only and worked out from the
  deposit, and the lines marked as taken out of a paycheck are offered blank (`data-payroll-categories`). A
  stored negative row is what reopens a split that way (the paycheck rule in
  `docs/budget-planner-rules.md`). `ledger-splits.test.js` pins the posted
  names, the three open paths, the paycheck and the readout; `TransactionSplitTest` pins the three server states.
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
  squeezed to one word a line. Six parts, in `app.scss` beside `.page-header` unless one names its file:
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
  - **A message's buttons sit beside its text up to three lines, and beneath it past that**
    (`resources/js/message-layout.js`, `data-message-layout`): the guidance banner, a carried nudge and
    the sign-in card. The buttons cannot shrink, so on a tablet or a narrow window the text was a thin
    bar beside them. The lines are always counted as they fall side by side, and counted again when the
    width changes. **Not:** a breakpoint, since the width at which the text runs long depends on the
    message.
  - **A short link that ends its text as the call to action is `.text-nowrap`**: "Nothing tracked
    for 2026 yet. Open the worksheet" broke as *Open* / *the worksheet* in a dashboard card, which
    reads as two things. It applies to a link that *is* the next move (*Add past years*, *Turn
    them back on*, *Review them*), not to one the sentence carries on through (*Analyze it first*
    to see…), which wraps like any other words, and not to a label too long for a 320px line.
    A trailing full stop needs nothing, since there is no break between it and the link.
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
  rows its margin already had, because its spend slider is sized to the plot. Axis ticks are thinned
  by `packTicks()` in the same file, which drops a label that does not fit and never moves one off
  its place on the axis. Below 560px the retirement chart names its marks in a key under the plot
  (`docs/retirement-rules.md`, "Chart details").
  `viz.test.js`, `retirement-chart.test.js` and `payment-curve.test.js` pin it.

- **Range-input rule**: the app has **four** `<input type="range">`s; three share one contract and
  the fourth is the stated exception. The health Overview's `#healthCurveReach` picks a zoom level
  rather than pointing at a curve, so it is **index-based** over the server's ladder of round reaches
  (`HealthCostCurve::reaches()`); its `max`/`value` are still server-rendered and its
  `aria-valuetext` still names the dollars. The other three sit on a curve's own axis: the offer
  analyzer's `#paymentSlider` (`resources/js/payment-curve.js`), where the contract was written, and
  `/retirement`'s `#contributionSlider` and `#spendSlider` (`resources/js/retirement-chart.js`).
  Each one's `min`/`max`/`value` is **server-rendered**, so the handle is in place before the module
  runs. Four things are load-bearing. It is **value-based, not index-based**, because the chart's x
  axis is linear in dollars while the sampled grid is not evenly spaced (printed figures are inserted
  as exact samples); every `input` **snaps to the nearest sampled point and writes that back**, so
  every printed figure is a real simulation. Arrow keys are handled **manually and move by one
  sample**, not by the one-dollar `step`. `aria-valuetext` is rewritten on every change, or a screen
  reader announces a bare number. And the `aria-live` readout is **debounced ~400ms** while everything
  else updates immediately, so a drag announces once — which is why that paragraph **must not name the
  payment**: it would disagree with the live impact row above it until the debounce caught up. It
  names only which pool pays: **one headroom, always that of the pool the payment is currently in** —
  the debt budget's remainder below the budget ceiling, unallocated income before savings above it.
  With no savings goals `tierAt()` returns `Unfunded` rather than `Savings` above the funded ceiling,
  so the sentence checks `capacity.savings` before promising savings next.
  `resources/js/payment-curve.test.js` pins every tier's copy. There is deliberately **no transition
  or animation**, so `prefers-reduced-motion` has nothing to honour; a comment in the file says so.
  The retirement sliders add their own mechanics — the funding bands on the contribution track, the
  half-thumb inset, measured marker packing, the four-event contract and the live "makes the money
  last" ticks with their shaded regions. All of it is in `docs/retirement-rules.md` (the
  model-commit rule, the retirement-axis rule and its funding-bands rule);
  `resources/js/retirement-chart.test.js` pins the chip and the key.

## Page layout

- **Wide-grid rule**: `<main>` in `layouts/app.blade.php` is the one place page width is decided,
  and `@yield('main-class', 'container')` is how a page opts out rather than a second place that
  caps. Three ceilings, all on `container-fluid` so the gutters stay Bootstrap's:
  `.container-grid` (1800px) for a page that is a grid and little else (worksheet, import preview);
  `.container-cards` (1400px) for a grid sharing its width with cards that do not want it (the
  insurance tabs, the budget report); and `.container-columns` for a table constrained by column
  *count* (the ledger): full viewport below `lg`, then `.container`'s own 960/1140/1320, because past
  that a wider box only stretches the auto-sized text columns. None is fully fluid: past ~1800px the
  worksheet's nineteen columns stop being a table. Below 1400px the first two are both the viewport,
  which is where the reclaimed space matters. The phone rules are **two** blocks and the seam
  matters: `down(md)` caps the pinned column and takes the worksheet input to its 72px floor,
  because 576–767px is every phone in *landscape*; `down(sm)` holds everything that comes off the
  *type*, because iOS Safari zooms the page when a focused field renders under 16px and never zooms
  back out. A short-landscape block (`orientation: landscape` + `max-height: 500px`) unpins the
  navbar rather than shrinking it: its height, the logo box, `body`'s padding-top and
  `.scroll-anchor` are four constants tuned against each other, and static reclaims all 72px
  instead of 22.
- **Page header rule**: every page opens with `<x-page-header title lead>`
  (`resources/views/components/page-header.blade.php`). `.page-header` in `app.scss` owns both gaps,
  `margin-top: 1rem` above the title and `h1 { margin-bottom: 0.25rem }` between title and lead;
  `body`'s `padding-top: 4.5rem` already clears the fixed navbar. Pass a lead containing markup
  through the **slot**, since the prop is escaped. The three headers that are not this component
  (the ledger's account switcher, the settings shell, `<x-year-nav>`) hard-code the same `1rem`, so
  every page opens at the same height. **Not:** a hand-written `<div class="text-center mt-5">`,
  which was copied into a dozen views and drifted three ways.
- **Footer rule**: both layouts close with `partials/footer.blade.php`, one muted centered line,
  `© <year> Finuoso Labs, LLC. · Source Code`, over the configured `about.links`. That line names
  the *software's* copyright holder, the same on every install; who runs *this* instance is
  `about.operator_name` (`FINUOSO_OPERATOR_NAME`), which the legal pages name. **Source Code** is
  the AGPL's section 13 offer, so it is on every page, signed in or not, and names the running
  version's source rather than the repository: `App\Support\SourceCode` answers with
  `FINUOSO_SOURCE_URL` (an operator running changed code, whose source is not upstream's), else the
  tag or commit `release.yml` bakes into the image as `FINUOSO_SOURCE_REF`, else the `v<version>`
  tag. Every Markdown mail carries the same line, through the framework's `message` layout
  published to `resources/views/vendor/mail/` for that alone. **Not:** "All rights reserved", which
  the AGPL makes untrue; nor "Free software under the GNU AGPL", the line before this one, which read
  as a statement about what the hosted service costs. The license notice itself (license, no
  warranty, the full text) is About's License card. It exists as spacing: pages used to end flush against the viewport, which reads as cut off,
  and `.app-footer`'s `padding: 3rem 0 1.5rem` is that air. Links are `array_filter`ed on a
  non-empty URL, as the About page does it, so an unconfigured link renders as nothing. `body` is a
  flex column with `body > main` growing, set **in `app.scss`, not as utility classes on the
  layouts**, since `<main>`'s class attribute is where page width is decided and page tests read it
  literally; a page too short to scroll still puts the footer at the foot of the viewport. Short
  landscape halves the padding. `FooterTest` pins both layouts, `MailDeliveryTest` the mail footer. **Not:** a margin on `<main>`, which
  is invisible inside a `container-fluid` grid page; nor the guest layout's `min-vh-100` row, which
  pushed the footer below the fold, so that layout centers on `h-100`.

## Dashboard widget empty states

The dashboard is `dashboard_widgets` rows (type key, JSON `settings`, `sort_order`); a widget type
is a class, a partial and a `WidgetRegistry` line (`docs/routes.md`).

- **The defaults are seeded once**, on the first visit, marked by `user_settings.dashboard_seeded_at`.
  An emptied dashboard stays empty and shows `#dashboardEmpty` (Add widget / Restore defaults),
  outside edit mode only, where the header already carries both. **Not:** reseeding on the next
  visit, which undid a deliberate act. Edit mode enables add (a modal with a per-type picker), remove,
  SortableJS drag-reorder and Restore defaults behind a `data-confirm`.
- **Removing a widget is remembered** (`user_settings.removed_widgets`), so guidance never suggests one
  the reader took off: the widget-suggestion rule in `docs/guidance-framework.md`.
- **`#dashboardHint` is a tip tile, not a widget type** — a `WidgetRegistry::TYPES` key can never be
  removed, and a tip should be able to go — and not `.dashboard-widget` either, so it is neither
  draggable nor in the order payload. Its × shows only in edit mode, and any add, remove, reorder or
  change removes it as the server records the dismissal.
- **A configurable widget** (the spotlights) carries `data-widget-type` and `data-widget-subject` on
  its frame and a **Change** button in edit mode. `#configureWidgetModal` copies its choices from the
  add modal's picker for that type, so the two lists cannot disagree, and the rendered answer replaces
  the card where it stands. A spotlight whose subject is deleted or finished passes `choose` to
  `_empty` and offers the same picker as *Choose another*, outside edit mode too, since it is the fix
  the card is offering.
- **Every "nothing here yet" state goes through `dashboard/widgets/_empty.blade.php`**, which renders
  **its own `card-body`** so it can be the flex container that centers in it (`.card` is a flex column
  and `.card-body` is `flex: 1 1 auto`, filling the height `h-100` gave the card). Each widget's
  branches open and close their own `card-body`; an empty state inside a shared one sits pinned to the
  top of a mostly blank card.
- **Quiet-until-set-up rule**: while the account has **no categories**, every widget keeps its empty
  message but drops its button for a muted "Starts once your budget is set up", the tip tile is held
  back, and **Next Steps carries the one call to action** (straight to the first-run setup, the
  category-onboarding rule in `docs/budget-planner-rules.md`). **Why:** a new account's dashboard
  offered five competing first moves at once, each widget its own start, before anything those
  starts read from existed. `DashboardController` reads `beforeSetUp` once and the includes inherit
  it, so no partial queries; `DashboardWidgetController` passes it too, so a widget added to an
  empty board is quiet as well. It replaces **link** actions only: a spotlight's *Choose another* is
  a repair, not a start, and Next Steps' own empty states pass `false`, since *Turn them back on*
  is the way to the one call to action. The tip is held back, not dismissed, so nothing is
  recorded and it appears once a category exists. Once there are categories every empty state is
  unchanged.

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
beneath in small type, the bar clamped at **both** ends. Its percentage and color come from
`App\Support\BudgetProgress`, which `/api/v1/glance` publishes too. The category spotlight's own copy had
clamped at 100% only and painted a negative width for a net credit.
