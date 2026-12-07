# Bank sync rules

Transactions pulled from an aggregator instead of uploaded as a file — 0.3.0's headline, built on
master from 2026-10-21 while the `0.2.x` line ships (see "A patch line that carries features" in
the hosting operator's runbook). One adapter today, **SimpleFIN Bridge**, the one a self-hoster
needs nothing to offer; the engine is built for several, **one offered at a time**: an
environment offers exactly one (`BANK_SYNC_PROVIDER`), and on a pivot the other is **drained**
rather than cut off. A second adapter, Teller, was built for the hosted instance and removed
when the service shut down (the Teller note below). Everything is off until `BANK_SYNC_ENABLED=true`. Connections are made,
repaired, linked and disconnected on the Accounts page's **Bank connections** card
(`BankConnectionController`, drawn from `App\BankSync\ConnectionsPanel`) or with
`finuoso:bank-connect`, both over `App\BankSync\BankConnector`, and synced by the scheduler,
the card's **Sync now** or `finuoso:bank-sync --now`. What is still to build is in ROADMAP's bank
sync entry.

Code: `app/BankSync/` (contract, registry, engine, adapters), `app/Import/` (the half shared with the
CSV importer), `App\Jobs\SyncBankConnection`, the `bank_connections` / `remote_accounts` /
`remote_transactions` tables. Read this before changing any of it.

- **Provider contract rule.** The engine knows an aggregator only through
  `App\BankSync\Contracts\BankDataProvider`, and an adapter **translates and does nothing else**:
  provider shapes into `ProviderAccount` / `ProviderTransaction`, amounts into Finuoso's
  inflow-positive sign, errors onto exactly three exceptions — `ProviderAuthFailed` (the credential
  is dead; the connection needs its owner), `ProviderUnavailable` (transient; retried),
  `ProviderRateLimited` (the next scheduled sync is the retry). An adapter never touches the
  database, never truncates or sanitizes (`BankSyncer::clean()` does that once, for every
  provider), and never decides what reaches the ledger. What it cannot read it reports as absent
  (a date that does not parse is no date) rather than throwing, and `BankSyncer::screen()` then
  drops, once and with a warning, whatever **the schema cannot hold**: an id past its column, an
  amount that is not finite or past `DECIMAL(12,2)`, a date past `DATE`, a posted row with no
  posted date. It tests the columns' limits and never plausibility. Before it, one such value
  rolled back the whole mirror, and since the provider sends the same row on every sync, a
  single value stopped the connection for good. Its limits are *stated* in
  `ProviderCapabilities` — window per request, history depth, minimum interval, whether revoke
  exists — and the engine adapts: it chunks windows, caps history and spaces syncs from those
  numbers rather than from SimpleFIN's. That is what makes a pivot one class plus a
  `ProviderRegistry::TYPES` line. Whether a provider is offered or served is configuration (the
  next rule) plus the adapter's own `isConfigured()`, never membership in `TYPES`, because a
  connection made through a provider later switched off still has to resolve its adapter. **The contract is checked, not trusted**: every adapter's test uses
  `Tests\Support\ProviderContractTests`, which pins what the engine relies on and never
  re-checks — ids unique per account, every row on a reported account, pending exactly when there
  is no posted date, cents, ISO currencies, only the adapter's own hosts, and the status codes onto
  the three exceptions with no secret in any message. Its first run caught SimpleFIN retrying a 401.
  A new adapter that passes it, plus its own mapping tests, needs nothing from the engine — the
  Teller adapter was the proof that it doesn't, until it was removed with the service.
- **Offered-and-served rule.** Two questions, and the registry answers them separately.
  **Served** (`ProviderRegistry::served()`): every provider whose switch
  (`finuoso.bank_sync.providers.<key>.enabled`) is on and whose `isConfigured()` holds — its
  existing connections sync, reconnect and revoke. **Offered** (`offered()`): the *one* served
  provider a new connection is made through, named by `finuoso.bank_sync.provider`
  (`BANK_SYNC_PROVIDER`, default `simplefin`), or null, with one logged warning saying why. Exactly
  one, decided 2026-10-21: two at once would need a provider picker, two sets of failure modes to
  support, two categorization behaviors (one provider sends categories, SimpleFIN does not) and mixed
  billing on the hosted instance, for a choice no user is equipped to make. The hosted instance and
  a self-hoster may offer different ones. A **pivot** renames the offered provider and leaves the old
  one switched on: its connections keep syncing (**the drain**) while each owner moves their
  ledgers over (the handover rule), and switching it off ends the drain. `connect()` names the
  provider whose flow collected its input and is refused unless that is the offered one, so a form
  rendered before a pivot cannot hand a SimpleFIN token to the new provider; `reconnect()` asks `served()`, so
  a draining connection stays repairable. The sync skip guard asks `served()` too — it asked
  "offered" for a day, which under this rule would have stopped every user's sync at the moment of
  a pivot.
- **Per-user credential rule.** There are two kinds of secret and they never share a home. A
  *user's* credential is whatever `claim()` returned — a SimpleFIN Access URL's basic-auth pair, or
  a widget provider's access token — stored encrypted on **that user's connection row** and handed back to the
  adapter verbatim. An *application's* credential — a provider's application id, client secret or mTLS
  certificate — is the operator's, lives only in env/config (`finuoso.bank_sync.providers.<key>`), is read by the
  adapter itself, and is never written to a row. `isConfigured()` is the app half's switch: an
  enabled provider whose application credentials are missing is neither offered nor served, the way Google
  sign-in disappears without a client id. SimpleFIN has no app half at all, which is the whole
  reason it is the self-hosters' provider; a provider with an app half can be offered by a
  self-hoster only by bringing an account of their own with it. One user may hold several
  connections — a Bridge token already spans many banks, a widget enrollment is usually one bank —
  capped at ten (`limits.rows`), and the cap is asked
  **before** a claim, because a SimpleFIN setup token works once and refusing after claiming it
  would spend it on nothing. The cap counts **live** connections only
  (`BankConnection::quotaQuery()`): a disconnected row is kept for its identities and makes no
  request, and counting it spent a user's ten connections for good on ordinary disconnects.
  This holds only because a disconnected row can never be reconnected (next rule). Whoever holds `APP_KEY` can decrypt every connection; the privacy
  policy says so in the user's terms ("Who can read a bank credential"), and the hosting operator's hardening checklist
  in the operator's.
- **Connect-flow rule.** How a user obtains `claim()`'s input is the adapter's to state, in
  `connectFlow()` (`App\BankSync\ConnectFlow`): **Paste** (SimpleFIN — a token from the provider's
  own site) or **Widget** (a vendor's link widget, such as Plaid Link — the provider's script runs in our
  page and hands back a structure, which is why `claim()` takes an array). A widget's `cspSources` are the provider's
  declaration of what the Content-Security-Policy must allow, and only on the page that hosts it.
  A Paste flow also states its **steps** (`ConnectFlow::$steps`, and `$repairSteps` for a
  Reconnect): what to do at the provider before there is anything to paste. The modal was one
  box labelled "Setup token", which assumes the reader already has a Bridge account, knows it is
  a separate paid service, and knows what a setup token is — nobody does the first time. The
  steps name **nothing on the provider's signed-in screens**, which we cannot see and it can
  change (the help corpus's no-invented-layouts rule), only what its public pages say; the price
  is the Bridge's own front page as read on 2026-11-14.
  A Paste flow may also state its **token's shape** (`$tokenShape`, `base64-url` for SimpleFIN):
  `resources/js/bank-token.js` strips whitespace from the pasted field and, for a known shape,
  says when the paste is an address or is cut short — a token works once and is copied out of
  another site, so those are the ordinary mistakes. It is **a hint and never a refusal**: the
  form still submits and `claim()` decides, so a wrong guess in the browser cannot stop a token
  the server would have taken.
  The console renders any flow from its `consoleField` / `consolePrompt` — so a new provider needs
  nothing in `finuoso:bank-connect`, and the Accounts page renders the same object.
  `connectFlow($repairing)` is handed the stored secret of a connection being reconnected, so a
  widget that repairs in place can say which (an update mode keyed on the provider's enrollment
  id); what it adds
  is rendered into the page, so it may be an identifier and never a credential.
- **Widget rule.** A widget's answer travels through the browser, so on its own it proves nothing:
  anything the page can post, a hand-made request can post too. Three pieces close that.
  **The page widens only its own CSP**: `ConnectionsPanel` collects the `cspSources` of every widget
  it draws (the offered provider's, and each Reconnect — which may be a draining provider's) and
  `AccountController` hands them to `App\Support\CspAllowances`, a scoped holder `SecurityHeaders`
  reads after `$next()` and **spends** (`pull()`), because a process serving several requests keeps
  a scoped instance and the next response must not inherit the widening. It admits only `https`
  origins on a fixed set of directives — never a keyword, which would undo the policy on that page —
  and a directive the policy does not state (`frame-src`) starts from `'self'`. **The answer is
  bound to a nonce we issued**: `App\BankSync\WidgetNonces` puts one per page load into the setup
  option the flow names (`ConnectFlow::$nonceOption`), keeps the last five in the session (two
  tabs must not refuse each other) and spends it on the post, before the provider is asked
  anything. **The provider proves the rest**: `BankDataProvider::verifyConnect()` checks its own
  signature over that nonce and the answer (Teller's was Ed25519 over the nonce, token, user,
  enrollment and environment, by a key from its dashboard) — or, for a provider whose answer is
  a short-lived public token, the server-side exchange of that token is the proof — and
  `BankConnector::connect()`/`reconnect()` call it whenever they are handed a nonce. The page always
  hands one; the console never does, since its operator pastes a credential by hand and is the
  trusted party. The answer itself posts as JSON through a plain hidden form (`#bankWidgetForm`,
  `resources/js/bank-widget.js`), not a modal, so its redirect and flash are every other card
  action's; its shape stays the adapter's business, decoded with a depth limit and handed over.
  `bank-widget.js` holds the one provider-specific line — how each vendor's setup call is spelled.
- **Reconnect-and-link rule.** Every lifecycle change goes through `BankConnector`, so the console
  and the coming Accounts page cannot disagree. A dead credential is **repaired in place**
  (`reconnect()`: new credentials on the same row, Active again, links and identities intact) —
  never by a second connection, which used to leave the ledger links stranded on the dead one,
  since a ledger has exactly one feed. A **live** feed keeps its ledger and linking another to it is
  refused (`BankConnector::keeps()`, which the console's ledger picker asks too); a feed from a
  connection that is no longer Active gives its ledger up to whoever links it next, in one
  transaction, and so does a live feed on a **retiring** provider when the new feed is on the
  offered one — the drain, which lets a user move one ledger at a time while the old connection
  keeps syncing the rest. A draining connection left with nothing linked is skipped rather than
  synced, since it would only spend its owner's provider quota. `disconnect()` releases the links, wipes the credential, revokes it
  where the provider allows, and **keeps the written rows**, as the record of what the connection
  brought in; every row it never wrote (staged, pending, held, dismissed, vanished) is deleted,
  since a connection that can never be reconnected can never promote, review or restore one, and
  keeping them kept a copy of the bank's history with no purpose left (2026-12, the 0.3.x security
  review). The written rows do **not** keep a deleted synced row deleted once the same accounts come back on a
  *new* connection: staging identity is per connection (`bank_connection_id` + `external_id`), so
  the new one stages the bank's rows afresh, and what bounds a rewrite is the handover start
  (`BankConnector::handoverFrom()`, the near-match window back from the last synced row), not
  the old identities. Reconnect, which repairs the
  same row, is the path that does keep them. Reconnect deliberately does not revoke the old
  credential: it is usually dead already, and where it is not (a widget repairing an existing
  enrollment) revoking it could end the enrollment just repaired. A **Disconnected** connection is
  refused by `reconnect()` itself, not just left undrawn. Disconnecting is final, and reviving the
  row would be a connection made past the cap.
- **First-link rule.** What stood between a pasted token and a ledger with transactions in it was
  ours, not the provider's, and it was the clumsy half: one page load per bank account to link
  it, then a **Sync now** that only a flash message said was needed — skipped, the ledgers sat
  empty until the schedule came round, up to six hours later. Two things replace it. A connection
  that has **never synced fetches on its first link** (`BankConnectionController::firstSync()`,
  from both link endpoints), inline for the reason Sync now is: the reader is on the page that
  shows the result. And a fresh connection with **several accounts and none linked** shows one
  form for all of them (`ConnectionsPanel::setup()` → `PUT /bank-connections/{c}/links`,
  `linkAll()`): a ledger of the same name is pre-picked, each offered once; with no ledgers at
  all the default is a new one; otherwise the picker is left at "Not now", because someone who
  already keeps ledgers under their own names must not get a second set by pressing Save. Each
  row carries the same Import from the per-account rows do (posted as `starts[id]`; blank is the
  page's own default, the import-from rule) — so an existing ledger is **asked** here too rather
  than silently given a date — and a ledger another feed holds is not offered, since taking one is the
  feed-change dialog's question. So the form can touch nothing already linked and confirms
  nothing; the per-account rows wait behind a disclosure for those cases, and are all there is
  once anything is linked. A single-account connection keeps its one row: there the form would
  save nothing.
- **Handover rule.** A ledger moving to a new feed starts where the old one stopped, not on the day
  of the link. `BankConnector::handoverFrom()` takes the newest row any feed wrote into that ledger
  (`source = Sync`), the day after it, less the near-match window
  (`DuplicateDetector::NEAR_MATCH_DAYS`, 3) — so a connection that sat in NeedsAttention for a
  month hands over a month that "start today" would have lost. The overlap is deliberate and safe:
  another provider's ids never match the old feed's, but the same amount within the window does,
  so those rows are **Held**, never doubled. A ledger no feed has written into falls back to the
  feed's own `sync_from`, then to the own-history rule below; a feed re-saved onto the ledger it already feeds keeps its
  own start (recomputing the handover from its *own* rows moved it back three days, writing rows
  from before the date its owner chose — found driving the Accounts page); a ledger **not made
  yet** takes everything the connection has received, since nothing is in it to repeat; an
  explicit date still wins, and the console's prompt and the Accounts page default to
  `suggestedSyncFrom()` so both offer the same date.
- **Own-history rule.** A first feed into a ledger that already exists, which no feed has written
  into, starts from what that ledger **holds** (`BankConnector::ownHistoryStart()`). It used to
  start today, on the reasoning that the ledger *might* hold imported history — without looking —
  so an empty ledger, or one whose CSV imports stopped a month ago, threw away up to 90 days the
  bank had already sent. Now the ledger's own rows (`source` Manual or Import; a Sync row is the
  handover rule's) dated from the bank's oldest day on decide it: **none**, and everything
  received repeats nothing (`clear`); **some**, and the feed picks up the day after the newest,
  less the near-match window (`ledger`) — the handover arithmetic (`pickUpAfter()`, shared, never
  later than today), because the overlap meets the duplicate tiers and is held, never doubled. So
  the suggestion bounds the held review rather than avoiding it, and *everything* stays a
  legitimate answer for someone who would rather confirm a few dozen matches than lose a gap.
  Only the newest row is read, not gaps between rows: a ledger with holes in its history is
  something its owner knows and the page cannot, which is the reason this is the one case the
  page **asks** (the import-from rule).
- **Import-from rule.** The page **states** the default rather than asking for it — "Import from
  Sep 28, 2026, where this ledger's last bank feed left off" — and offers a **Change** only where
  there is a real choice. A blank date box read as a field that had to be filled, and a row of
  stops after it still presented the default as one option among three when it is simply what
  happens. So: no options at all for a ledger an earlier feed wrote into (any other date either
  repeats that feed's rows or loses days); for the ledger a feed already feeds, everything
  available or the current start (later only stops it writing what it has not written); elsewhere
  everything available, today, or another date. **The one exception to stating is a first feed
  into a ledger that already exists** (the own-history rule): its default is a reading of the
  owner's own history, which only they can confirm, so the options are drawn **open** with the
  suggestion picked and marked, no Change link (`ask` on the choice), and each says how many of the
  ledger's own rows it is dated over — the rows a near match would hold for review. A new ledger
  and every other case keep the stated sentence. All of it is `ConnectionsPanel::starts()`, per
  ledger choice, from `suggestedStart()` — which also says *which* case answered, for the
  wording. It is drawn **only while a feed's ledger is being picked or changed** (CSS hides
  `[data-bank-start]` outside `.is-editing`; an unlinked feed renders editing): on a linked feed
  at rest it only restated `sync_from` — "where this feed starts now" — a date chosen once that
  reads as stale months later. What a resting row says instead is its **Status** column
  (`ConnectionsPanel`'s `feedStatus`): Active / Not linked / Paused, and *Bank data as of*
  `remote_accounts.balance_as_of`, tinted once it is `STALE_AFTER_DAYS` old on an Active feed —
  the one per-account signal that catches a bank which has stopped reporting while every sync
  still succeeds. The bank's balance itself is not on the card; it is the ledger's business.
  The card ships **collapsed** (the retirement situation card's Show/Hide) and opens on its own
  only when something waits for its owner — `ConnectionsPanel`'s `expanded`: a connection in
  NeedsAttention or carrying `last_error`, or a bank account no ledger takes yet, which is where
  a fresh connection lands — plus a `#bankConnections` link (the attention nudge's), opened by
  `bank-link.js`. The default **posts nothing**, so the server's own rule decides and the page cannot
  drift from it. And **nothing before `bank_connections.fetched_from` is offered or accepted**
  (`BankConnection::availableFrom()`; refused by the link validation): that column is the oldest
  day any successful request on the connection covered, recorded by every sync as the minimum of
  its windows, so it is what the provider has actually answered for rather than the date of the
  oldest row — a quiet first week has no rows and was still asked about. A default older than it
  reads as "everything the bank has sent", and a handover that far back also says the days
  between are missing. That is why `initial_history_days` defaults to the providers' cap (90):
  the first sync is the one chance to receive the oldest days, and once every connection starts
  with all the provider keeps, asking again later can never return anything older — which is
  why the confirm's **fetch back** was removed rather than kept beside this. A connection that
  was *not* asked that far — its first sync ran under a shorter setting, or before the column
  existed — is **filled in once** by the sync window itself: while `fetched_from` is later than
  the first-sync depth, the next sync reaches back to it, and the deeper `fetched_from` it records
  ends the extra reach. Removing fetch back without this left such a connection on its short
  history for good, which is how it was found. Every window is clamped to the provider's oldest
  **whole** day (`BankSyncer::oldestDay()`): the start of the day 90 days back is 90 days *plus the
  hours since midnight* before now, and SimpleFIN caps that with a warning that lands on the
  connection as its last error — found on the first real fill-in. The same family of surprise,
  found 2026-11-14 on a live first sync: the Bridge now answers any request longer than 45 days
  with a warning that it "may be capped", though its developer page still says 90. A warning is
  the connection's last error, so **every new connection opened on one**. SimpleFIN's
  `maxWindowDays` is therefore 44 — not 45, since `fetch()` asks one second past the window's end
  — and a first sync is three requests instead of one, for the same 90 days of history.
- **Handover window.** The engine's half of the handover rule:
  a linked feed that has **written nothing yet** is fetched back to its `sync_from` (capped at the
  provider's history depth) on every sync until it writes, because the first window
  (`initial_history_days`) and the overlap window can both start after a handover date — and a
  window that never reached it lost exactly the days the handover exists to keep.
- **Accounts-page rule.** The card prints and decides nothing: which ledgers a feed may take
  (`keeps()`), whether a connection is draining, whether it may be reconnected and when it may sync
  again are all `ConnectionsPanel`'s, asked of the same connector and registry the endpoints use,
  so the page cannot offer what the server would refuse. Three choices in it. **Both flows are
  drawn**: a Paste flow through the connect modal, a Widget flow as a button that opens the
  provider's own script (the widget rule). The rule runs the other way too: **the endpoints accept
  only what the card draws.** `store` reads exactly the offered flow's input — a pasted field, or a
  widget answer with a nonce this session issued — and `update` 404s anything
  `ConnectionsPanel::reconnectable()` withholds (anything not NeedsAttention on a served provider).
  For a while a hand-made POST could connect a widget provider from a page that offered no way
  to, and until the widget rule it was refused outright. **Sync now runs inline** (the console's `--now`), because the
  reader is looking at the page that shows the result; it waits out the provider's
  `minIntervalMinutes` — the Bridge refreshes from banks about daily, so asking sooner spends the
  user's request quota on nothing new — and sits behind the `bank-sync-now` limiter
  (`bank_sync.sync_now_per_hour`) for the presses that interval cannot see, since a failed sync
  records no `last_synced_at`. **Inline has a budget** (0.3.4): both paths pass
  `INLINE_BUDGET_SECONDS` (20) to `BankSyncer::sync()`, and `fetch()` reads the clock before each
  chunk after the first. Past it, it throws `SyncOutlastedRequest` before anything is mirrored or
  written, and the controller dispatches `SyncBankConnection`, saying the sync carries on in the
  background. A first sync is several chunks at up to 30 seconds a SimpleFIN request, which
  outlasted nginx's 60-second `fastcgi_read_timeout` and showed a 504 over a sync that went on to
  finish. Worst case is now the budget plus one request. A routine sync is one chunk and never
  reaches the check, so it still answers with its result. Not a `ProviderException`, and never the
  connection's `last_error`: the provider did nothing wrong. And **no step-up** (`RequiresRecentAuthentication`): that guard is
  for actions that grant a way in or hand data out, and nothing here does either — connecting
  pairs *the attacker's* token with the victim's ledger at worst, and no endpoint ever shows a
  credential. The setup-token field carries `data-allow-digits`, a base64 string being digits and
  letters by design. The ledger header says which feed writes into it, and the
  `bank-connection-attention` nudge and the attention mail (its own rule, below) are how an owner
  hears that a sync has stopped.
- **Staging rule.** A provider's answer is mirrored into staging first, deciding nothing:
  `remote_accounts` (what the provider reports, plus the ledger it feeds) and `remote_transactions`
  (every row it has ever sent). The ledger is written only by the promotion step after it. Staging
  is the provider-agnostic seam — a second provider fills the same tables — and it is the memory
  the ledger cannot be: a remote row outlives the ledger row it produced.
- **Unlinked-retention rule.** A provider reports every account behind a credential — with
  SimpleFIN, every bank on the user's Bridge, including a spouse's or a business account they
  never mean to link — and staging used to keep all of it for the life of the connection. A bank
  account that has **never fed a ledger** (not linked, nothing of it Written) keeps only its last
  `bank_sync.unlinked_retention_days` (90) of pending, staged and vanished rows;
  `BankSyncer::pruneUnlinked()` runs on every sync rather than on the scheduler. 90 is the
  provider's own history depth, so staging holds no more than a first sync would fetch and
  linking it later loses nothing a fresh connection could have had. "Import from" follows it:
  `RemoteAccount::availableFrom()` is the connection's floor, raised to the window for such an
  account, and every per-account caller asks it rather than the connection. An account that has
  fed a ledger and been unlinked keeps its rows, since a relink writes them from the handover
  start.
- **External-id identity rule.** A provider's own id is a transaction's identity, and it is **only
  unique within one account** — keyed on the id alone, SimpleFIN's demo data (whose ids are
  timestamps shared by two accounts) silently replaced one account's rows with another's. Staging
  is unique on `(remote_account_id, external_id)`, the ledger on `(account_id, external_id)`, and
  every merge keys on the pair. The id beats the fingerprint: a remote row already carrying a
  ledger row's `external_id` is reconnected to it, never re-checked against the dedupe tiers.
- **Promotion rule.** A linked account's posted rows dated on or after its `sync_from` go through
  the **same** category tiers and the **same** dedupe tiers a CSV row does (`app/Import/`). A row
  neither dedupe tier flags is written as `source = Sync`, `status = Cleared`, with its
  `external_id`. A row either tier flags is **Held** for its owner and not written, because the
  dedupe rule's promise is that neither tier decides — and the realistic case is exactly a
  first sync overlapping months of CSV history. Its owner then decides, on the review page (the
  held-review rule). Note the Bridge's `payee` is a cleaned name while
  a bank CSV's is usually the raw statement string (which the Bridge sends as `memo`), so overlap
  with CSV history mostly lands in the near-match tier rather than the exact one. Resolved
  categories apply; a suggestion is stored on `suggested_category_id` and never applied, the same
  line the import preview draws. `sync_from` defaults to where the ledger's own rows leave off
  (the own-history rule), or to the handover date for a ledger a feed has written into, so linking
  re-fights only the few days of history the near-match window overlaps.
- **Held-review rule.** A held row is a question only its owner can answer, and until 2026-11-14
  the only trace of one was a count on a card that ships collapsed — a row that was genuine stayed
  out of the ledger with no way to say so. `/bank-review` (`BankReviewController` over
  `App\BankSync\HeldReview`) lists each held row **beside the ledger row it resembles** and takes
  three answers. **The same one** gives that ledger row the bank's `external_id` and writes
  nothing else: the row keeps its own source, payee and category, and from then on the id beats
  the fingerprint, so no later sync and no other feed holds it again. It is a query update, since
  nothing the fingerprint reads moves. It is refused for a row in another ledger, a different
  amount, or a row already carrying another bank id. **A different one** writes the row exactly
  as promotion would have (`LedgerWriter`, `source = Sync`, the same category tiers). **Dismiss**
  is `RemoteTransactionState::Dismissed`, which nothing set before. Each leaves the row decided,
  and each refuses a row that is not Held, so a double post is inert. Which ledger row a held row
  resembled is **recorded when it is held** (`remote_transactions.matched_transaction_id`, from
  `DuplicateDetector::existingId()` for the exact tier and the near tier's `matched_id`); a row
  held before the column existed, or whose match has since been deleted, has the near match
  worked out again by the same window, and offers only two answers when there is none — which is
  also what a repeat *within one batch* looks like, since it resembled another bank row rather
  than a ledger one. Only rows on a feed into an **active ledger** are listed: without one there
  is nothing to compare with or write into, and the page says how many are waiting on a link
  instead. A per-ledger **Add all** / **Dismiss all** exists because a first sync over months of
  imported history holds dozens. The card's count, the ledger header's "N to review" and the
  `bank-held-review` nudge are the three ways in. **A Dismiss can be taken back** (2026-11-16):
  the page ends with a collapsed **Dismissed** list per ledger, and Restore / Restore all return
  rows to Held (`HeldReview::restore()`), where they are asked about again. Before it, a dismissed
  row was simply absent — no sync re-offers a decided row, the feed's Reset releases only Written
  rows whose ledger row is gone, and no screen listed them — so one stray click, or a Dismiss all
  that took a genuine transaction with the repeats, left the ledger's balance off the bank's with
  nothing saying why. Restore goes to Held rather than to the ledger on purpose: the row was held
  because it resembles something, and one path writes every row. It is the one way a decided row
  reopens besides the reset rule, and like it only ever by its owner's hand. **A wrong The same
  one can be taken back too** (0.3.4): a collapsed **Paired** list per ledger, and **Unpair**
  (`HeldReview::unpair()`) clears the ledger row's `external_id` and returns the bank row to Held
  beside the row it was paired with (`matched_transaction_id`). Nothing else on the ledger row
  moved when it was paired, so clearing the id is the whole undo. A pairing is identified
  rather than recorded: a Written bank row whose ledger row's `source` is not `Sync`, which only
  `same()` produces. **A different one** has no undo here: it is a transaction in the ledger, and
  deleting it is the ledger's business.
- **Uncategorized-queue rule.** The second thing a sync leaves for its owner is rows that *were*
  written but resolved to no category — most of them on SimpleFIN, which sends none. One
  definition, `Transaction::scopeNeedsCategory()` (synced, no category, not a transfer leg, not
  split), behind one filter: `LedgerFilter`'s `review` field, which the phone's `?review=1` and the
  ledger page now share (it was the API's own parameter until the page had a control to draw). The
  ledger header counts the queue and links into it, and bulk edit's "everything matching this
  filter" categorizes it in one go because the filter rides along. What the classifier *guessed*
  for those rows is the next rule.
- **Suggestion-review rule.** A suggestion is offered and never applied, the promotion rule's
  line — and since 2026-11-16 it is offered as **one banner above the ledger and a review behind
  it**, not on the row. `remote_transactions.suggested_category_id` used to reach the page as a
  "Use *Groceries*" button under the row's picker, which failed twice: it made exactly the rows
  needing attention taller than the rest, and it only ever spoke for the fifty rows on screen
  while the queue ran over several pages. `App\BankSync\SuggestionReview` reads the **whole
  ledger's** open suggestions and gathers them **by merchant** (`MerchantNormalizer::key()` plus
  the suggested category, so two stores of one chain are one line and the same merchant offered
  two categories is two); `#suggestionsModal` draws one line per `SuggestionGroup` and posts one
  answer each to `POST /accounts/{account}/suggestions`. Three answers. **Use** files the group's
  rows — one UPDATE, the bulk-edit rule's reasoning, re-scoped through `needsCategory()` so a row
  filed by hand since the page was drawn keeps its category. **Not now** writes nothing and the
  group is asked about again. **Never** nulls the stored suggestion on those rows, which stay
  uncategorized, and records a `dismissed_suggestions` row — the **pair** (merchant key,
  category), never the merchant alone, because what was refused is one guess. Five things it
  records. **A dismissal is honoured in three places and written in one**:
  `ImportCategoryResolver` withholds a dismissed pair for a sync *and* a CSV preview, inside its
  nothing-resolved branch, so it can never overrule a name match or one of the user's rules;
  `SuggestionReview::groups()` filters again at read time, because a suggestion staged before
  the dismissal — or sitting in another ledger — is already stored; and Settings → Import Memory
  lists them with Forget, which is the only undo. A descriptor the normalizer makes nothing of
  has no key, so its Never drops the offer and is not remembered, and the modal says which of the
  two is about to happen. **Accepting never writes a rule by itself.** The line carries a tick,
  "From now on, file any payee containing X under Y", and only that writes a `category_rules`
  row (appended last, skipped when a rule already says the same pattern) — the rule tier being
  the existing thing that *resolves*, so a future row is categorized as it syncs and the
  offered-never-applied line still holds for everything the user did not ask for. This is
  ROADMAP's deferred "auto-create a rule from the category the user picks", and its two
  objections are what shaped it: a one-off is answered by the tick being a tick, and "do not
  propose the same merchant twice" by the group — once a rule holds the merchant its rows resolve
  and never reach the review. The tick **starts on only when the user's own history made the
  suggestion** (`SuggestionGroup::alwaysByDefault()`): they filed this merchant here before and
  it came up again, which is the evidence it is not a one-off; a merchant the bundled table
  recognized is a guess confirmed for the first time. **The pattern must be in every row of the
  group**, `RulePattern`'s guarantee extended across descriptors: every row's proposals
  (`RulePattern::candidates()`, not just each row's best) are pooled, checked against all of them,
  and the longest survivor wins (`SHELL OIL` for `SHELL OIL 5721` and `SHELL OIL 1180`); when none
  survives the tick is not offered rather than guessed at. It used to take the shortest of each
  row's single best, which was harmless only while `RulePattern` itself cut names short at
  punctuation (see the punctuation note in `docs/csv-import-rules.md`). The same
  string names the line. **Why it was suggested is stored, not re-derived**:
  `remote_transactions.suggested_via` is the tier that answered at sync time, and a row staged
  before the column existed says only that it was suggested. And **a line can file its group
  somewhere else** (2026-11-20, reversing "the modal offers no category picker"): **Change
  category…** beside Use posts a `category_id`, validated as one of the owner's own. The old
  reasoning — a different category is what the row's own picker is for — did not survive the move
  off the rows, because a group spans pages and the row picker reaches only the fifty on screen.
  The count half still holds and is why the picker is **cloned from `#txnCategory`** in the
  browser (`resources/js/ledger-review.js`) rather than rendered, the split editor's reason. Two
  choices in it. A change **records no dismissal** of the guess it replaced: once the rows sit
  under the chosen category, the history tier proposes that one next time and the old guess loses
  on its own, whereas a dismissal would be a claim about the merchant the reader never made. And
  the tick, which follows the choice ("…under Household"), is **unticked the first time** the
  choice leaves the suggestion — one correction is not evidence the payee always belongs there,
  `alwaysByDefault()`'s reasoning — and stays as the reader leaves it after that.
  The form is a `data-modal-form` keyed by a hash token per group, so no payee
  travels as a field name and a token naming no current group (answered in another tab) is
  ignored rather than refused. **The review can be run by hand** (2026-11-20), which is
  ROADMAP's "re-categorize rows already imported" and also the answer to *how does this come
  back*: before it, the review existed only while a sync had stored a suggestion, a CSV's rows
  were classified only on its preview, and nothing re-asked about anything. The ledger header's
  **N uncategorized · Review categories** reloads the ledger with `?categorize=1`
  (`LedgerSuggestionController::RUN`), and `SuggestionReview::groups($account, scan: true)` adds
  every other row `Transaction::scopeAwaitingCategory()` holds — `needsCategory()` without the
  source, so imported and hand-entered rows too — classified there and then by
  `ImportCategoryResolver`, newest 2,000 first. Four things it records. **It runs only on that
  request**, never on a page load: building the classifier reads the whole categorized history
  (`TransactionClassifier::historyFor()`), which is the cost ROADMAP named as the thing to settle,
  and a click is where it is affordable. **Its answers are not stored** — a second run sees
  whatever has changed, and `apply()` re-runs the scan (the form posts `scan`) and matches the
  same hash tokens, so nothing about a stale draw can be written. **A rule now matching an old
  row is offered, not applied** (`SuggestionReview::VIA_RULE`, "One of your payee rules matches
  it", no tick, since a rule already says it): a rule resolves *new* rows silently because the
  user wrote it for them, but rows already in the ledger were filed as they were, and changing
  them is still a decision. And **it needs no bank sync** — it reads the ledger, not a feed —
  so the controller's bank-sync gate covers only the stored half. The dialog opens by itself
  (`data-auto-open`, `resources/js/ledger-review.js`), drops the flag from the address bar so a
  refresh is a look rather than a re-run, answers with *Nothing to suggest* rather than not
  opening when it finds nothing, and the save's redirect strips the flag server-side; the page
  links leave it behind too. Kept off the toolbar row, which is measured to the pixel (the
  toolbar collapse rule in `docs/frontend-rules.md`). **What a sync filed by itself is shown
  once** (2026-11-20, the review checkpoint). A confident tier — the bank's own category name,
  one of the user's rules — files a row silently, which is right for the moment of the sync and
  wrong forever after, because nothing ever showed anyone what it decided. The tier is now
  stored (`remote_transactions.resolved_via`, beside `suggested_via`, written by both
  `BankSyncer` and `HeldReview`'s *a different one*), and the review gains a **Filed
  automatically** section: synced rows a tier filed after `accounts.categories_reviewed_at`
  (`SuggestionReview::autoFiled()`, a query and so cheap enough for the banner to count on every
  load), grouped by merchant and category, each left as it is unless **Change category…** moves
  it. Three choices. **The checkpoint is per ledger and moves on any save** of the review, to
  the moment the dialog was **drawn** (`reviewed_through`, a hidden field) — never past now and
  never backwards — so a row a sync files while the dialog is open waits for the next review
  rather than being marked seen unseen. That is the "since the last run" reading of approval,
  chosen over a flag per row (YNAB's *approve*): one column instead of a row-level state every
  writer would have to maintain, and a review the reader can finish in one save. **A change
  moves only rows still under the line's category**, so one moved by hand since the draw keeps
  where it was moved; the line shows where rows *are*, not where the tier put them. And **CSV
  rows are not in it**: the import preview already showed every one before it was written, so
  the checkpoint is only about sync. Rows synced before `resolved_via` existed are null and in
  no review, which is the honest reading — nobody knows which tier filed them. **What reaches
  the reader away from the ledger is aged, not counted**: the `ledger-review-overdue` nudge
  (`LedgerReviewOverdueRule`, Monthly) speaks only for synced rows uncategorized or unseen for
  more than `bank_sync.review_after_days` (30), measured from when the row **entered the
  ledger** — the ledger itself already says both on every visit, so a nudge that fired on any
  waiting row would be a daily alert about a queue the reader may well be working through, and a
  posted date would make a first sync of ninety days overdue on arrival. **The run also offers
  to remember a habit** (2026-11-20, "Remember these?"). A category set on the ledger writes the
  row and nothing else, and the history tier learns from it only as a *suggestion* for the next
  sync — so a payee filed by hand every month was asked about every month. The manual run adds
  `SuggestionReview::proposals()`: a merchant this ledger has filed under **one** category (a
  split habit is no rule) at least three times across at least two calendar months (one busy
  weekend is not a habit), that no rule already matches, and whose descriptors share one pattern
  (the `sharedPattern` guarantee, waiting rows included, since **Remember** files those too).
  Five things. It is **found only on the run**, never on a page load — it walks the ledger's
  history through the normalizer. Each line **starts on Not now**, because accepting never writes
  a rule by itself. A merchant that also has a **suggestion line** in the same review is left to
  that line, whose own tick (on by default for a history suggestion) asks the same question —
  one question, not two. **Never refuses the rule, not the category**:
  `dismissed_suggestions.kind` is `rule` rather than `suggestion`, and `pairsFor()` reads one kind
  at a time, so the resolver still suggests the category and only the offer to remember stops; a
  reader who files a payee by hand every time may well want that. Import Memory lists both kinds
  with a *Refused* column. The unique key gained the kind, created before the old one is dropped,
  since on MySQL the old one may be the index the `user_id` foreign key leans on. Not built: any count of
  accepted-against-dismissed, the signal ROADMAP wants for tuning the tiers —
  `dismissed_suggestions` is half of it.
- **Pending stays out.** A pending row is staged and **never** enters the ledger in this first
  version: it updates in place when it posts (same id), and is marked **Vanished** when a fetch
  whose window covers it stops reporting it (released, or re-posted under a new id — which then
  arrives as a new row). This deliberately defers ROADMAP's open question of whether pending rows
  should feed the worksheet, `TrackingClearImpact` and `adoptLedger()`; nothing writes
  `TransactionStatus::Pending` yet. The overlap window (`overlap_days`) is what lets a sync see the
  transition at all.
- **A decided row stays decided** — and so **a deleted synced row stays deleted**. Held, Written
  and Dismissed rows are not reopened by a provider repeating itself, as it does on every
  overlapping window; only `last_seen_at` moves. Deleting a synced transaction nulls the remote
  row's `transaction_id` and leaves it Written, so the next sync does not bring it back. **Deleting
  a whole ledger is the exception (the ledger-deletion rule):** `Account::deleting` returns that
  ledger's synced rows to Staged first, so linking the bank account to another ledger writes them
  again from its `sync_from`, through the duplicate tiers as usual. It has to happen before the
  cascade, which would otherwise leave them indistinguishable from rows deleted one by one, and it
  is deliberately silent — the delete confirm says nothing about it. Purging ledger data needs no
  such care: it deletes the connections, and their staging rows with them. **The owner can also
  overrule it (the reset rule):** "Not linked / Reset" on the Accounts page, confirmed through
  its own **Reset** button in the feed-change dialog — never a checkbox beside Unlink, so it cannot
  ride along unnoticed — returns to Staged exactly the Written rows whose ledger transaction is
  gone (`BankConnector::reset()`), which is the bulk-delete case. Rows still in a ledger are left
  alone, since releasing them could only write them twice, and moving rows between ledgers is
  already the dialog's Move. The dialog warns that a row the owner re-entered by hand or imported
  from a file may come back twice: the duplicate tiers hold what they recognize, but a different
  date or payee slips past them. Accepted
  limitation until reconciliation exists: an amount the bank later corrects on a Written row is not
  carried into the ledger.
- **Owner-in-the-worker rule.** Sync runs in a queue worker with nobody signed in. Every write
  `forceFill`s the connection's `user_id`, and nothing in the path calls `CurrentUser` — **never**
  `Auth::setUser()` in a job, because auth state outlives the job in a long-running `queue:work`
  and the next job would run as that user. `LedgerWriter` already takes its owner from the account
  for this reason.
- **Failure is the connection's state, not the job's.** A dead credential, a rate limit and the
  row-quota ceiling are recorded on the connection (`status`, `last_error`) and the job ends
  cleanly; only `ProviderUnavailable` is rethrown for the job's backoff, so `AlertOnFailedJob`
  hears only about a provider that stayed down through every retry. The quota is caught at
  **both** steps where it can refuse: staging (`remote_accounts`, `remote_transactions`) as well
  as promotion. Caught at promotion alone, a full staging table failed the job on every
  scheduled run, since nothing changed between them. **One sync per connection at a time**:
  `ShouldBeUnique` spaces only the queue, and Sync now and `--now` run inline beside it, so
  `BankSyncer::sync()` and `promoteStaged()` both take `BankSyncer::lock()` (a cache lock, freed
  in `finally`) and a second caller is skipped with "a sync is already running". Without the lock
  the unique indexes still stop a doubled row, but only by failing the loser.
  **The job states its own timeout** (75 s) and the SimpleFIN client's is 20 s with 10 s to
  connect: a first sync is three requests in a row, the worker's default is 60 s, and at the old
  30 s each a Bridge that was merely slow got the job killed mid-walk. 75 stays under the database
  queue's 90 s `retry_after`, past which a second worker would start the same job. Sync jobs share
  the one `queue` worker with outbound mail; a worker of their own is a ROADMAP item for when
  there are enough connections to delay a password reset.
  **Three gaps closed before 0.3.0, each of which failed silently.** An exception that is none of
  the provider's own (a malformed field, a database error) reached `failed_jobs` having written
  nothing on the connection, so the card read Active over a stopped feed:
  `SyncBankConnection::failed()` now records a fixed sentence
  (`BankSyncer::UNEXPECTED_FAILURE`, never the exception's message, which is a stack trace's
  first line) unless the failure is a `ProviderUnavailable` that already wrote its own. A **200
  whose body is not JSON** is `ProviderUnavailable`: cast to an empty array it was a successful
  sync of nothing, which cleared the last error, moved `last_synced_at` and marked pending rows
  vanished. And **"due" has thirty minutes of grace** (`finuoso:bank-sync`'s `GRACE_MINUTES`):
  the schedule ticks at exactly the provider's interval and the job stamps `last_synced_at`
  seconds after the tick, so measured exactly every connection was skipped on alternate ticks
  and synced twelve hours apart. The grace is the command's alone; Sync now's wait on the card
  still reads the provider's full interval.
- **Per-account warning rule.** A provider's non-fatal messages used to be joined into one line
  on the connection, so "Second Bank needs you to sign in again" sat over six feeds without
  saying which had stopped. SimpleFIN's v2 `errlist` names the bank login (`conn_id`) or the
  account each error is about, so the adapter puts the message on those accounts
  (`ProviderAccount::$warning`), the engine stores it on `remote_accounts.last_warning` —
  replaced by every report, so a clean one clears it — and the feed's Status cell prints it.
  The connection's `last_error` still carries every message, which is what opens the card. A
  `con.auth` error is worded with where to fix it: **at the Bridge**, not through Reconnect,
  since the Bridge's own access to us is still good. The same cell also says when a feed reports
  in **another currency** than `Number::defaultCurrency()` (`ConnectionsPanel::currencyNote()`,
  0.3.4), and the link flash repeats it. Nothing converts: the bank's figures are written as
  they come, so a EUR account reads as dollars everywhere. It is said rather than refused,
  because a ledger kept in one foreign currency is still a faithful record of itself. Before,
  `remote_accounts.currency` was stored and never read.
- **Attention-mail rule.** The nudge reaches only someone who signs in, and a ledger that has gone
  quiet is exactly why somebody stops. So a stopped feed is also an **email**
  (`App\BankSync\AttentionNotifier` → `BankConnectionAttentionMail`, queued), **once per run of
  trouble**: at once when the connection moves to NeedsAttention (a refused credential, the row
  ceiling), and after `bank_sync.attention_mail_after_days` (3) of continuous failure when it is
  still Active — a lapsed subscription, a provider that is down, one bank inside the Bridge wanting
  a sign-in — since most of those clear on their own and a mail per blip would be turned off by
  its second week. `bank_connections.failing_since` is when the run began (`last_error_at` moves
  on every failure and cannot say) and `attention_mailed_at` is what makes it once; a clean sync
  clears both and re-arms it. It hangs off **`BankConnection`'s saved hook** rather than each
  writer, so the engine, the connector and the controller's failure path are all covered and a
  writer added later cannot leave an owner unwarned; its own two columns are written by query
  update and **read from the row, not the instance**, because a model loaded before an earlier
  call still carries their old values (that mailed twice in its own test). The opt-out is
  `user_settings.bank_emails`, a column beside `release_emails` for the reason that one is; a
  suspended user or one with Accounts off is not mailed. The mail names the connection and the
  reason and nothing else — no balance, no transaction — and **defuses Markdown in the reason**,
  which is text the provider wrote going into a markdown mailable.
- **Billing rule.** A lapsed Bridge subscription (SimpleFIN's 402) is `ProviderPaymentRequired`, a
  *kind of* `ProviderAuthFailed` so a handler that does not know it still stops, but it is **not** a
  dead credential: the connection stays Active with `last_error` set, so the card shows the message
  and **Sync now** (and the schedule) is the retry once the bill is paid. Sending the owner to
  Reconnect would ask for a new setup token they cannot make, since the old one was claimed
  successfully. Second half: **a step after the claim never reports the connect as refused.** A
  setup token works once and `connect()` has already saved the connection, so `discover()` failing
  in `BankConnectionController` or `finuoso:bank-connect` is recorded on the connection
  (`BankConnector::noteFailure()` — NeedsAttention for a refused credential or the row quota,
  `last_error` alone otherwise) and the modal closes with a message; answering with a validation error made the modal
  look blocked while the connection existed after a refresh.
- **Link-time promotion rule.** Linking a bank account to a ledger is the moment its staged rows
  become eligible, so `BankSyncer::promoteStaged()` writes them at once, from the controller, with
  **no provider request**. The staged rows are local; making the owner wait for the next sync
  looked like a link that had done nothing, and Sync now is locked for the provider's minimum
  interval (six hours for SimpleFIN) because *asks* cost the owner's quota, not because writing
  does. It honors `skipReason()`, so a draining, suspended or accounts-off feed still writes
  nothing. The first dev link of a real account sat for exactly this reason: synced at 01:28,
  linked at 01:29, empty until 07:28. **Create a new ledger** (`account_id=new`,
  `BankConnector::createLedgerFor()`) exists for the same moment: a bank the user has no ledger
  for yet. It is named for the bank account (made unique), typed from its name, and opened at the
  bank's reported balance *less* the staged rows from the start date on, so the ledger agrees with
  the bank once they are written. It is created and linked in one transaction; a refused link
  leaves no orphan ledger.
- **Feed-change rule.** Pointing an already-linked bank account somewhere else, moving its start
  date, unlinking it, or taking a ledger another live feed keeps must be **confirmed**, and the
  confirm says what it does. The form asks `GET /remote-accounts/{id}/link/preview`
  (`BankConnector::previewLink()` → `LinkImpact`) on submit, `bank-link.js` holds the post when
  `needs_confirm` is set, and the server **refuses an unconfirmed change on its own account** — a
  failed preview just submits. Only a first link to a free ledger asks nothing. The reason there
  is a dialog at all is that a Written row is bound to its ledger transaction ("a decided row
  stays decided"), so re-pointing a feed alone leaves its history behind and the new ledger
  starts empty. Two answers ride the confirm. **Move** carries the rows the feed has already
  written (`planMove()` → `MovePlan`, one plan both shown and obeyed) — from the linked ledger, or for a
  feed unlinked earlier from the ledger holding its newest written row (`lastWrittenLedger()`,
  derived from the staging rows' transaction links, so no column records it), which is why a pending
  move is itself a reason to confirm: never a transfer's leg
  (the pair belongs to two accounts), and nothing the target already holds — same bank id, same
  fingerprint, or a same-amount row inside the near-match window, the importers' two dedupe tiers
  — which stays in the old ledger and is counted in the dialog. The move is one `UPDATE`, because
  nothing a fingerprint reads changes, and it runs in the link's transaction. A feed that moves
  rows keeps its own start date rather than a handover date worked out against a ledger it never
  wrote to. **Create new** then opens the ledger at the bank's balance less the staged rows *and*
  the rows moving in. An **earlier start date** writes what is already staged from that date and
  asks the provider nothing — the import-from rule keeps it inside what has been received.
  **Taking a ledger** from a live feed is `link(takeOver: true)`, reachable only through a
  confirmed change; every other caller is still refused, and the picker lists such a ledger
  under *Already fed* instead of hiding it, naming its feed in a note under the picker once picked.
  The name stays out of the option itself because a native select is as wide as its longest
  option: "Savings (currently fed by …)" once took the whole card's width.
- **Skip guards.** Nothing syncs while `finuoso.bank_sync.enabled` is off, the connection's
  **provider is no longer served** (its switch off, or its application credentials gone —
  `served()`, not `offered()`, so a pivot drains rather than halts), the connection is not Active,
  a draining connection has nothing left linked, the user is suspended, or **Accounts are off**. The provider guard was missing at first, so a switched-off provider's
  connections kept syncing and, once its credentials were removed, failed as if the user's
  connection had died; it changes nothing on the connection, so switching the provider back
  resumes it — the accounts-off rule promises that
  hiding the ledger touches no row, which a feed writing into a hidden ledger would break. A feed
  into a closed (inactive) account stays in staging.
- **Secrets rule.** `bank_connections.credentials` is an `encrypted:array` cast (APP_KEY), `$hidden`,
  never logged, and omitted from the data export with a reason: an export is a file that gets
  emailed and left in Downloads, and a restored account reconnects. **Rotating `APP_KEY` without
  `APP_PREVIOUS_KEYS` makes every connection unreadable** — they would all need making again.
  With it, `finuoso:rotate-key` moves them onto the new key so the old one can retire, and the
  status page's key check samples them (the hosting operator's hardening checklist); a new encrypted column anywhere
  in bank sync goes into `App\Support\EncryptedColumns` or it is lost at retirement.
  Revoking is best-effort and after the commit, from both `LedgerDataPurger` and
  `UserAccountDeleter`; SimpleFIN has no revoke endpoint, so the user revokes at the Bridge.
- **Teller (removed 2026-12: the service shut down).** Built for the hosted instance in 2026-10,
  never offered: by 2026-11-14 `cdn.teller.io` was a CNAME to a CloudFront name that no longer
  existed and `api.teller.io` accepted no connection, and Teller has since been confirmed shut
  down. The adapter, its tests, fixtures, config and env keys left the tree together; the widget
  seam stayed (ConnectFlow's Widget kind, `CspAllowances`, `WidgetNonces`, `verifyConnect()`,
  `bank-widget.js`), covered by `FakeBankProvider` and `BankConnectionPageTest`.
  `2026_12_07_000001_disconnect_teller_connections` disconnects any connection still naming it,
  since only a disconnected row is never asked for its adapter — the one exception to "never
  remove a key from `ProviderRegistry::TYPES`". What it taught a next widget provider:
  - **Check the script host before it goes into a CSP allowance**, and again before switching the
    provider on. An allowance for a host whose DNS points at nothing anyone controls admits
    whoever claims it next, on the page where bank credentials are entered.
  - **Read the frame origin off the script**, never guess a wildcard; a blocked frame reaches
    `/csp-report`.
  - In the first sandbox run, settle: which sign means money out; what the signature is computed
    over; whether an OAuth bank opens a popup (`Cross-Origin-Opener-Policy: same-origin` would
    sever it); whether a repair's answer carries the same proof a new connection's does.
  - Map the provider's own "this enrollment is gone" status to `ProviderAuthFailed` (read as a
    bare 404 it was retried for ever and the card never offered Reconnect), and an account closed
    since it was listed to a skipped account with a warning, so one closed card does not fail
    every sync.
  - Never read an account-number field (`last_four` was not); the contract has nowhere to put it.
- **SSRF rule (SimpleFIN).** A setup token is a base64 URL the server **POSTs to**, chosen by
  whoever pastes it. The claim URL and the Access URL it returns must be https on a host in
  `finuoso.bank_sync.providers.simplefin.hosts`, redirects are not followed, and the Access URL's
  embedded credentials are split out into the secret so no URL that an exception could echo
  carries them. On an allowed host `assertAllowed()` also refuses:
  - credentials of the URL's own
  - any port but 443
  - whitespace, control bytes or a backslash, any of which a second URL parser might read
    differently

  Before this, a hand-made token like `https://evil\@bridge…` was POSTed. Guzzle re-serializes
  the URI, so no differential was found, but nothing pinned that. The path stays open: the
  protocol lets a server choose its own, and the hosts list is the operator's to widen. Not following redirects is load-bearing rather than cautious: as of 2026-10-21 the
  protocol's published demo token 302s from `bridge.` to the home page of `beta-bridge.`, and a
  client that followed would have POSTed somewhere nobody chose. (For a dev run, the demo Access
  URL `https://demo:demo@beta-bridge.simplefin.org/simplefin` still answers.)
  **`beta-bridge.` is the live host, not a demo one.** A real setup token decodes to a
  `beta-bridge.simplefin.org` claim URL; `bridge.simplefin.org` is the Bridge's website. The demo
  data being served from `beta-bridge.` led the 0.3.0 upgrade notes to tell operators to narrow
  the list to `bridge.` alone, and the first real token pasted in production (2026-11-18) was
  refused. Narrow the default only on a real token's evidence, never on a host's name.
  **Connecting is rate-limited per user** (`bank-connect`, `finuoso.bank_sync.connect_per_hour`,
  ten an hour, shared by Connect and Reconnect): every attempt is a request this server makes to
  the Bridge whether the token is good or not, the web group's 300 a minute was the only bound on
  it, and on a shared instance a loop of bad tokens is traffic the Bridge could answer by blocking
  the server's address — which stops sync for every user, not the one looping.
- **Shared files stay quiet.** This feature lives in new files on purpose; its edits to files the
  0.2.x line also touches (`Transaction`'s fingerprint freeze, `UserDataManifest`,
  `LedgerDataPurger`, `UserAccountDeleter`, `config/finuoso.php`'s tail, `routes/console.php`'s
  tail) are small and local so a cherry-picked 0.2.x change conflicts rarely and obviously.
