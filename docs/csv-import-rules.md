# CSV import / export rules

The load-bearing reasoning behind both CSV importers and the shared seams under
`app/Support/Csv/` (`CsvImportService`, `TrackingCsvService`, `CategoryMatcher`,
`StagesCsvUploads`). Moved out of `docs/architecture.md` verbatim. The two importers differ deliberately —
see the importer-asymmetry rule before unifying anything.
Read this before changing anything it covers.

- **CSV import/export seams**: the format- and domain-agnostic halves live in
  `app/Support/Csv/` (`CsvReader::read/neutralizeFormula/parseNumber`, `CsvWriter::download` —
  streamed, BOM'd, formula-neutralized) and `App\Http\Controllers\Concerns\StagesCsvUploads`
  (park an upload under a UUID token in a per-user dir, validate/resolve/discard it, prune stale
  ones). `CsvImportService` delegates to `CsvReader`; `ImportController` and `TrackingCsvController`
  both use the trait, differing only in `csvUploadDir()`. A third consumer is the point at which a
  registry (à la `app/Dashboard/`) would be worth building — two do not need one.
  **The ledger importer's other half is not CSV at all** and lives in `app/Import/` (extracted
  2026-10-21 so bank sync could ask the same questions of rows that never were a file):
  `ImportCategoryResolver` (the category tiers, in the order the rule below sets), `DuplicateDetector`
  (both dedupe tiers for one batch) and `LedgerWriter` (the quota check and the owner-stamped
  insert, told its `source`/`status`/`external_id` rather than assuming them).
  `CsvImportService` is now *parse the cells, then those three*. Bank sync is a second consumer of
  that half, not a third CSV pair, so it does not trip the registry above either. A tier change
  belongs in `app/Import/`, where both sources inherit it; the cell parsing — dates, the
  debit/credit sum, truncation of what a column holds — stays in the service.
  `parseNumber()` reads a leading minus, wrapping parentheses **and** a trailing minus (`12.34-`, a
  common bank convention), and deliberately **refuses to guess** in three cases rather than
  returning a plausible wrong number: an unbalanced paren (`(40.00` used to strip to `+40.0`,
  inverting the sign of the one notation that carries one), two negative markers on one value, and
  a comma that is not US thousands grouping — `1 234,56` had both the space and the comma stripped
  and came back as `123456.0`, a silent ~100× corruption in a file the user had no reason to doubt.
  A refusal surfaces as the "Not a number" the preview already draws. Accepted cost: Indian-style
  grouping (`12,34,567`) reads as unparseable; real decimal-comma support is a per-import locale
  option, not something to infer from one cell (ROADMAP).
  Both previews also share `App\Support\CategoryMatcher` (see the category-resolution rule below)
  and the `<x-new-category-modal>` component. Note the staging carries a token across **three HTTP
  requests** and then calls `Storage::path()` to hand an absolute path to the parser, so it needs a
  persistent single-instance filesystem — that constraint is why a per-request-container PaaS was
  rejected for hosting, and `s3` is not a drop-in replacement (`Storage::path()` is meaningless on
  that driver).
- **Tracking CSV rule**: the file is the on-screen grid (`Category,Jan..Dec`, section-heading rows
  with blank months). Import is a **merge** — a blank cell means "no value supplied" and leaves the
  stored amount alone, so a partial file can never wipe a year; an explicit `0` still stores 0.
  The **file** can never wipe a year; the *user* can vacate one cell at a time from the preview
  (see the vacated-cell rule below), which is a different thing and is why that rule exists.
  A row whose twelve cells are all blank is skipped, which is why section headings need no
  special-casing. **Signs are kept exactly as written**, so export → import is a true round trip
  (`TrackingCsvServiceTest::test_an_export_reimports_unchanged` pins it). The checkbox is
  `flip_signs` — renamed from `abs_negatives` along with what it does, so a stale posted form
  cannot inherit the new meaning — and it is an explicit, **cash-flow-aware** flip: it negates Cash
  Out and Transfer rows and **never** an Income row. It runs in `applyFlip()` *after* the category
  resolves, which is why it cannot live in `parseMonths()` where the old `abs()` did. It is a flip
  rather than an `abs()` because inside such a file a genuine credit is written `+50.00` and has to
  become the `-50.00` the worksheet stores; `abs()` folded the two together with no way back, and
  being cash-flow-blind it also turned a negative income line positive.
- **Sign-convention rule**: the flip above is right for a foreign export and useless if nobody ticks
  it, so the preview **reads the file's own convention and applies the flip itself** — separately for
  Cash Out/Transfer and for Cash In, since a file can be inverted in one section and not the other
  (an export tool's Income column can just as well have the opposite convention of its Expense
  column, and there is no reason to assume only one section is ever wrong). An earlier version of
  this rule exempted Income from ever being flipped — reasoning that a negative Income cell is a
  legitimate credit — but that argument proves too much: the same is true of a positive Cash Out
  cell, and the flip has never destroyed that information there. A flip is a **linear negation**, not
  an `abs()`: applied to a section, the minority of cells running the opposite way from the rest
  survive the flip as exactly the credits/clawbacks they already were, whichever direction "opposite"
  points. `applyFlip()` treats both sections identically now; there is nothing structurally special
  about Income that a symmetric flip endangers.
  `App\Support\TrackingSignCensus` counts, over the file's values *before* any flip, how many
  non-zero cells on a resolved row carry a minus — Cash Out and Transfer in one bucket, Income in
  another, **judged and decided on entirely independently**. Each bucket gets its own pair of
  strict-majority verdicts over its own floor of `MIN_SAMPLE = 4` signed cells:
  `readsAsMoneyOutNegative()`/`readsAsWorksheetSigned()` for the outflow bucket,
  `readsAsIncomeNegative()`/`readsAsIncomeWorksheetSigned()` for Income. **Strict on both sides, so
  an even split answers neither** and that section's banner says nothing; the floor is there because
  three refunds in a short file is a real thing and reading it as a convention is how an advisory
  becomes noise. The counted set matters as much as the threshold: a **zero carries no sign**
  (counting the eight zeros in a four-month file makes its four negatives a minority, and it imports
  as a year of refunds), and an **unresolved row has no cash flow** to be judged by. Why this is
  worth a rule at all: since the credit rule a negative is a *legal* amount, so an inverted file
  imports with no error, no unparseable cell and nothing red — just a year of spending, or a year of
  income, recorded as its own mirror image.
  Two asymmetries in who decides, mirrored per section. `preview()` takes **`?bool $flipSigns`** and
  **`?bool $flipIncome`**, where `null` on either means "read that section and decide" and the
  default stays `false` so no existing caller moved; `commit()` keeps both **concrete `bool`s**,
  because the form carries the flips the preview rendered with and the figures written must be the
  figures the user was shown — letting either census answer again there would let a mapping applied
  on the preview move a verdict between the last look and the write. And
  `TrackingCsvController::requestedFlip()`/`requestedIncomeFlip()` each only ask for `null` on an
  **upload** whose own box was left off: a default-off checkbox left off expresses no intent and may
  be overridden, a box the user *ticked* is an instruction and never is, and every re-post from the
  preview carries a concrete answer for both fields, so once figures have been seen nothing decides
  for either section again. `hasFile('file')` is the "first preview" test, which the controller
  already made — no hidden field was needed.
  The banner (`tracking/import/_sign-banner.blade.php`) `@include`s one shared partial,
  `_sign-flip-section.blade.php` (five branches over flip × verdict, parameterized by label/field
  name/noun), **once per section**, rather than writing the five-branch chain out twice or folding
  both sections into one chain — the two renderings are fully independent, so a file can show the
  auto-flipped banner for Cash Out/Transfer and the neutral banner for Cash In in the same preview,
  or either warning alone. Each section's control is a **submit that re-previews, not a checkbox**:
  a checkbox could be toggled and then committed with no round trip, leaving the grid showing figures
  that are not the ones being written, while a submit keeps the rendered grid and the hidden
  `flip_signs`/`flip_income` fields in lockstep by construction and needs no JS (the Apply-mappings
  `formaction` reasoning). Each section's `set_flip`/`set_flip_income` is read **before** its
  `flip_signs`/`flip_income` field rather than being a second field of the same name, so which wins
  is a stated rule and not a consequence of markup order. The first section sits above the mappings
  card because a flip moves every figure in it, which makes its button the form's implicit submit —
  accepted, since a stray Enter now re-previews rather than committing outright, which is what it
  used to do whenever no mappings card was on screen.
