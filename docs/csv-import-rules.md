# CSV import / export rules

The load-bearing reasoning behind both CSV importers, the exporters, and the shared seams under
`app/Support/Csv/` and `app/Import/` (`CsvImportService`, `TrackingCsvService`, `CategoryMatcher`,
`StagesCsvUploads`). The two importers differ deliberately: read the importer-asymmetry rule before
unifying anything. Read this before changing anything it covers.

## The seams

- **CSV import/export seams**: the format- and domain-agnostic halves live in `app/Support/Csv/`
  (`CsvReader::read/neutralizeFormula/parseNumber`, `CsvWriter::download` and `::downloadRows`:
  streamed, BOM'd, formula-neutralized) and `App\Http\Controllers\Concerns\StagesCsvUploads` (park an
  upload under a UUID token in a per-user dir, validate/resolve/discard it, prune stale ones).
  `ImportController` and `TrackingCsvController` both use the trait, differing only in
  `csvUploadDir()`.
  - **A registry (à la `app/Dashboard/`) pays for itself at a third import/export *pair*** with its
    own mapping step, preview and commit. Two do not need one, and neither does an exporter alone: the
    budget report's CSV and the ledger's CSV/QIF export add writers, not pairs. ROADMAP's QFX/OFX/QIF
    import is the pair that would bring it.
  - **The ledger importer's other half is not CSV at all** and lives in `app/Import/`, so bank sync
    asks the same questions of rows that never were a file: `ImportCategoryResolver` (the category
    tiers, in the order below), `DuplicateDetector` (both dedupe tiers for one batch) and
    `LedgerWriter` (the quota check and the owner-stamped insert, told its
    `source`/`status`/`external_id`). `CsvImportService` is *parse the cells, then those three*. A tier
    change belongs in `app/Import/`, where both sources inherit it; cell parsing (dates, the
    debit/credit sum, truncation) stays in the service.
  - `parseNumber()` reads a leading minus, wrapping parentheses **and** a trailing minus (`12.34-`, a
    common bank convention), and **refuses to guess** in three cases rather than return a plausible
    wrong number: an unbalanced paren (`(40.00` once stripped to `+40.0`), two negative markers on one
    value, and a comma that is not US thousands grouping (`1 234,56` once came back as `123456.0`).
    A refusal shows as the preview's "Not a number". Accepted cost: Indian-style grouping (`12,34,567`)
    is unparseable. Real decimal-comma support is a per-import locale option on ROADMAP, never
    inferred from one cell.
  - Both previews share `App\Support\CategoryMatcher` and the `<x-new-category-modal>` component.
  - Staging carries a token across **three HTTP requests** and then calls `Storage::path()` to hand
    the parser an absolute path, so it needs a persistent single-instance filesystem. That is why a
    per-request-container PaaS was rejected for hosting, and `s3` is not a drop-in replacement.

## The tracking importer

- **Tracking CSV rule**: the file is the on-screen grid (`Category,Jan..Dec`, section-heading rows
  with blank months). Import is a **merge**: a blank cell means "no value supplied" and leaves the
  stored amount alone, so a file can never wipe a year; an explicit `0` still stores 0. (The *user*
  can vacate one cell at a time from the preview: the vacated-cell rule.) A row whose twelve cells are
  all blank is skipped, so section headings need no special case.
  - **Signs are kept exactly as written**, so export → import is a true round trip
    (`TrackingCsvServiceTest::test_an_export_reimports_unchanged`).
  - The checkbox is `flip_signs` (renamed from `abs_negatives` with its meaning, so a stale posted
    form cannot inherit it), an explicit, **cash-flow-aware** flip. It runs in `applyFlip()` *after*
    the category resolves, so it cannot live in `parseMonths()`. **Not:** `abs()`, which folded a
    genuine credit (`+50.00` in such a file, stored as `-50.00`) into a charge with no way back.
- **Sign-convention rule**: a flip is useless if nobody ticks it, so the preview **reads the file's
  own convention and applies the flip itself**, separately for Cash Out/Transfer and for Cash In, since
  a file can be inverted in one section and not the other. A flip is a **linear negation**, so the
  minority of cells running the other way survive as the credits they were, whichever direction;
  `applyFlip()` treats both sections the same. **Not:** exempting Income from the flip: a negative
  Income cell is a legitimate credit, but so is a positive Cash Out cell, and the flip never destroyed
  that either.
  - Why it is worth a rule: since the credit rule (`docs/tracking-worksheet-rules.md`) a negative is a
    *legal* amount, so an inverted file imports with nothing red, just a year recorded as its own
    mirror image.
  - `App\Support\TrackingSignCensus` counts, over the values *before* any flip, the non-zero cells on
    a resolved row carrying a minus: Cash Out and Transfer in one bucket, Income in another, **judged
    independently**. Each has strict-majority verdicts over a floor of `MIN_SAMPLE = 4` signed cells
    (`readsAsMoneyOutNegative()`/`readsAsWorksheetSigned()`, `readsAsIncomeNegative()`/
    `readsAsIncomeWorksheetSigned()`). **Strict both ways**, so an even split answers neither and that
    section's banner says nothing; the floor stops three refunds in a short file reading as a
    convention. A **zero carries no sign** (counting zeros made four negatives a minority), and an
    **unresolved row has no cash flow** to be judged by.
  - `preview()` takes **`?bool $flipSigns`** and **`?bool $flipIncome`**, where `null` means "read
    that section and decide" (default `false`). `commit()` keeps **concrete `bool`s**, because the
    figures written must be the figures shown; letting a census answer again there could move a verdict
    between the last look and the write.
  - `TrackingCsvController::requestedFlip()`/`requestedIncomeFlip()` ask for `null` only on an
    **upload** whose box was left off: a default-off box left off expresses no intent, a ticked box is
    an instruction, and every re-post from the preview carries a concrete answer for both, so once
    figures have been seen nothing decides again. `hasFile('file')` is the "first preview" test.
  - The banner (`tracking/import/_sign-banner.blade.php`) includes one partial,
    `_sign-flip-section.blade.php` (five branches over flip × verdict, parameterized by label, field
    and noun), **once per section**, so either section can show any state alone.
  - Each section's control is a **submit that re-previews, not a checkbox**: a checkbox could be
    toggled and committed with no round trip, writing figures that are not the ones on screen, while a
    submit keeps the grid and the hidden `flip_signs`/`flip_income` fields in lockstep with no JS.
    `set_flip`/`set_flip_income` are read **before** their `flip_*` field, so which wins is a stated
    rule, not markup order. The first section sits above the mappings card, which makes its button the
    form's implicit submit: a stray Enter re-previews rather than committing.
- **Summed-destination rule**: several file rows may resolve to **one** category, and their amounts
  are **added together**, so a user whose other tool tracks Groceries, Restaurants and Coffee against
  one Food here has a way in. **Not:** an error per repeated destination. `preview()` is three passes:
  parse and resolve each row, bucket by destination in order of first appearance, then merge. An
  **errored row buckets alone**.
  - The flip is applied **per source before summing** (the same arithmetic, since every source shares
    the destination's cash flow), so the parts printed add up to the total.
  - A month blank in **every** contributing row stays `skip`, which keeps the merge semantics.
  - One `error` cell **poisons the whole merged month** rather than giving a partial sum.
  - The bound is **re-checked on the total**, since every part can sit inside `MAX_AMOUNT` while the
    sum does not.
  - The row payload carries `sources` (at least one), and `row` stays the **first** contributing raw
    index: the decision key the commit form posts, stable because `commit()` re-derives from the same
    file and mappings. `commit()` remembers an alias for **every** source.
  - The preview draws the parts as muted `.import-source-row`s (file figures only, no checkbox, since a
    sum is one write) above a `.table-secondary.import-total-row` that owns the states and checkbox. To
    drop a contributing line the user re-points its picker. **Not:** per-source checkboxes, which need
    a second implementation of the sum in the browser.
  - `duplicate_names` (on `match_key`, so case cannot dodge it) splits two kinds of merge: names the
    user *mapped* mark quietly, while the **same name arriving twice** (a repeated line, a subtotal
    above its own detail rows) takes warning styling. So **`mappings.*` must never gain a `distinct`
    rule**: two pickers on one category is the supported act.
- **Kept-cell rule**: a blank in the file over a value the worksheet already holds renders as
  **`kept`**, the stored figure in italics, not the em dash that means "nothing there". The case that
  matters is an amount *moved* to another row in the file: the vacated cell keeps the old value while
  the new row imports it, and the year counts the money twice.
  - `resolveStates()` also carries **`notable`**, true only when the file supplies that month on some
    *other* row. A file carrying only Jan–Mar leaves nine blanks on every row, and flagging all of them
    trains the user to ignore the mark.
  - Notable cells take `text-info`, the rest `text-muted`, and only notable ones reach
    `totals['kept']`. `kept` is not in `['new', 'changed']`, so `commit()` passes over it as over
    `skip`, unless the user says otherwise (the vacated-cell rule).
- **Vacated-cell rule**: a notable `kept` cell is *clickable*, and ticking it makes the import write a
  firm **`0.00`** over the figure it would otherwise leave behind; otherwise the blue mark names a
  double-count the user can do nothing about from the one screen that knows.
  - **It writes `0`, it does not delete the row.** An empty cell is where the ledger ghost re-offers
    its own figure, plausibly how the stale amount arrived. On the worksheet an absent row means *not
    tracked yet* and a stored `0` means *nothing happened* (the tracking rule in
    `docs/tracking-worksheet-rules.md`), which is the claim being made. A stored `0` also gets the
    dashed ledger-variance hint, so a ledger that still disagrees says so.
  - **Only notable cells offer it**, and the server re-derives the states and re-checks `notable`
    rather than trusting the post, so a hand-made `rows[n][zero][]` cannot zero a month the file
    leaves blank everywhere. That re-check *is* the enforcement.
  - **Off by default.** The import promises to write only what the file contains, and a blue cell can
    be a figure entered here by hand that the other tool does not know.
  - **The decision is an approval, not an amount**: `rows[{row}][zero][]` carries month numbers, so
    `commit()`'s re-derivation stays the only source of figures. It is read on the *preview* too
    (`TrackingCsvController::zeroesFrom()`), because Apply mappings and the sign banner re-post the
    form and an unread checkbox comes back unchecked.
  - The control is a visually-hidden checkbox whose label fills the cell (no script, no width taken
    from twelve narrow columns). Checked, the cell shows `0.00` on `--bs-warning-bg-subtle`, like the
    `changed` cell it now is. The tint goes on the **`td` through `:has()`**, since a label in normal
    flow cannot fill a table cell's height. `commit()` returns `array{written:int, zeroed:int}` so the
    flash says the zeroing out loud.
  - A zeroed cell is a *tracked* cell: `BudgetVarianceService` evaluates it (a `0` against an Income
    target tints), Avg/mo counts the month, and `TrackingCoverage` counts it. All three are the honest
    reading, not bugs to filter.

## Resolving a category

The tiers, in order: the file's own category column (`CategoryMatcher::resolve()`, then `suggest()`),
the user's payee rules, then the merchant tier. The CSV preview and bank sync ask them through
`ImportCategoryResolver`.

- **Category resolution rule** (`App\Support\CategoryMatcher`, shared by both CSV importers):
  `resolve()` is confident enough to apply silently: exact name (case-insensitive), then a stored
  alias, then equal *normalized* name (`&`→and, lowercased, non-alphanumerics stripped). `suggest()` is
  a guess the user must confirm: whole-string Levenshtein with a length-scaled tolerance, one name
  containing the other, or a shared ≥4-char word (ranked last via `TOKEN_PENALTY`). **A tie returns
  null**, which keeps the loose token tier honest. Nothing is written on a suggestion, but a suggestion
  is **preselected everywhere it applies**: on the ledger preview the per-row selects as well as the
  distinct card, which are rendered independently, so both render `category_id ?? suggested_id`.
  Confirming is leaving it alone and pressing commit, which the `Suggested` badge and the "just this
  once" checkbox are for.
- **Category rule (payee/memo) tier**: `App\Support\CategoryRuleMatcher` over `category_rules`, "if the
  payee or memo contains X, it's category Y", user-authored on `/settings/import-mappings`'s
  Categorization Rules card and **editable in place**, unlike an alias.
  - It runs only after `CategoryMatcher::resolve()` on the file's own category column has come up
    empty: the file's own claim about itself wins. It always runs whether or not a category column is
    mapped, since most bank exports carry none.
  - A pattern is a **literal, case-insensitive substring** of free text ("AMAZON" in "AMAZON.COM*A1B2C3
    SEATTLE WA"), not a name compared for equivalence. Rules are tried in `sort_order`
    (drag-reorderable) and the **first match wins**. A match is silent and confident like an alias, no
    badge, because the user authored it. Rules have no fuzzy counterpart.
  - **Not:** an MCC tier. A merchant category code is assigned by the acquirer and travels in the card
    network's authorization message, so it is *not present in a bank CSV* and cannot be derived from a
    descriptor. Do not re-plan it against a file-based importer.
- **Authoring a rule from the preview**: a rule is written where the descriptors are.
  `POST /accounts/{account}/import/rule` and `PUT …/rule/{rule}`, both `ImportController::saveRule`,
  are reached from **one button with two modes** in each row's Category cell, chosen by the row's own
  tier: nothing holds it → `+`, **add**; a rule holds it → a pencil, **edit that rule**.
  - A row whose own category column resolved gets neither, which is why `preview()` reports *which*
    tier answered: that tier outranks rules, so a rule there would sit inert. A row with a
    `Suggested`/`Seen before`/`Merchant` badge is offered Add.
  - Editing exists because **the preview is where an over-broad pattern is noticed**, and the pencil is
    the only place the rule that decided a row is named (a rule match is unbadged).
  - **The answer is a diff, not a list of claims.** An edit can lose rows, and a released row may fall
    to a lower rule the edited one was shadowing, so `saveRule()` runs `resolutions()` before and after
    the write and diffs. **Each changed row names whichever rule holds it now**, which is what its
    pencil reopens. Computed **server-side**, so tier precedence is never restated in the browser; the
    cost is two previews per write, and `TransactionClassifier::historyFor()`'s scan is the thing to
    watch (ROADMAP).
  - **An edit never reorders**: `sort_order` is untouched, so narrowing a pattern cannot promote the
    rule past one that was beating it.
  - **Nothing new is badged**, or the page would disagree with itself after a reload. The count message
    is the signal, counting rows the rule holds *now* plus a clause for rows an edit let go;
    `ruleStatusLine()` in `resources/js/import-preview.js` owns the copy and `import-preview.test.js`
    pins it.
  - Removal is Settings only: narrowing covers the mistake this dialog is for, and a delete would be
    the one destructive action on a screen of proposals.
  - The prefilled pattern is `App\Support\RulePattern::forPayee()`, which proposes
    `MerchantNormalizer`'s key and **verifies it against the payee**, returning a slice of the
    descriptor: the key turns punctuation into spaces (`7-ELEVEN 33812` → `7 eleven`), so the raw key
    would author a rule that fails on its own row. Verification finds a candidate's words **with any
    punctuation between them**, so `7 eleven` comes back as `7-ELEVEN`. A literal substring search
    could not span punctuation and fell back to the last word before it (`CHICK-FIL-A` → `CHICK`,
    `WAL-MART` → `WAL`, a rule that also files Walgreens). It takes the *longest* surviving candidate
    and refuses anything under three characters.
  - **Not** on this preview: auto-creating a rule from the picked category, or one pattern across
    several descriptors; every rule here costs an explicit click, so the list grows no faster than it
    earns its keep. Both exist, still behind a click, in the ledger's suggestion review (the
    suggestion-review rule in `docs/bank-sync-rules.md`), which also owns the one thing that can
    *withhold* a suggestion: `ImportCategoryResolver` drops a (merchant, category) pair the user
    dismissed there, for a CSV preview as much as a sync, inside the nothing-resolved branch.
- **Ledger-rule rule**: a rule is also written from the ledger, where a synced row is looked at, since a
  bank sync has no preview. **Three ways in, one writer** (`App\Services\LedgerRuleService`):
  - **From one row**, in the edit dialog. The same **one control with two modes** as the preview, chosen
    by the row: no rule matches it → *Always file payees like this…*, **add**; a rule does → the dialog
    names it ("Your rule “SHELL” files / would file this payee under Fuel") and offers **Edit rule**
    only, since a new rule goes last and could never beat it. The matching rule is re-matched as the page
    is drawn (`LedgerController::rowRules()`), not stored: no column says which rule filed a row
    (`resolved_via` keeps the tier), so the dialog says *files* or *would file*, never *filed*. The
    proposal is `RulePattern::forPayee()`, as on the preview.
  - **From a selection**, as a tick in the bulk Categorize dialog: "From now on, file payees like
    these here". Offered only when every selected row shares one pattern (`POST rules/derive` over
    `RulePattern::shared()`, the suggestion review's guarantee), never ticked for the reader, and not
    offered past `LedgerRuleController::DERIVE_MAX_PAYEES` different payees. The selection is read
    through `App\Support\LedgerSelection`, the bulk edit's own, so the rule's template and the rows
    written are one reading. Transfer legs and split rows never shape the pattern.
  - **The rule rides on its act.** The edit dialog's fields post with its form (`rule[...]`, handled in
    `TransactionController::update()`), and the tick with the batch (`TransactionBulkController`), each
    in one transaction, so Cancel writes neither and a refused rule writes no row. That is the split
    editor rule's reason for a section inside the dialog rather than a dialog of its own. **Not:** a
    rule modal opened from the edit dialog, the handoff the split editor rule records as a failure.
  - **A rule files into the dialog's own category**, so it is refused beside "— Uncategorized —" rather
    than dropped, and an edit that changes the picker moves the rule too. The editor says so before
    Save ("Will file into Groceries instead of Fuel"). An edit keeps its `sort_order`, as on the preview.
  - **The ledger can say what a pattern would claim before it is saved**, which the preview cannot:
    `GET rules/reach` counts the account's rows by where each sits now (already in the category,
    uncategorized, under other categories with an example payee, filed first by an earlier rule), and
    for an edit the rows it would let go. That is where an over-broad pattern shows itself, the job the
    preview's before-and-after diff does for one file. `reachLine()` in `resources/js/ledger-rules.js`
    owns the copy. Transfer legs and split rows are left out of every count: a rule files neither.
  - **A rule never re-files a row someone filed.** The one write beyond the rule is filing rows still
    *uncategorized* in this account that it now decides, behind a checkbox shown only when there are
    some, as Remember does in the review. Rows under other categories are counted and left; the review's
    manual run is where a rule matching an old row is offered (the suggestion-review rule).
  - **A second rule with the same pattern on the same field is refused**, not appended: it could never
    decide a row, since the first always wins. The preview's add does not check this; the ledger's does.