- **Summed-destination rule**: several file rows may resolve to **one** category, and their amounts
  are **added together**. It used to be an error (`Duplicate of an earlier row`), which left a user
  whose other tool tracks finer categories than this app does — Groceries, Restaurants and Coffee
  against one Food — no route in at all. `preview()` is therefore three passes: parse and resolve
  each row independently, bucket by destination in order of first appearance, then merge. An
  **errored row buckets alone** — it has no destination to merge into, and two rows failing the same
  way are two problems to fix. Four things about the merge are load-bearing. The flip is applied
  **per source before summing** rather than once on the total — arithmetically identical, since a
  flip is linear and every source in a bucket shares the destination's cash flow, but it is what
  makes the parts the preview prints add up to the total printed beneath them. A month blank in
  **every** contributing row stays `skip`, which is how the merge semantics above survive summing.
  One `error` cell **poisons the whole merged month** rather than yielding a partial sum, because a
  plausible wrong figure is worse than a cell the user is sent to look at. And the bound is
  **re-checked on the total**, since every part can sit inside `MAX_AMOUNT` while the sum does not.
  The row payload carries `sources` (always present, at least one) and `row` stays the **first**
  contributing raw index — the decision key the commit form posts, stable because `commit()`
  re-derives from the same file and mappings. `commit()` remembers an alias for **every** source,
  not just the first, or the rest are re-asked on the next import of the same file.
  The preview draws the parts as muted `.import-source-row`s — inputs, so file figures only, no
  state comparison and no checkbox, since a sum is one write and carries one decision — above a
  `.table-secondary.import-total-row` that owns the states and the checkbox. To drop a contributing
  line the user re-points its picker; per-source checkboxes would need the total recomputed in the
  browser, i.e. a second implementation of this arithmetic that can disagree with the server's.
  `duplicate_names` (computed on `match_key`, so case cannot dodge it) splits the two kinds of
  merge: names the user *mapped* are expected and mark quietly, while the **same name arriving
  twice** is nothing they asked for — a repeated line, or an export writing a subtotal above its own
  detail rows — and takes warning styling in both the badge and the summary notice. Note this is why
  **`mappings.*` must never gain a `distinct` rule**: pointing two pickers at one category is now
  the supported act.
- **Kept-cell rule**: a blank in the file over a value the worksheet already holds renders as
  **`kept`** — the stored figure in italics — not as the em dash that means "nothing there". The em
  dash read as "nothing now, nothing coming", and the case that matters is an amount *moved* to
  another row in the file: the vacated cell keeps the old value while the new row imports it, and
  the year quietly counts the same money twice. `resolveStates()` also carries **`notable`**, true
  only when the file supplies that month on some *other* row. That narrowing is the whole point — a
  file carrying only Jan–Mar leaves nine blanks on every row, and flagging all of them trains the
  user to ignore the mark, the same reason `ROADMAP.md` gives for keeping the account-number guard
  off the import path. Notable cells take `text-info`, the rest `text-muted`, and only notable ones
  reach `totals['kept']`. By default nothing about the write changes: `kept` is not in
  `['new', 'changed']`, so `commit()` passes over it exactly as it passed over `skip` — unless the
  user says otherwise, which is the vacated-cell rule.
- **Vacated-cell rule**: a notable `kept` cell is *clickable*, and ticking it makes the import write
  a firm **`0.00`** over the figure it would otherwise have left behind. Without it the blue mark
  was a dead end — it named a double-count the user could do nothing about from the only screen that
  knew about it, leaving them to write the cell down and go fix it by hand afterwards.
  Four things about it are load-bearing:
  - **It writes `0`, it does not delete the row.** Deleting empties the cell, and an empty cell is
    exactly where the ledger ghost re-offers its own figure behind a click-to-accept ✓ — plausibly
    how the stale amount arrived in the first place. On the worksheet an absent row means *not
    tracked yet* and a stored `0` means *nothing happened* (the tracking rule in
    `docs/tracking-worksheet-rules.md`), and "nothing happened" is precisely the claim being made.
    A stored `0` also gets the dashed ledger-variance hint rather than a ghost, so a ledger that
    still disagrees says so instead of silently re-proposing.
  - **Only notable cells offer it**, and the server re-derives the states and re-checks `notable`
    rather than trusting the post. A hand-crafted `rows[n][zero][]` naming a month the file leaves
    blank everywhere is ignored, so a file carrying Jan–Mar can never zero out April onward. That
    re-check *is* the whole enforcement; there is no second guard.
  - **Off by default.** The import's promise is that it writes only what the file contains, and a
    blue cell can also be a figure entered here by hand that the other tool simply does not know
    about. Pre-ticking would trade a visible double-count for a silent deletion.
  - **The decision is an approval, not an amount** — `rows[{row}][zero][]` carries month numbers,
    which keeps `commit()`'s re-derivation the only source of figures. It is read on the *preview*
    as well (`TrackingCsvController::zeroesFrom()`), because Apply mappings and the sign banner both
    re-post the whole form and an unread checkbox comes back unchecked; the import checkboxes get
    away with not doing that only because they re-default to checked.
  The control is a visually-hidden checkbox whose label fills the cell — no script on a page whose
  form logic is deliberately JS-free, and no width taken from twelve narrow month columns. Checked,
  the cell shows `0.00` on `--bs-warning-bg-subtle`: it looks like a `changed` cell because it now
  is one. The tint goes on the **`td` through `:has()`** rather than on the label, which was tried
  first and produced a tinted chip floating in an untinted cell — a label is in normal flow,
  `height: 100%` does not resolve against a table cell's height, and absolutely positioning it stops
  it sizing the column. `commit()` returns
  `array{written:int, zeroed:int}` so the flash can say the zeroing happened out loud — it is the
  one thing the import does that the file did not ask for.
  A zeroed cell is a *tracked* cell, with everything that follows: `BudgetVarianceService` starts
  evaluating it (harmless under Cash Out, where under budget is favorable, but a `0` against an
  Income target is unfavorable and will tint), the worksheet's Avg/mo column counts the month and
  the average drops, and `TrackingCoverage` counts the year as that much more tracked. All three are
  the honest reading of "that category saw nothing that month" and none is a bug to be filtered out.