- **Concept rule** (`App\Support\Data\CategorySynonyms`, `CategoryMatcher::conceptMatch()`): the
  matcher can compare *meaning*. Every other `suggest()` tier compares letters, and no threshold
  reaches a synonym: `Restaurants` is ten edits from `Dining Out` with no shared token, `Healthcare`
  thirteen from `Medical & Dental`.
  - **A concept is consulted first and outranks every spelling tier**, since agreeing in meaning is
    stronger evidence. It lives in `suggest()` and **never** in `resolve()`: the map is our opinion
    about English, and `resolve()` reflects a user's decision or a typographic identity. Keys are
    `CategoryMatcher::normalize()` output; `CategorySynonymsTest` asserts every key survives its own
    normalizer, the only guard against a tier that silently stops firing.
  - **A tie falls through rather than refusing**, the opposite of `suggest()`'s own tie rule: there,
    choosing between two equally close spellings is worse than asking; here the concept failed to
    narrow it and the tiers below may still help. (`insurance` carries only the bare word, so the
    Insurance label falls to containment and picks `Car Insurance` over `Health Insurance` on length,
    an accident left standing rather than fixed by inventing a preference.)
  - **A bank feed's category is matched by meaning alone** (`suggestByMeaning()`, asked for by
    `ImportCategoryResolver::forUser(feedNames: true)`; bank sync only). Plaid's "Taxis and ride shares" is one
    letter from "Taxes", and the spelling tiers filed Uber there. A file's column is typed by a person, whose
    near spelling is evidence; a feed's vocabulary is fixed, so what it means can be listed
    (`CategorySynonyms::FEED_NAMES`). That list is **one-way**: it never reads the user's own names, where a
    "Coffee" category would tie with their "Dining Out". `SampleCategoryCoverageTest` runs every Plaid name
    against the starter categories.
  - **Authoring rules.** An ambiguous word belongs to no concept (bare "gas", bare "food"). Two of one
    user's plausible categories must not share a concept a label points at (`pharmacy` is its own so
    Healthcare cannot tie between "Medical & Dental" and "Pharmacy" in the sample pool). The map is
    **ours, stated and unsourced** (the `MarketAssumptions` footing): nobody to appeal to when an entry
    is wrong, which is why a concept only ever produces a suggestion.
  - On the merchant path (`TransactionClassifier`) a concept answer is accepted and a **fuzzy one is
    not**: against a closed seventeen-label vocabulary a spelling coincidence is no evidence. It
    reports `VIA_MERCHANT_CONCEPT` and the preview badges it **Likely match**, so the weakest tier does
    not wear the strongest badge.
- **Merchant-category rule** (`App\Support\TransactionClassifier`, `App\Enums\MerchantLabel`,
  `App\Support\MerchantNormalizer`, `App\Support\Data\MerchantLexicon`): the last tier, and the only one
  that reads the **payee** with no help from the user. Most bank exports carry no category column, so
  without it every row of such a file lands Uncategorized.
  - **The guess is in the label, not in the mapping.** `payee → label` is inference, so it never
    resolves; `label → category` is a decision the user authored, so it resolves like any alias. The
    composite is a **suggestion** (preselected, badged, confirmed by being left alone) in
    `suggested_id`, never `category_id`, so a statistical tier did not loosen `resolve()`.
  - **The label set is not a standard.** The seventeen labels are one synthetic dataset's vocabulary
    (the bundled-merchant-data rule), named `MerchantLabel` and `AliasSource::Merchant` so nothing
    implies otherwise. **MCC** (ISO 18245) is a real merchant standard but never arrives in a CSV.
    **COICOP 2018** classifies consumption *by purpose*, which is what a budget category is, and
    anchors `config('finuoso.sample_categories')`.
  - That separation is the rule: a label says *what kind of business took the money*, a category
    *what purpose it served*, and they disagree (Walmart is one merchant and a basket of groceries,
    clothing and a lightbulb). The pool is never named after the labels and the labels are never bent
    toward the pool; `category_aliases` is the join. One **coverage invariant** holds them together:
    `tests/Unit/SampleCategoryCoverageTest.php` asserts every label resolves or suggests *something*
    against the sample pool, so a data source with a label the pool cannot house fails loudly.
  - **Two tiers inside it, best first.** **The user's own history** (this merchant, filed by this user
    before) is the most specific evidence, needs no bundled data, and improves as the ledger fills. It
    reads only *categorized* rows and **refuses a tie**. Then the **bundled merchant table**, answering
    in a label resolved onto a category through the alias tier.
  - **The mapping is `category_aliases`, not a table of its own.** A label is exactly what that table
    stores ("this foreign name means that category of mine", unique per user on a normalized key, not
    scoped per importer), so `CategoryMatcher` needed no change. Where naming already agrees the
    mapping is **free** (tier 1 matches by name and `CategoryAlias::remember()` refuses the redundant
    alias); **many labels to one category** is native (`unique(user_id, alias_key)`); and Import Memory
    already manages the row. The nullable `source` column (`App\Enums\AliasSource`) is **display
    only**.
  - **Nothing is seeded or authored up front.** A label is asked about on the **import preview**, where
    it is visibly costing the reader rows; the concept tier answers most labels with no mapping at all.
    `ImportController::unmappedLabels()` returns a row count and the rows per label, feeding a card
    shaped like "Categories Found in File" (same New… button, `#newCategoryModal`, `createCategory()`
    branching on `data-cat-kind`); the choice posts as `labels[<Label>]` and `rememberLabels()` writes
    it on commit. **Not:** a settings card of seventeen pickers for a residue of one or two.
  - **The label card excludes any row the file already gave a category name, resolved or not.** The
    classifier answers whenever `suggestedId` is null, so one row can satisfy both cards, and their
    fan-outs (`fanOut()`/`fanOutLabel()` in `import-preview.js`, each writing into the row's
    `rows[N][category_id]` on `change`) would silently race, the last card touched winning. The
    exclusion carries the service's own precedence (the name tier before the classifier) into card
    visibility, and the per-row `data-label` attribute carries the same condition so an excluded row's
    select is out of a label's reach.
  - **"N rows" is a popover, on both cards**: `ImportController::affectedPayees()` and
    `unmappedLabels()`/`distinctCategories()` carry a **payee-only, deduped** list per group, never date
    or amount, because a repeat merchant is most of why a count runs high. Capped at 30 as a payload
    limit; `resources/views/import/_affected-rows-popover.blade.php` sets
    `data-bs-custom-class="rows-popover"`, and `.popover.rows-popover .popover-body` grows then scrolls,
    as `.note-popover` does. `importCategories.init()` uses Bootstrap's popover with `trigger: focus`,
    since nothing inside it is clickable.
  - Asking on the preview is what makes the alias **honest**: an alias resolves *silently* ever after,
    so the user must have been shown the word they agreed to. Confirming a *row* suggestion therefore
    learns nothing (`MerchantSuggestionImportTest` pins it) while choosing on the label card does. A
    label that maps to nothing is reported (`suggested_label` survives with a null `suggested_id`,
    feeding "we recognized these, map them"), a different and fixable problem from an unknown merchant.
  - **The direction guard is one-sided.** An Income label is withheld when the money went *out*: a
    paycheck offered against a grocery run is this tier's loudest failure. An expense label on money
    arriving is an ordinary refund and is kept. Direction comes from the signed amount.
  - **A payment to a person is not guessed at.** Money *sent* through Zelle, Venmo or Cash App
    (`MerchantNormalizer::isPeerPayment()`; the `VENMO *SHOP` merchant form excluded) names who was
    paid and nothing about what for, and the lead-in strip reduces it to a bare name the bundled table
    answers with Transfer. **Not:** Transfer, the same guess in another word. The classifier answers
    `VIA_PEER`: no category, no label, and the preview says *Payment to a person*. History still
    answers, because the key keeps the recipient, **except** for a descriptor naming nobody, whose key
    is the app itself. `RulePattern::forPayee()` proposes the recipient before the merchant walk, which
    would stop at the app (`CASH APP*JANE DOE*` → `CASH APP`).
  - **A payment to a credit card is not guessed at either.** `MerchantNormalizer::isCardPayment()` knows the
    wording of both sides ("AUTOMATIC PAYMENT - THANK", "CREDIT CARD 3333 PAYMENT"), and only the user's
    own history answers. **Why:** "payment -" was stripped as a lead-in, the merchant left was "thank", and
    the table's Transfer label put a $2,078.50 card payment under Transfer to Savings, with a rule for any
    payee containing THANK offered beside it. The words now stay in the key. Pairing the two sides as one
    transfer is on the ROADMAP.
  - **The Transfer label does not mean savings.** `savings` is its own concept: the label covers loan apps
    and money sent to people, so it reaches a category called Transfers and never one called Savings.
  - **A structural limit**: the candidate walk only ever **shortens the descriptor**, so a table entry
    *more specific* than the descriptor is unreachable (`DELTA AIR` cannot find `delta air lines`). It
    costs coverage, not correctness.