- **Category resolution rule** (`App\Support\CategoryMatcher`, shared by both CSV importers):
  `resolve()` is confident enough to apply silently — exact name (case-insensitive), then a stored
  alias, then equal *normalized* name (`&`→and, lowercased, non-alphanumerics stripped).
  `suggest()` is a guess the user must confirm: whole-string Levenshtein with a length-scaled
  tolerance, one name containing the other, or a shared ≥4-char word (ranked last via
  `TOKEN_PENALTY`). **A tie returns null** — that rule is what keeps the loose token tier honest.
  Nothing is ever written on a suggestion. But a suggestion is **preselected everywhere it applies**,
  which on the ledger preview means the per-row selects and not just the distinct card: those two
  are rendered independently and the card only fans its value out on `change`, so selecting rows
  from `category_id` alone left them on "Uncategorized" under a card visibly showing a suggestion,
  and committing imported them uncategorized unless the user happened to toggle the card away and
  back. Both sides render `category_id ?? suggested_id`; confirming remains the act of leaving it
  alone and pressing commit, which is what the `Suggested` badge and the "just this once" checkbox
  are there for.
- **Category rule (payee/memo) tier**: `App\Support\CategoryRuleMatcher` over `category_rules`
  is a second, independent way to auto-categorize a ledger import row — "if the payee or memo
  contains X, it's category Y" — user-authored via `/settings/import-mappings`'s Categorization
  Rules card, and unlike an alias, **editable in place** rather than write-once. It runs in
  `CsvImportService::preview()` **only after `CategoryMatcher::resolve()` on the file's own
  category column has already had a look and come up empty** — a verbatim/alias/normalized match
  off the file's category text always wins, since it is the file's own claim about itself, and a
  rule is only asked to fill the gap when there is no category column at all, or the column's text
  didn't resolve to anything. It always runs regardless of whether a category column is mapped,
  since most bank exports carry none — that's the case with zero coverage before this tier existed.
  A different algorithm from `CategoryMatcher` on purpose: a rule's pattern is a **literal,
  case-insensitive substring** matched against free text ("AMAZON" found in "AMAZON.COM*A1B2C3
  SEATTLE WA"), not two category-name-shaped strings compared for equivalence, and rules are tried
  in `sort_order` (drag-reorderable) with the **first match wins**, since one payee can trip more
  than one rule. A rule match is silent and confident, exactly like an alias — no "Suggested" badge
  — because it is a decision the user explicitly authored, not a guess. The existing fuzzy
  `suggest()` badge is untouched and still keyed off the category-column text alone; rules have no
  fuzzy-suggest counterpart. The tier that follows it is the merchant-category rule below, which is
  where the "planned MCC lookup" once named here went. **MCC is not that tier and cannot be**: a
  merchant category code is assigned by the acquirer and travels in the card network's authorization
  message, so it is simply *not present in a bank CSV export* — there is no column to read it from
  and nothing in a descriptor to derive it from. Checked 2026-09-05; do not re-plan it against a
  file-based importer.
- **Authoring a rule from the preview** (shipped 2026-09-07, editing 2026-09-08): a rule is written
  where the descriptors are, not from memory on the Settings card —
  `POST /accounts/{account}/import/rule` and `PUT …/rule/{rule}`, both `ImportController::saveRule`,
  reached from **one button with two modes** in each row's Category cell. Which mode is the row's
  own tier: nothing holds it → `+`, **add** a rule; a rule holds it → a pencil, **edit that rule**.
  A row whose own category column resolved gets neither, and that is why `preview()` reports *which*
  tier answered rather than only what it answered — that tier outranks rules, so a rule written
  there would sit inert and an edit would be an edit to something not in play. A row carrying a
  `Suggested`/`Seen before`/`Merchant` badge is offered Add: a guess becoming a decision is the best
  case there is. Editing exists because **the preview is where an over-broad pattern is noticed**,
  and it is the only place the rule that decided a row is identified at all — a rule match is
  deliberately unbadged, so without the pencil the page never says which rule did it.
  Five things it records. **The answer is a diff, not a list of claims.** A new rule is appended
  last and can only *gain* rows nothing had, so "which rows does it claim" was complete for Add
  alone. An edit can lose them too, and a released row does not necessarily fall to nothing: a
  lower-priority rule the edited one had been shadowing may take it in the same breath. Nothing
  short of comparing the whole preview either side of the write finds that, which is why
  `saveRule()` runs `resolutions()` twice and diffs. **Each changed row names whichever rule holds
  it now**, not the one just written — that is what its pencil has to reopen. **It is computed
  server-side**, so tier precedence is never restated in the browser; the cost is two previews per
  write, the work the page already did to render, and `TransactionClassifier::historyFor()`'s ledger
  scan is the thing to watch if that ever bites (already in ROADMAP). **An edit never reorders**:
  `sort_order` is untouched, so narrowing a pattern cannot silently promote the rule past one that
  was beating it. And **nothing new is badged** — a badge would make the page disagree with itself
  after a reload, where the same rows come back server-rendered with none. The count message is the
  signal, and it counts rows the rule holds *now* rather than the size of the diff, with a second
  clause for rows an edit let go; `ruleStatusLine()` in `resources/js/import-preview.js` owns that
  copy and `import-preview.test.js` pins it. Removal is still Settings only — narrowing a pattern
  covers the mistake this dialog is for, and a delete here would be the one destructive action on a
  screen that is otherwise all proposals.
  The prefilled pattern is `App\Support\RulePattern::forPayee()`, which proposes
  `MerchantNormalizer`'s key and then **verifies it against the payee**, returning a slice of the
  descriptor itself: the key turns punctuation into spaces, so `7-ELEVEN 33812` normalizes to
  `7 eleven`, which the payee does not contain — prefilling it would author a rule that fails on
  the row that wrote it. Verification finds a candidate's words **with any punctuation between
  them** and returns that stretch of the payee, so `7 eleven` comes back as `7-ELEVEN`. It used
  to be a literal substring search, which no candidate spanning punctuation could pass, so the
  walk fell to the last word before it: `TRADER JOE'S` became `TRADER JOE`, `CHICK-FIL-A` became
  `CHICK`, and `WAL-MART` became `WAL`, a rule that also files Walgreens. It takes the *longest*
  surviving candidate (fewer rows claimed by
  accident; trimming is one edit in a field already on screen) and refuses anything under three
  characters, since the fallback candidate for that same descriptor is the bare `7`.
  Deliberately **not** built *on this preview*: auto-creating a rule from the category the user
  picks, and deriving one pattern across several descriptors. The concern is a rule list growing
  faster than it earns its keep, and it is why every rule here costs an explicit click. Both now
  exist in one other place, still behind a click — the ledger's suggestion review for synced
  rows, where accepting a merchant's suggestion can carry a ticked "from now on" that writes one
  rule every row of the group contains (the suggestion-review rule in `docs/bank-sync-rules.md`).
  That rule also owns the one thing here that can *withhold* a suggestion:
  `ImportCategoryResolver` drops a (merchant, category) pair the user has dismissed there
  (`dismissed_suggestions`), for a CSV preview as much as a sync, and only ever a suggestion —
  the check sits inside the nothing-resolved branch.
- **Concept rule** (`App\Support\Data\CategorySynonyms`, `CategoryMatcher::conceptMatch()`): the
  matcher can compare *meaning*, not only spelling. Every other tier in `suggest()` compares
  letters — containment, edit distance capped at three, a shared word of four or more — and no
  threshold reaches a synonym: measured, `Restaurants` is ten edits from `Dining Out` with no
  containment and no shared token, `Healthcare` thirteen from `Medical & Dental`. The token tier
  rescues *morphological* variants (`Groceries` / `Grocery Stores`) and nothing rescued synonyms,
  which is why two renames in the COICOP pool rework were really workarounds for a matching gap
  rather than naming decisions; restoring `Medical & Dental` was only possible once this shipped.
  **A concept is consulted first and outranks every spelling tier**, because agreeing in meaning is
  stronger evidence than agreeing in letters. It lives in `suggest()` and **never** in `resolve()`:
  the map is our own curated opinion about English, and `resolve()` reflects a user's decision or a
  typographic identity, nothing else. Keys are `CategoryMatcher::normalize()` output, so
  `Medical & Dental` arrives as `medicalanddental` for free; `CategorySynonymsTest` asserts every
  key survives its own normalizer, which is the only thing standing between a typo and a tier that
  silently stops firing.
  **A tie falls through rather than refusing, and that is the opposite of what `suggest()` does with
  a tie of its own** — deliberately. That rule exists because choosing between two equally close
  *spellings* is worse than asking; here the concept simply failed to narrow it and the tiers below
  may still have an opinion worth offering. Refusing instead would withdraw suggestions that work
  today: `insurance` carries only the bare word, so the Insurance label finds nothing unique and
  falls to containment, which picks `Car Insurance` over `Health Insurance` on length alone. That is
  an accident rather than a decision, it predates this tier, and it is left standing rather than
  fixed by inventing a preference.
  Three authoring rules, each from a case that went wrong. **An ambiguous word belongs to no
  concept** — bare "gas" is a utility bill in one budget and gasoline in the next, bare "food" is
  groceries to some and eating out to others, and both are absent on purpose. **Two of one user's
  plausible categories must not share a concept a label points at** — `pharmacy` is its own concept
  rather than part of `healthcare` precisely so the Healthcare label cannot tie between
  "Medical & Dental" and "Pharmacy" in the app's own sample pool. And the map is **ours, stated, and
  unsourced**, the `MarketAssumptions` footing rather than the `MerchantLexicon` one: nothing is
  redistributed so there is no attribution to carry, and equally there is nobody to appeal to when
  an entry is wrong — which is the whole reason a concept only ever produces a suggestion.
  On the merchant path (`TransactionClassifier`) a concept answer is accepted and a **fuzzy one is
  not**: the label vocabulary is closed and seventeen strings long, so a spelling coincidence
  against one of them is not evidence about a payee. It reports `VIA_MERCHANT_CONCEPT` rather than
  `VIA_MERCHANT`, and the preview badges it **Likely match** — two inferences stacked deserve their
  own word, or the weakest tier wears the strongest badge.
- **Merchant-category rule** (`App\Support\TransactionClassifier`, `App\Enums\MerchantLabel`,
  `App\Support\MerchantNormalizer`, `App\Support\Data\MerchantLexicon`): the last tier, and the
  only one that reads the **payee** with no help from the user. It exists because *most bank exports
  carry no category column at all*, so for a great many files the two confident tiers above never
  fire and every row lands Uncategorized — the case with zero coverage before this.
  **The guess is in the label, not in the mapping**, and that sentence is the whole design.
  `payee → label` is inference, so it never resolves; `label → category` is a decision the user
  authored, so it resolves silently like any other alias. The composite is therefore a **suggestion**
  — preselected, badged, confirmed by being left alone — and lands in `suggested_id`, never
  `category_id`. That is what lets a statistical tier be added without loosening `resolve()`, whose
  docblock still says nothing is ever written on a guess.
  **The label set is not a standard, and the naming was fixed in 2026-09 to stop implying it was.**
  `App\Enums\MerchantLabel` was `TaxonomyLabel`, `AliasSource::Merchant` was `::Taxonomy`, and the
  settings card was headed *Standard Categories* — all three read as though somebody had published
  these seventeen. Nobody did: they are one synthetic dataset's vocabulary (see the
  bundled-merchant-data rule), single publisher, no governance, and they move if the data source
  ever does. Real standards exist on both sides of this and neither is this list. **MCC**
  (ISO 18245) classifies merchants and is the genuine article, but it arrives with card-network
  data rather than in a downloaded CSV, so it answers a question this app cannot ask. **COICOP
  2018** classifies household consumption *by purpose*, which is what a budget category is — and it
  is what `config('finuoso.sample_categories')` is anchored to, deliberately and separately.
  That separation is the rule. A label answers *what kind of business took the money*; one of the
  user's categories answers *what purpose it served*, and the two genuinely disagree — Walmart is
  one merchant and a basket of groceries, clothing and a lightbulb; a restaurant meal on a work trip
  is Restaurants by merchant and Travel by purpose. So the pool is never named after the labels,
  and the labels are never bent toward the pool; `category_aliases` is the join, which is the same
  sentence as *the guess is in the label, not in the mapping*, said about naming instead of about
  confidence. What holds the two together is one **coverage invariant**, not agreement:
  `tests/Unit/SampleCategoryCoverageTest.php` asserts every label resolves or suggests *something*
  against the sample pool, so a swapped data source carrying a label the pool has no home for fails
  loudly instead of silently suggesting nothing. Ten of the seventeen were blank before that pool
  was rebuilt, and nothing in the app said so.
  Two tiers inside it, best first. **The user's own history** — this merchant, filed by this user
  before — comes first because it is the most specific evidence there is, needs no bundled data and
  no mapping at all, and is the only tier that improves on its own as the ledger fills. It reads only
  *categorized* rows (an Uncategorized one records no decision) and **refuses a tie**, the rule
  `CategoryMatcher::suggest()` already follows. Then the **bundled merchant table**, which answers in
  a label that is resolved onto a category through the alias tier.
  **The mapping is `category_aliases`, not a table of its own.** A label is exactly what that table
  already stores — "this foreign name means that category of mine", unique per user on a normalized
  key, and deliberately not scoped per importer — so `CategoryMatcher` needed no change whatsoever to
  gain this tier. Three properties follow and they are why it works: where the user's naming already
  agrees the mapping is **free** (tier 1 matches by name and `CategoryAlias::remember()` refuses the
  redundant alias, so the card only has work where naming differs); **many labels to one category** is
  native (`unique(user_id, alias_key)` means Rent *and* Mortgage can both point at one
  "Rent/Mortgage"); and the Import Memory page already manages the row. The nullable `source` column
  (`App\Enums\AliasSource`) is **display only** — both kinds are the same decision and resolve the
  same way, but the learned list is headed "Name in the file", which a label is not.
  **Nothing is seeded, and since 2026-09 nothing is authored up front either.** There *was* a
  standing card on `/settings/import-mappings` enumerating all seventeen labels with a picker each,
  prefilled from `CategoryMatcher::suggest()`. It is gone, for two reasons that arrived together.
  The **concept tier** (below) answers most labels with no mapping at all, so the card was
  seventeen pickers for a residue of one or two; and a label is better asked about on the **import
  preview**, where it is visibly costing the reader rows, than on a settings screen they have no
  reason to open. `ImportController::unmappedLabels()` now returns, per label, a row count and the
  rows themselves, and feeds a card shaped like "Categories Found in File" — same New… button
  (`#newCategoryModal`, `createCategory()` branching on `data-cat-kind`) and the same "N rows"
  affordance (below); the chosen mapping posts as `labels[<Label>]` and `rememberLabels()` writes it
  on commit.
  **Excludes any row the file already gave a category name, resolved or not.** Since 2026-09 a row
  can in principle satisfy both this tier's condition and "Categories Found in File"'s — the
  classifier only answers `if ($suggestedId === null)`, which does not require `category_name` to be
  null too, so a file's own unmatched category text and a recognized merchant label can both be true
  of one row. Without the exclusion the two cards' fan-outs (`fanOut()`/`fanOutLabel()` in
  `import-preview.js`, each writing straight into the matching `rows[N][category_id]` selects on
  `change`) would silently race for that row — whichever card the reader touched *last* would win
  with no warning, which is exactly what made an earlier version of the label card's picker look
  like it "wasn't taking effect": the user set it, then went on to touch the file-category card too
  (since nothing told them the row was already spoken for), which quietly overwrote it. The fix is
  not a runtime negotiation between the two cards but the same precedence
  `CsvImportService::preview()` already applies everywhere else — the name tier is always tried
  before the classifier ever runs (line ~175 on) — carried through to card *visibility*: a row with
  a file-provided category name is always "Categories Found in File"'s to resolve, never this card's,
  so the two can never claim the same row. The per-row `data-label` attribute in the Rows table
  carries the identical condition, so an excluded row's select is out of reach of a label's
  fan-out too, not merely absent from the card.
  **"N rows" is a popover, on both cards**, not a bare count — `ImportController::affectedPayees()`
  and both `unmappedLabels()`/`distinctCategories()` carry a **payee-only, deduped** list per group,
  never date or amount: a repeat merchant is most of why a row count runs high, and the popover is
  for "which merchants is this about", not a second copy of the Rows table. Generously capped (30)
  purely as a payload sanity limit rather than a display one — `resources/views/import/
  _affected-rows-popover.blade.php` renders the trigger with `data-bs-custom-class="rows-popover"`,
  and `.popover.rows-popover .popover-body` in `app.scss` grows then scrolls past a max height
  rather than needing a "+N more" tail, the same treatment `.note-popover` gives a long note.
  `importCategories.init()` wires Bootstrap's own popover component over the trigger with
  `trigger: focus` — no custom dismiss logic needed, since (unlike the note-popover rule's case)
  there is nothing clickable inside it to fight that trigger.
  That move is what makes the alias **honest**, and it was the stated precondition rather than a
  detail: an alias resolves *silently* ever after, so the user has to have been shown the word they
  agreed to. Writing one from a card they never opened, or learning one from a row whose label was
  never displayed, both fail that test — which is why confirming a *row* suggestion still learns
  nothing (`MerchantSuggestionImportTest` pins it) while choosing on the label card does.
  A label that maps to nothing is reported rather than swallowed — `suggested_label` survives on the
  row with a null `suggested_id`, and `ImportController::unmappedLabels()` turns that into the
  preview's "we recognized these, map them" notice. That is a different problem from an unknown
  merchant and it is fixable from one screen, which is why the two are told apart at all.
  **The direction guard is one-sided on purpose.** An Income label is withheld when the money went
  *out* — a paycheck offered against a grocery run is the loudest way this tier can be wrong. The
  mirror case is not symmetrical: an expense label on money arriving is an ordinary refund, and
  withholding those would throw away correct answers to prevent nothing. Direction comes from the
  signed amount the importer already parses, which is also why reproducing the dataset's own
  `[debit]`/`[credit]` convention costs nothing.
  **A payment to a person is not guessed at.** Money *sent* through Zelle, Venmo or Cash App
  (`MerchantNormalizer::isPeerPayment()`; the app's `VENMO *SHOP` merchant form excluded) names
  who was paid and nothing about what for, and the lead-in strip reduces it to a bare name the
  bundled table answers with Transfer — the dataset carries common first names under that label.
  Transfer was the fix first proposed and was rejected as the same guess in a different word.
  So the classifier answers `VIA_PEER`: no category, no label, and the preview says *Payment to a
  person* rather than leaving a blank that reads as an unknown merchant. History still answers,
  because the key keeps the recipient — **except** for a descriptor that names nobody, whose key
  is the app itself and would otherwise paint one past choice onto every payment it makes. And
  `RulePattern::forPayee()` proposes the recipient before the merchant walk, which otherwise stops
  at the app (`CASH APP*JANE DOE*` → `CASH APP`): the user files a routine payee with one rule.
- **Bundled merchant data rule**: `MerchantLexicon` is **generated and committed**, written only by
  `php artisan finuoso:build-merchant-model <csv>`, on the `MarketAssumptions`/`Glidepath` footing —
  a `final class` of `private const` arrays with `asOf()` and `source()`, because this repo has no
  precedent for a runtime data *file* and `.dockerignore` excludes `storage/app/*` from the image
  anyway. An immutable class-const array lives in opcache shared memory, so it is shared across
  php-fpm workers rather than materialized per request: 1,107 phrases, ~45 KB of source, and a full
  2,000-row import (`CsvReader::MAX_ROWS`) classifies in **~50 ms**. No queue, no job, no service —
  which is the point, on a 2 GB / 1 vCPU host where a 268 MB ONNX sidecar was refused on the same
  ground the headless-Chromium PDF renderer was.
  **The licensing footing is the opposite of `MarketAssumptions`'** and the difference is worth
  knowing. That class states its own figures precisely so it redistributes nobody's; this one
  redistributes a dataset that is **MIT**, which *permits* it **on condition of attribution** — so
  the notice naming DoDataThings and the MIT license is part of the generated file rather than a
  courtesy, and `MerchantLexiconTest` asserts it is still there.
  **The data is synthetic, and that sets the ceiling.** It is ~500 real US merchant names wrapped in
  generated noise across eight statement formats, so the table knows those merchants and nothing
  outside them, and the model card's headline "99.9% accuracy" measures only that the generator is
  learnable. The build command's own holdout figures (93.5% answered, 99.2% right) are recorded in
  the generated docblock and say the table is *self-consistent*, not that it is accurate in the wild.
  The honest number is a real statement checked by hand, and the one that was: **19 descriptors
  written from memory of real US statements, 14 answered, 14 correct, 0 wrong** — abstaining on
  Delta, on a Zelle payment, and on both an unknown local shop and Acme Markets. Zero false
  positives is the property that matters, since every answer is put in front of the user.
  Three mining rules, each of which fixed something the holdout score could not see.
  **A phrase must be judged on money going out.** This dataset labels a refund by direction —
  "Payment Refund: NETFLIX" is *Income* — which is a claim about the transaction, not the merchant,
  so pooling both directions splits every merchant that has ever been refunded and the purity floor
  then drops it. Netflix, Spotify, CVS and Uber were all missing for exactly this reason, and no
  holdout score would ever have shown it, because the same split is in the holdout. The debit side
  decides; the credit side is consulted only when there is no debit side, which is how an employer's
  payroll line gets in as Income.
  **A phrase must be a name, not the first word of a sentence**, and it proves that either by
  *standing alone* as a whole descriptor or by having *various* continuations. Standing alone was the
  only test at first, and on its own it is wrong in both directions: it let nothing through for Uber,
  since no two `UBER *TRIP <CITY> <CODE>` lines are the same string, while counting candidate
  prefixes without it let a word that merely begins a family of descriptors score as a merchant —
  "ADVANCE AUTO PARTS" made *advance* read as Transportation, "ACCOUNT CLOSURE FEE" made *account*
  read as Fees, and the fake employer in "ACME CORP PAYROLL" made *acme* read as Income, so a trip to
  Acme Markets would have been offered as a paycheck. Variety is what separates the two: noise
  wrapping a name differs every time, where "advance" is followed by "auto" essentially always.
  Adding it raised holdout coverage from 83.6% to 93.5% while *shrinking* the table.
  **And purity is set at 0.85, not higher**, because this tier is a suggestion rather than a silent
  decision: CVS is 88% Healthcare and 11% Shopping, which is a genuinely useful thing to offer and a
  bad thing to act on unasked. A short stopword list and a "must contain a letter" test finish the
  job; the latter is what keeps the fuel brand **76** out, which would otherwise match any descriptor
  opening with a number *and* be stored as an integer array key.
  `MerchantNormalizer` is the other half and is **not** `CategoryMatcher::normalize()`: that one
  folds two category-name-shaped strings together and strips spaces outright, where here the word
  boundaries are the entire signal and the key has to be shortenable a word at a time. Two things in
  it are load-bearing. A standalone digit run is stripped only at **three digits or more** — every
  store number in the source formats runs to four or five, and taking short ones off turned
  `7-ELEVEN` into *eleven* and `24 HOUR FITNESS` into *hour fitness*. And the lead-in strip runs
  **twice**, lazily and then greedily after the cleanup, because a lead-in is often interrupted by
  the very noise the later steps remove: Chase writes `Online Transfer 00665861407 to Brokerage`,
  where "transfer" and "to" only become adjacent once the account number is gone. One pass left
  `online transfer to brokerage transaction` as the merchant — not a merchant, and a key that
  re-normalized to something different from itself, so one shop could be keyed two ways depending on
  what noise its statement happened to carry. `MerchantLexiconTest` pins that every key survives its
  own normalizer, which is what caught it.
  Two limitations are structural rather than tuning, and both are recorded in `ROADMAP.md` with
  what a fix would have to do. The candidate walk only ever **shortens the descriptor**, so a table
  entry *more specific* than the descriptor is unreachable — `DELTA AIR` cannot find
  `delta air lines`. And the lead-in strip is **exactly backwards for a person-to-person payment**:
  for "Subscription Payment: MYFITNESSPAL" the lead-in is noise wrapping a merchant, while for
  "ZELLE PAYMENT TO JANE DOE" the lead-in is the entire signal and the payee is the noise, so
  outbound Zelle/Venmo/Cash App reduce to a person's name and match nothing. Neither costs
  correctness — both cost coverage — which is why neither was chased before the tier had been
  measured on real files. Do not make the strip cleverer to fix the second one; the rail belongs in
  a tier of its own, ahead of the strip.
- **This tier is the ledger importer's alone**, and that is by construction rather than by
  omission: the tracking-worksheet file is a category grid with no payee column, so there is
  nothing here for it to read. It is a third case of the importer asymmetry above, not an
  oversight to be unified away.
- **Import alias rule**: `category_aliases` (`user_id`, `category_id`, `alias`, `alias_key` unique
  per user) remembers "this foreign name means that category", so a recurring import resolves with
  no work the second time. Written on **commit only**, for rows actually imported, and only for
  names that did *not* already resolve — an exact match needs no alias. A per-mapping "just this
  once" checkbox opts out. Deliberately **not scoped per importer**: a name learned from a bank
  export resolves in a tracking import too. Managed on **`/settings/import-mappings`** (Import
  Memory), where a row can be repointed at a different category as well as forgotten — it was
  delete-only on `/categories` until that page was deprecated for editing.
- **Remembered-layout rule** (shipped 2026-09-07): `import_layouts` remembers the ledger
  importer's **column mapping** — the seven column indices plus `flip` — so a bank export
  imported monthly is mapped once rather than every month. It is the shape half of import
  memory, beside the name half the alias rule above describes; before it, `guessMapping()`
  re-guessed from the header row on every upload and nothing remembered anything about a
  file's *form*. Note how little there was to remember: the date format is auto-detected per
  value across `DATE_FORMATS`, the delimiter is hardcoded in `CsvReader::read()` and exactly
  one header row is assumed, so there is no format, delimiter or header-count answer to
  store — a fact worth re-checking before adding a knob that would need one (the per-import
  locale option in ROADMAP is the live candidate).
  **The key is `(account_id, signature)` and both halves earn their place.** The signature
  (`App\Support\ImportLayoutSignature`, sha256 over the trimmed/lowercased/whitespace-collapsed
  header cells) is what makes a bank's added or renamed column a **miss** rather than a stale
  hit: a stored mapping is column *indices*, so a shifted column would otherwise point every
  field one across and import a column of nulls with nothing on screen to say so. That is the
  concern ROADMAP recorded as the thing to settle first, and the signature dissolves it
  structurally — a changed header is simply a different key, so the fallback is `guessMapping()`
  and the behavior is exactly what it was before this existed. There is no validation step
  and no staleness check, because there is no stale row to find. The **account** is in the key
  because `Date,Description,Amount` is a generic header row that two institutions can emit
  identically with *opposite* sign conventions, and the account is the only thing that tells
  those two files apart. ROADMAP originally specified the header row alone,
  account-independent; that is the one part of its shape that changed, and the sign collision
  is why.
  **Three tiers, and the gap between the first two is the point.** They are deliberately the
  same distinction `CategoryMatcher` draws between `resolve()` and `suggest()`. This account's
  own saved layout for this header row is a decision the user already made about this exact
  file, so it is **applied** and merely reported — since 2026-09, by the Column Mapping card's
  own collapsed title rather than a banner (see below); an info banner saying the same thing
  a line above it was pure repetition once the card started collapsing. The same header row under
  **another** of the user's accounts is a **guess** — matching headings are not proof the two
  files come from the same institution, and the sign convention is the half that would be
  wrong — so it is preselected behind a warning banner **naming the source account**, which is
  what makes the sign question answerable at all. Confirming it is the act of leaving it alone
  and pressing Import, exactly as with a suggested category. Anything else falls to
  `guessMapping()`. The borrow carries `flip` along with the columns rather than dropping it,
  since a wrong flip is visible on the preview — every purchase reads as an inflow — and a
  half-borrowed layout would make the user re-answer the one question the banner just told
  them to check.
  **A disagreement among those other accounts borrows nothing at all.** Two accounts reading
  one header row differently is evidence the row is ambiguous, which is precisely when a
  confident preselection is worst; `CategoryMatcher::suggest()` refuses a tie for the same
  reason. Several accounts *agreeing* is not a tie — that is one answer arrived at more than
  once — so `ImportLayout::resolve()` groups by mapping rather than counting rows.
  **Written on commit, with the alias rule's opt-out**, and for the same reason: a preview the
  user walked away from settled nothing. The checkbox is `remember_layout`, checked by default,
  carrying `form="commitForm"` so it rides the commit rather than the Apply Mapping re-post —
  the `once[…]` opt-outs' own trick — and gated on a preview existing, since without one there
  is no commit form for it to reach. It re-defaults to checked after a round trip, which the
  import checkboxes get away with for the same reason. There is deliberately **no explicit Save
  button**: nothing else in this app has one, and under a signature-scoped key a one-off oddball
  file writes its own row and cannot clobber a good mapping, which is the only thing an explicit
  save would have bought. It follows that an accepted borrow is saved as *this* account's own,
  so tier two becomes tier one on its own and stops asking.
  The (now borrowed-only) banner is rendered **only when nothing was posted**, i.e. on the first
  screen: once the user has pressed Apply Mapping the answer on screen is theirs, and
  re-deciding underneath it is how a form stops agreeing with the rows drawn beneath it.
  Since 2026-09 the Column Mapping card itself collapses once the mapping is no longer an open
  question — `ImportController::preview()`'s `$mappingCollapsed` — with an **Edit Mapping**
  button in its header (plain Bootstrap `data-bs-toggle="collapse"`, no JS of its own) as the
  re-map affordance the tracking preview's own re-edit defect is missing. Two cases collapse it:
  a mapping just posted via Apply Mapping (title plain), and an **own** saved layout on first
  load (title suffixed "(using the column layout you saved)"), both gated on a *complete*
  mapping so it never collapses onto nothing to look at. A **borrowed** layout deliberately does
  not collapse — it is a guess being offered, not a decision being reported, the same
  distinction the banner above draws, and "Check these columns" is exactly the case that wants
  the form left open rather than tucked away.
  Two consequences worth stating. A **headerless** file makes its first data row the signature,
  which differs on every download, so it simply misses every time: no memory, no wrong answers,
  and nothing to special-case. And the settings card scopes its query through
  `Account::visible()` rather than checking the flag, so a user with **Accounts off** sees no
  card while every row survives untouched — the accounts-off rule's own promise. Managed on
  `/settings/import-mappings` beside the aliases and rules; listed by
  `CategoryAliasController::index`, forgotten through `ImportLayoutController`, which is how the
  Categorization Rules card is already split. There is no update endpoint, because re-mapping
  the columns on the next preview overwrites the row.
- **Dedupe rule** (added 2026-09-23): the ledger importer flags a row it believes you already have
  in two tiers, and neither one decides for you. Both leave the row **unticked** and tinted
  `table-warning`.
  - **Exact** (`Likely duplicate`): `transactions.fingerprint`, sha256 of
    `date|amount|normalized payee`. It is **frozen at import**. `Transaction::booted()`
    recomputes it on an edit only for a row whose `source` is neither `Import` nor `Sync` (a
    synced row is frozen for the same reason). A manual row is
    identified by what it says now. An imported row is identified by what the bank sent, and the
    bank keeps sending that however the row is renamed or corrected here. Until 2026-09-23 the hook
    recomputed for every row, so renaming `SQ *BLUE BOTTLE 0423` to `Blue Bottle` (singly or by
    bulk Rename) made the next overlapping import bring it in again, **ticked and unflagged**. That
    broke the help topic's promise that overlapping ranges are safe. Do not "fix" the freeze back
    into consistency. A stale-looking hash on an imported row is the point.
  - **Near-match** (`Possible duplicate`, `App\Import\DuplicateDetector::flagNearMatches()`): a row the exact
    tier missed, with the same amount (compared as `Money::plain()` strings) as an existing row
    in the account dated within `NEAR_MATCH_DAYS` (3, for posting lag). It catches what the freeze
    cannot: a hand-typed entry the bank exports under its own payee, and imported rows renamed
    **before** the freeze, whose original payee is simply gone. Nothing stored it, and a CSV
    row carries no `external_id` (only bank sync writes one — see `docs/bank-sync-rules.md`). Matching is **one-to-one** and taken **nearest
    date first** across the whole file, so two genuine $5 coffees cannot both be written off
    against the one already in the ledger. Existing rows whose fingerprint appears anywhere in
    the file are removed from the pool first, since the exact tier already accounts for them. The badge
    names the matched row, because the reader judges this tier rather than trusting it.
  - Consequence for `LedgerExportTest`'s round trip: an imported row renamed before export no
    longer fingerprints as an exact duplicate on re-import. It lands in the near-match tier instead.
- **A user with Accounts off is not a second-class importer.** They have no ledger to import a
  transaction file into, so their way in is the worksheet importer plus `/backfill`'s bulk adoption.
  Any new import front door has to serve both kinds of user.
- **Importer asymmetry**: on the tracking worksheet an unresolved name is an **error** and blocks
  the row, because `category_id` is the primary key of the write; in the ledger it is simply
  **Uncategorized** and the transaction still imports. Do not unify these. There is a **second
  asymmetry, about sign**, and it is not an oversight either: the ledger importer takes direction
  from the *column's role* — a debit column is money out, a credit column is money in — and honours
  the sign written **inside** each, so a refund reported as a negative debit is an inflow rather
  than a second charge (`-abs($debit)`/`abs($credit)` used to force it, leaving the month wrong by
  twice the refund; the branch is now a signed sum of both columns, which also makes a genuine
  `0.00` debit beside a blank credit a real `$0` row instead of "Unrecognized amount"). The tracking
  importer takes the file's signs verbatim and flips only on request, by cash flow. One reads a
  bank's directional columns; the other reads a grid whose direction is already the row's. The
  ledger's `flip` checkbox is therefore **only** meaningful for a single signed Amount column and is
  `x-bind:disabled` in Debit/Credit mode — a file whose columns are labeled from the bank's side is
  fixed by swapping the two selects.

## The budget report export is a third *exporter*, not a third seam

`App\Support\Csv\CsvWriter` now has two callers — `TrackingCsvController` and
`ReportController@exportCsv` — and that deliberately does **not** trip the registry this doc keeps
deferring. What the registry would be for is a third *import/export service pair* with its own
mapping step, preview and commit; the budget report added an exporter alone, reusing the existing
streaming seam, and gained no import at all (a report is derived from tracking data, so there is
nothing to import back into).

The one change to the seam is `CsvWriter::downloadRows()`, a sibling of `download()` that takes no
header row. The report is six datasets rather than one grid, so it writes its own heading and
column row per block; a single mandatory leading header would have nothing to describe. `download()`
delegates to it, so the BOM, the `fputcsv` arguments and `sanitize()`'s formula-injection guard
stay in exactly one place. See the report export rule in `docs/budget-planner-rules.md`.

## The ledger export, and QIF as a second writer

The ledger gained an Export modal in 2026-09 — the third exporter, and the first thing in the
app to write a format that is not CSV. It still does **not** trip the registry this doc keeps
deferring: the rule above is that a registry pays for a third import/export *pair* with its own
mapping step, preview and commit, and this is an exporter alone. What is new is a second
*writer* beside `CsvWriter`, so the count that matters has moved from one to two.

- **The export shares the ledger's filter; it does not restate it.** `App\Support\LedgerFilter`
  owns the five clauses, the validation rules, the `$filtered` derivation and the modal's
  human summary. `LedgerController` and `LedgerExportController` both read it. Two copies of
  five `where` clauses drift, and an export that quietly disagrees with the page it was
  launched from is a *wrong answer with no symptom* — there is nothing on screen to compare it
  against. The timeframe options need no translation for the same reason: "current filter" is
  the ledger's own query string forwarded, parameter names and all.
- **A category filter matches on split rows, so a filtered split export emits every split of a
  matched transaction** — not only the split whose category was named. The transaction is the
  unit that matched; halving it would produce rows that do not sum to anything the user can see.
- **Exports are date-ascending, though the ledger screen is date-descending.** Deliberate
  inversion. A running balance means nothing in any other order, and it is what every
  spreadsheet and importer expects. Note this is why the walk is `lazy()` and not `lazyById()`:
  `lazyById` chunks on `where id > last seen`, which is only sound when id is also the sort, and
  under a date sort it silently drops any later-dated row entered earlier.
- **The running balance is refused under a filter, in `LedgerExportOptions` rather than in the
  view.** A filtered set has holes and a running total over it is arithmetic about nothing. The
  modal greys the checkbox, but a hand-built URL is resolved to `false` server-side too — the
  same rule `LedgerController` already applies with `$filtered ? [] : …`.
- **Split rows are the default, and losing them is the option.** A split transaction exported as
  one line reads `— Split —` and its categories are gone; the stored `category_id` survives
  splitting untouched and must not be presented in its place. When splits *are* expanded, the
  balance lands on the row that completes the transaction and is blank on the others, because an
  intermediate figure would be a balance the account never held. A split carries an unsigned
  magnitude by design, so it takes the parent's direction.
- **The CSV writes a bare category name; the QIF writes `Group:Name`.** Not an inconsistency —
  `CategoryMatcher` resolves against the bare name when the file is imported back, so qualifying
  it in the CSV would break the round trip the export exists to serve. QIF has its own
  subcategory syntax, which Finuoso's `group_name` + `name` already fits exactly.
- **QIF, not OFX/QFX**, and the reason is what each format can carry. QIF holds a category, a
  memo, a cleared flag, native splits and transfers (`L[Account]`); a bank-statement OFX has no
  category field and no split representation, so it would export *less* than the CSV does, and
  its `FITID` has no home — `transactions.external_id` is written only by bank sync. A
  self-generated QFX is rejected by Quicken without an Intuit-issued FID. The matching caveat is
  stated in the modal: **Quicken (US) has not accepted QIF for bank or credit accounts since
  2005**; the real readers are GnuCash, Moneydance and Banktivity. Sized at ~140 lines with no
  dependency and no conformance burden — contrast the RFC 5545 folding that killed the ICS
  export in `docs/enactment-rules.md`.
- **`QifWriter` writes no BOM, where `CsvWriter` deliberately writes one.** Excel needs a BOM to
  read a headerless CSV as UTF-8; a QIF reader has no such convention and takes the bytes as
  part of the first record. Relatedly, **QIF defines no escaping at all** — it is line-oriented,
  and a newline inside a memo does not produce a wrapped field, it produces a garbage record.
  Values are flattened to a single line on the way out. That is lossy and it is the honest
  option; the alternative is a file that fails to parse.
- **`AccountType::Investment` maps to `!Type:Oth A`, not `!Type:Invst`.** A QIF investment record
  demands an action (Buy/Sell/Div/…) and a security name, and a Finuoso transaction is a plain
  dated cash movement with no lot behind it. An `Invst` header over records carrying no `N` line
  reads as a corrupt file.
- The round trip is pinned both ways in `LedgerExportTest`: an exported CSV re-imports through
  `CsvImportService` with every row resolving to the category it left with and fingerprinting as
  a duplicate, under the signed-Amount mapping *and* under the Debit/Credit one.