- **Bundled merchant data rule**: `MerchantLexicon` is **generated and committed**, written only by
  `php artisan finuoso:build-merchant-model <csv>`, on the `MarketAssumptions`/`Glidepath` footing: a
  `final class` of `private const` arrays with `asOf()` and `source()`, since the repo has no runtime
  data *file* precedent and `.dockerignore` excludes `storage/app/*`. An immutable class-const array
  lives in opcache shared memory: 1,107 phrases, ~45 KB, and a full 2,000-row import
  (`CsvReader::MAX_ROWS`) classifies in **~50 ms**. No queue, no job, no service. **Not:** a 268 MB
  ONNX sidecar on a 2 GB / 1 vCPU host.
  - **The licensing footing is the opposite of `MarketAssumptions`'.** That class states its own
    figures; this one redistributes a dataset that is **MIT**, which permits it **on condition of
    attribution**, so the notice naming DoDataThings and the license is part of the generated file and
    `MerchantLexiconTest` asserts it.
  - **The data is synthetic, and that sets the ceiling.** It is ~500 real US merchant names in
    generated noise across eight statement formats. The model card's "99.9% accuracy" measures only that
    the generator is learnable, and the build's own holdout figures (93.5% answered, 99.2% right, in the
    generated docblock) say the table is *self-consistent*. The honest number is a hand check: **19
    descriptors written from real US statements, 14 answered, 14 correct, 0 wrong**, abstaining on
    Delta, a Zelle payment, an unknown local shop and Acme Markets. Zero false positives is what
    matters, since every answer is put in front of the user.
  - **Mining rule 1: a phrase is judged on money going out.** The dataset labels a refund by direction
    ("Payment Refund: NETFLIX" is *Income*), so pooling both directions split every refunded merchant
    and the purity floor dropped Netflix, Spotify, CVS and Uber, invisibly to a holdout with the same
    split. The debit side decides; the credit side is consulted only when there is no debit side
    (an employer's payroll line).
  - **Mining rule 2: a phrase must be a name, not the first word of a sentence**, proven by *standing
    alone* as a whole descriptor or by *various* continuations. Standing alone only let nothing through
    for `UBER *TRIP <CITY> <CODE>`; counting prefixes without variety made *advance* Transportation
    ("ADVANCE AUTO PARTS"), *account* Fees and *acme* Income, so Acme Markets would be offered as a
    paycheck. Adding variety raised holdout coverage from 83.6% to 93.5% while shrinking the table.
  - **Mining rule 3: purity is 0.85, not higher**, because this tier only suggests: CVS is 88%
    Healthcare and 11% Shopping, useful to offer and wrong to act on. A short stopword list and a
    "must contain a letter" test finish it; the latter keeps the fuel brand **76** out, which would
    match any descriptor opening with a number and be stored as an integer array key.
  - `MerchantNormalizer` is **not** `CategoryMatcher::normalize()`, which strips spaces outright; here
    word boundaries are the signal and the key must shorten a word at a time. A standalone digit run is
    stripped only at **three digits or more** (store numbers run to four or five; shorter turned
    `7-ELEVEN` into *eleven*). The lead-in strip runs **twice**, lazily and then greedily after cleanup,
    because noise often interrupts a lead-in (`Online Transfer 00665861407 to Brokerage`). One pass
    produced a key that re-normalized differently from itself; `MerchantLexiconTest` pins that every key
    survives its own normalizer.
- **Import alias rule**: `category_aliases` (`user_id`, `category_id`, `alias`, `alias_key` unique per
  user) remembers "this foreign name means that category", so a recurring import resolves with no work
  the second time. Written on **commit only**, for rows actually imported, and only for names that did
  *not* already resolve. A per-mapping "just this once" checkbox opts out. **Not scoped per
  importer**: a name learned from a bank export resolves in a tracking import too. Managed on
  `/settings/import-mappings` (Import Memory), where a row can be repointed or forgotten.

## The ledger importer

- **Remembered-layout rule**: `import_layouts` remembers the ledger importer's **column mapping**
  (seven column indices plus `flip`), so a monthly bank export is mapped once. It is the shape half of
  import memory, beside the alias rule's name half. There is little else to remember: the date format
  is detected per value across `DATE_FORMATS`, the delimiter is fixed in `CsvReader::read()` and one
  header row is assumed. Re-check that before adding a knob (the per-import locale option is the live
  candidate).
  - **The key is `(account_id, signature)`.** The signature (`App\Support\ImportLayoutSignature`,
    sha256 over the trimmed, lowercased, whitespace-collapsed header cells) makes an added or renamed
    column a **miss** rather than a stale hit: a mapping is column *indices*, and a shifted column would
    import a column of nulls silently. A changed header is a different key, so the fallback is
    `guessMapping()`, and there is no staleness check because there is no stale row. The **account** is
    in the key because `Date,Description,Amount` is generic, and two institutions can emit it with
    *opposite* sign conventions.
  - **Three tiers, `resolve()` against `suggest()` again.** This account's own layout for this header
    is a decision already made, so it is **applied** and reported by the Column Mapping card's
    collapsed title. The same header under **another** account is a **guess** (matching headings are
    not proof of one institution, and the sign is the half that would be wrong), preselected behind a
    warning banner **naming the source account**. Anything else falls to `guessMapping()`. A borrow
    carries `flip` with the columns, since a wrong flip is visible on the preview and a half-borrowed
    layout would make the user re-answer the banner's question.
  - **A disagreement among other accounts borrows nothing**, as `suggest()` refuses a tie. Several
    accounts *agreeing* is one answer, so `ImportLayout::resolve()` groups by mapping, not row count.
  - **Written on commit, with the alias rule's opt-out**: `remember_layout`, checked by default,
    carrying `form="commitForm"` so it rides the commit and not the Apply Mapping re-post, and gated on a
    preview existing. **No explicit Save button**: under a signature-scoped key a one-off file writes its
    own row and cannot clobber a good one. An accepted borrow is saved as *this* account's own, so it
    stops asking.
  - The borrowed banner renders **only when nothing was posted**: once the user has pressed Apply
    Mapping the answer on screen is theirs.
  - The Column Mapping card **collapses** once the mapping is no longer an open question
    (`ImportController::preview()`'s `$mappingCollapsed`), with an **Edit Mapping** button (plain
    `data-bs-toggle="collapse"`). It collapses on a mapping just posted via Apply Mapping, and on an
    **own** saved layout at first load (titled "(using the column layout you saved)"), both only for a
    *complete* mapping. A **borrowed** layout stays open: it is a guess being offered.
  - A **headerless** file makes its first data row the signature, which differs on every download, so
    it simply misses. The settings card scopes through `Account::visible()`, so with **Accounts off**
    the card is gone and every row survives. Listed by `CategoryAliasController::index` and forgotten
    through `ImportLayoutController`; no update endpoint, since re-mapping on the next preview
    overwrites the row.
- **Dedupe rule**: the ledger importer flags a row it believes you already have in two tiers, and
  neither decides for you: both leave the row **unticked** and tinted `table-warning`.
  - **Exact** (`Likely duplicate`): `transactions.fingerprint`, sha256 of `date|amount|normalized
    payee`, **frozen at import**. `Transaction::booted()` recomputes it on an edit only for a row whose
    `source` is neither `Import` nor `Sync`. A manual row is identified by what it says now; an imported
    row by what the bank sent, which the bank keeps sending however the row is renamed here. Recomputing
    on every edit made a renamed row come back **ticked and unflagged** on the next overlapping import.
    **Do not "fix" the freeze back into consistency**: a stale-looking hash on an imported row is the
    point.
  - **Near-match** (`Possible duplicate`, `App\Import\DuplicateDetector::flagNearMatches()`): a row the
    exact tier missed, with the same amount (as `Money::plain()` strings) as an existing row in the
    account dated within `NEAR_MATCH_DAYS` (3, for posting lag). It catches a hand-typed entry the bank
    exports under its own payee, and rows renamed before the freeze; a CSV row carries no
    `external_id` (only bank sync writes one, `docs/bank-sync-rules.md`). Matching is **one-to-one**,
    **nearest date first** across the file, so two genuine $5 coffees cannot both be written off against
    one. Rows whose fingerprint appears in the file leave the pool first. The badge names the matched
    row, because the reader judges this tier.
  - So in `LedgerExportTest`'s round trip, an imported row renamed before export lands in the
    near-match tier on re-import, not the exact one.
- **The opening-balance rule applies to an imported file** (`docs/bank-sync-rules.md` owns it). A
  ledger's starting balance already holds every row dated on or before `balance_as_of`, the day it was
  stated for, so `CsvImportService::commit()` hands the rows it writes to `App\BankSync\OpeningBalance::absorb()`, in
  the write's own transaction: those rows lower the starting balance, `started_on` moves back to the
  day before the oldest of them, and today's balance, Cleared and a linked goal's pace stay put. Rows
  dated later move the balance as ever.
  - **Why:** a ledger opened at today's balance and then given a year of history counted that history
    twice, and a savings goal linked to it changed pace over money that had not moved.
  - **The preview says so first.** A note above the rows names the date and counts the *checked* rows it
    speaks for, following the ticks (`data-in-opening`, decided by `OpeningBalance::covers()`, which
    `absorb()` uses too).
  - **Rows typed by hand are left out**: a backdated entry still moves the balance. That is undecided
    rather than an oversight.
  - **Deleting one of those rows moves the balance by its amount**, as deleting a bank feed's row does:
    neither has a rule that gives the amount back to the starting balance.
  - **Several files come out right in any order**, as does a row left unticked and imported afterwards:
    `started_on` moves back, `balance_as_of` does not, and only the second is compared.
  - **Limit: a ledger whose start had moved before `balance_as_of` existed** keeps the moved date, because
    the original was not recorded, so later history imported into it still counts on top. Its owner
    corrects the starting balance in Edit Account.
  - **Limit: deleting imported rows and importing them again.** The delete moves the balance and the
    import does not move it back, so it stays off by those rows until the starting balance is corrected.
    It goes with the undecided delete above.
- **A user with Accounts off is not a second-class importer.** They have no ledger, so their way in is
  the worksheet importer plus `/backfill`'s bulk adoption. Any new import front door serves both kinds
  of user.
- **Importer asymmetry**: three deliberate differences. Do not unify them.
  - **An unresolved name**: on the tracking worksheet it is an **error** that blocks the row, because
    `category_id` is the key of the write; in the ledger it is **Uncategorized** and imports.
  - **Sign**: the ledger importer takes direction from the *column's role* (debit out, credit in) and
    honours the sign written **inside** each, as a signed sum of both columns, so a refund reported as a
    negative debit is an inflow and a `0.00` debit beside a blank credit is a real `$0` row. **Not:**
    `-abs($debit)`/`abs($credit)`, which counted a refund as a second charge. The tracking importer
    takes the file's signs verbatim and flips only by cash flow. The ledger's `flip` checkbox means
    something only for a single signed Amount column and is `x-bind:disabled` in Debit/Credit mode; a
    file labelled from the bank's side is fixed by swapping the two selects.
  - **The merchant tier is the ledger importer's alone**: the worksheet file is a category grid with no
    payee column.

## The ledger export rules

`App\Support\Csv\CsvWriter` has three callers: `TrackingCsvController`, `ReportController@exportCsv`
and the ledger export. `CsvWriter::downloadRows()` is a sibling of `download()` that takes no header
row, because the budget report is six datasets with a heading and column row per block (the report
export rule in `docs/budget-planner-rules.md`). `download()` delegates to it, so the BOM, the
`fputcsv` arguments and `sanitize()`'s formula-injection guard live in one place.

The ledger's Export modal (`LedgerExportController`, `App\Services\LedgerExportService`) writes CSV or
QIF, the first format that is not CSV: a second *writer* beside `CsvWriter`, not a pair.

- **The export shares the ledger's filter; it does not restate it.** `App\Support\LedgerFilter` owns
  the five clauses, the validation rules, the `$filtered` derivation and the modal's summary, and
  `LedgerController` and `LedgerExportController` both read it. An export that disagrees with the page
  it was launched from is a wrong answer with nothing on screen to compare it against. "Current
  filter" is the ledger's own query string forwarded.
- **A category filter matches on split rows, so a filtered split export emits every split of a matched
  transaction.** The transaction is the unit that matched; half of it sums to nothing the user can see.
- **Exports are date-ascending, though the screen is date-descending**: a running balance means
  nothing in any other order, and it is what every spreadsheet expects. So the walk is `lazy()`, not
  `lazyById()`, which chunks on `id > last seen` and under a date sort drops a later-dated row entered
  earlier.
- **The running balance is refused under a filter, in `LedgerExportOptions`**, not the view: a filtered
  set has holes. The modal greys the checkbox and a hand-built URL resolves to `false` server-side, as
  `LedgerController` does with `$filtered ? [] : …`.
- **Split rows are the default, and losing them is the option.** A split exported as one line reads
  `— Split —`; the stored `category_id` survives splitting and must not be presented in its place. With
  splits expanded, the balance lands on the row that completes the transaction and is blank on the
  others. A split carries an unsigned magnitude and takes the parent's direction.
- **The CSV writes a bare category name; the QIF writes `Group:Name`.** `CategoryMatcher` resolves the
  bare name on re-import, so qualifying it in the CSV would break the round trip. QIF has its own
  subcategory syntax, which `group_name` + `name` fits.
- **QIF, not OFX/QFX.** QIF holds a category, a memo, a cleared flag, native splits and transfers
  (`L[Account]`). A bank-statement OFX has no category or split, so it would export *less* than the CSV,
  and its `FITID` has no home (`transactions.external_id` is bank sync's). A self-generated QFX is
  rejected by Quicken without an Intuit-issued FID. The modal says **Quicken (US) has not accepted QIF
  for bank or credit accounts since 2005**; the real readers are GnuCash, Moneydance and Banktivity.
  About 140 lines with no dependency (contrast the ICS export cut on sizing in
  `docs/enactment-rules.md`).
- **`QifWriter` writes no BOM**, where `CsvWriter` writes one: Excel needs it to read a CSV as UTF-8,
  and a QIF reader takes it as part of the first record. **QIF defines no escaping**, so a newline in a
  memo produces a garbage record; values are flattened to one line, lossy and honest.
- **`AccountType::Investment` maps to `!Type:Oth A`, not `!Type:Invst`.** An investment record demands
  an action and a security, and a Finuoso transaction is a plain cash movement; an `Invst` header over
  records with no `N` line reads as corrupt.
- `LedgerExportTest` pins the round trip both ways: an exported CSV re-imports through
  `CsvImportService` with every row resolving to its category and fingerprinting as a duplicate, under
  the signed-Amount mapping *and* the Debit/Credit one.
