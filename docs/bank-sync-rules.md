# Bank sync rules

Transactions pulled from an aggregator instead of uploaded as a file. Two adapters: **SimpleFIN
Bridge**, the one a self-hoster needs nothing to offer, and **Plaid** (0.5), which needs the
operator's own Plaid application and is billed to the operator per connected bank. The engine is built for several, **one offered
to each user**: an environment offers one by default (`BANK_SYNC_PROVIDER`), the operator may keep a
user on another, and a connection off its owner's provider is **drained** rather than cut off.
Everything is off until `BANK_SYNC_ENABLED=true`.

Connections are made, repaired, linked and disconnected on the Accounts page's **Bank connections**
card (`BankConnectionController`, drawn from `App\BankSync\ConnectionsPanel`) or with
`finuoso:bank-connect`, both over `App\BankSync\BankConnector`, and synced by the scheduler, the
card's **Sync now** or `finuoso:bank-sync --now`. What is still to build is in ROADMAP's bank sync
entry.

Code: `app/BankSync/` (contract, registry, engine, adapter), `app/Import/` (the half shared with the
CSV importer), `App\Jobs\SyncBankConnection`, and the `bank_connections` / `remote_accounts` /
`remote_transactions` tables. Read this before changing any of it.

## Providers and connections

- **Provider contract rule.** The engine knows an aggregator only through
  `App\BankSync\Contracts\BankDataProvider`, and an adapter **translates and does nothing else**:
  provider shapes into `ProviderAccount` / `ProviderTransaction`, amounts into Finuoso's
  inflow-positive sign, and errors onto exactly three exceptions: `ProviderAuthFailed` (the
  credential is dead; the connection needs its owner), `ProviderUnavailable` (transient; retried),
  `ProviderRateLimited` (the next scheduled sync is the retry).
  - An adapter never touches the database, never truncates or sanitizes (`BankSyncer::clean()` does
    that once for every provider), and never decides what reaches the ledger.
  - What it cannot read it reports as absent (a date that does not parse is no date) rather than
    throwing. `BankSyncer::screen()` then drops, once and with a warning, whatever **the schema cannot
    hold**: an id past its column, an amount not finite or past `DECIMAL(12,2)`, a date past `DATE`, a
    posted row with no posted date. It tests the columns' limits, never plausibility. Without it one
    such value rolled back the whole mirror on every sync, since the provider resends the row.
  - Its limits are *stated* in `ProviderCapabilities` (window per request, history depth, minimum
    interval, whether revoke exists), and the engine chunks windows, caps history and spaces syncs from
    those numbers. That makes a new provider one class plus a `ProviderRegistry::TYPES` line. Whether
    a provider is offered or served is configuration plus the adapter's `isConfigured()`, never
    membership in `TYPES`, because a connection made through a provider later switched off still has
    to resolve its adapter.
  - **The contract is checked, not trusted**: every adapter's test uses
    `Tests\Support\ProviderContractTests`, which pins what the engine relies on and never re-checks:
    ids unique per account, every row on a reported account, pending exactly when there is no posted
    date, cents, ISO currencies, only the adapter's own hosts, and status codes onto the three
    exceptions with no secret in any message. An adapter that passes it, plus its own mapping tests,
    needs nothing from the engine.
- **Offered-and-served rule.** Two questions, answered separately by the registry.
  - **Served** (`ProviderRegistry::served()`): every provider whose switch
    (`finuoso.bank_sync.providers.<key>.enabled`) is on and whose `isConfigured()` holds. Its existing
    connections sync, reconnect and revoke.
  - **Offered** (`offered($user)`): the *one* served provider that user's new connections are made
    through. It is the operator's assignment, `users.bank_sync_provider`, while that provider is
    served, and otherwise the instance's, `finuoso.bank_sync.provider` (`BANK_SYNC_PROVIDER`, default
    `simplefin`), or null with one logged warning saying why. Null in the column, which is every row
    until the operator writes one, means the instance's, so an install that never sets it has one
    provider for everybody. **Not:** a choice, which needs a provider picker and asks something no user
    is equipped to answer. Two providers can be live at once, but each user sees one. **Not:** a
    user's setting either, since it is the operator's assignment (beside `is_admin`), and the data
    export omits it. The hosted instance and a self-hoster may offer different ones.
  - **A connection is draining when it is not on its owner's offered provider.** That one test is
    the whole of mixing providers: a user kept on a retiring provider connects, keeps ledgers and
    syncs exactly as everyone did before a pivot, while the same provider's connections drain for
    everybody else. An assignment whose provider is switched off falls back to the instance's, so
    switching the retiring provider off moves its last users without writing a row.
  - **The column has one writer**, `App\BankSync\ProviderAssignment`, behind
    `finuoso:bank-provider`. It refuses a provider that is not served, since that assignment would
    fall back without a word, and logs every write. Changing an instance's provider is two steps, in
    this order: `finuoso:bank-provider <old> --keep-live` keeps on the old provider everyone holding
    a **live** connection there, then `BANK_SYNC_PROVIDER` names the new one. Everyone else gets the
    new provider, old accounts that never connected a bank included, since keeping those would hand
    the outgoing provider's setup to people who never chose it. Done the other way round, a sync or a
    connect in between sees the old provider's users as draining. `--keep-live` writes only users
    with no assignment, so a second run never pulls back someone moved since. Naming one user is how
    the operator puts someone back on the old provider. **Not:** a way for a user to do that
    themselves, which would be a provider picker.
  - **A kept user may move, one way.** The card offers **Move to** the instance's provider to anyone
    whose own assignment is not it (`ProviderAssignment::moveTarget()`), behind a confirm modal, and
    `PUT /bank-provider` writes that provider's key onto them: written, not cleared, so a later
    `--keep-live` cannot pull them back while their old connections drain. From there the drain and
    the handover rule move each ledger as they link it. There is no button back. A stale page that
    posts with nothing to move to is told where it stands rather than refused.
  - A **pivot** renames the offered provider (the instance's, or one user's) and leaves the old one
    on: its connections keep syncing (**the drain**) while each owner moves their ledgers over (the
    handover rule), and switching it off ends the drain. `connect()` names the provider whose flow
    collected its input and is refused unless that is the one offered to that user, so a form
    rendered before a pivot cannot hand a SimpleFIN token to the new provider. `reconnect()` and the
    sync skip guard ask `served()`, so a draining connection stays repairable and a pivot never stops
    anyone's sync.
- **Per-user credential rule.** Two kinds of secret, never in one home.
  - A *user's* credential is whatever `claim()` returned (a SimpleFIN Access URL's basic-auth pair, or
    a widget provider's access token), stored encrypted on **that user's connection row** and handed
    back to the adapter verbatim.
  - An *application's* credential (an application id, client secret or mTLS certificate) is the
    operator's, lives only in env/config (`finuoso.bank_sync.providers.<key>`), is read by the adapter
    itself, and is never written to a row. `isConfigured()` is its switch: an enabled provider missing
    them is neither offered nor served, as Google sign-in disappears without a client id. SimpleFIN has
    no app half, which is why it is the self-hosters' provider.
  - One user may hold several connections, capped at ten (`limits.rows`). The cap is asked **before** a
    claim, because a setup token works once and refusing afterwards would spend it on nothing. It
    counts **live** connections only (`BankConnection::quotaQuery()`): a disconnected row makes no
    request and is kept for its identities, and counting it would use up the ten on ordinary
    disconnects. That holds because a disconnected row can never be reconnected.
  - Whoever holds `APP_KEY` can decrypt every connection; the privacy policy says so ("Who can read a
    bank credential").
- **Connect-flow rule.** How a user gets `claim()`'s input is the adapter's to state in
  `connectFlow()` (`App\BankSync\ConnectFlow`): **Paste** (SimpleFIN: a token from the provider's own
  site) or **Widget** (a vendor's link widget runs in our page and hands back a structure, which is why
  `claim()` takes an array). A widget's `cspSources` declare what the Content-Security-Policy must
  allow, on the page that hosts it only.
  - A Paste flow states its **steps** (`ConnectFlow::$steps`, and `$repairSteps` for Reconnect): what
    to do at the provider before there is anything to paste. A bare "Setup token" box assumed the
    reader had a Bridge account and knew what a token was. The steps name **nothing on the provider's
    signed-in screens**, which we cannot see (the no-invented-layouts rule in `docs/help-rules.md`),
    only its public pages; the price is the Bridge's front page as read on 2026-11-14.
  - A Paste flow may state its **token's shape** (`$tokenShape`, `base64-url` for SimpleFIN).
    `resources/js/bank-token.js` strips whitespace and, for a known shape, says when the paste is an
    address or cut short. It is **a hint, never a refusal**: the form still submits and `claim()`
    decides.
  - The console renders any flow from its `consoleField` / `consolePrompt`, so a new provider needs
    nothing in `finuoso:bank-connect`, and the Accounts page renders the same object.
  - `connectFlow($repairing)` is handed the stored secret of a connection being reconnected, so a
    widget that repairs in place can name its enrollment. What it adds is rendered into the page, so it
    may be an identifier, never a credential.
- **Consent rule.** Nothing is connected or repaired until its owner has agreed to how Finuoso uses
  their bank data, and the agreement is recorded. Plaid's End User Data addendum (Schedule 1 §1(a))
  asks for consent that names the data, its use and storage, who else handles it and how to revoke,
  is expressly accepted, and is kept on record; the same holds for every provider, so SimpleFIN asks
  too.
  - **One wording, stated once.** `App\BankSync\BankConsentTerms::sections()` is what the card shows
    (`accounts/partials/bank-consent-terms.blade.php`, a `<template>` per provider the card can open)
    and what `text()` flattens for the hash, so the hash is of the words shown. A provider's own
    privacy policy is linked from `ConnectFlow::$privacyPolicy`, set only to an address read off its
    own site (null for SimpleFIN until one is). **Change a word, bump `VERSION`**:
    `BankConsentTermsTest` pins the hash so the bump cannot be forgotten. The operator's name
    (`about.operator_name`) is in the wording, since whoever runs the server is who receives the
    data. Renaming them changes the hash but not the version: each record keeps the hash of the
    words it was shown, and nobody needs asking again over a name.
  - **Layered notice.** The reader sees a five-line summary (`summary`) first, with the full terms
    one click below in a native `<details>`, "Read the full terms". Both layers are shown and both
    are hashed. The summary says what the full terms say, only shorter, and leaves nothing out.
    **Not:** the full terms as one block, about 300 words the reader had to get past before the
    work they came to do. Plaid Link also opens with its own consent screen, so a second wall of
    text would ask a Plaid user twice.
  - **The server decides.** `BankConnectionController` refuses a connect without `consent` equal to
    today's `VERSION` (`ensureAccepted()`) before the answer is read, so a refused widget post leaves
    its nonce unspent and the provider is never asked. A page drawn before the wording changed posts
    the old version and is refused, rather than recorded as agreeing to words it never showed.
  - **Agreeing is a step, not a checkbox.** `#bankConnectModal` shows one step at a time
    (`bank-connect.js`). Step 1 is the agreement, ended by **Agree and continue**, which puts the
    version on the form's hidden `consent`. Step 2 is the work: the provider's steps and its token
    field. **Back** returns to step 1 and takes the agreement back. A connection that needs no
    agreement opens straight at step 2. A **widget** button opens the same step 1 through
    `askConsent()`, and its Agree and continue opens the provider's window instead of step 2
    (`bank-widget.js`, `connectWithConsent()`). **Not:** a checkbox above the token field, which
    the reader ticked unread to reach the steps below it, and which worked differently from the
    widget's button. Focus moves with each step (to the token field going forward, to the title
    going back), which is how a screen reader hears the step change.
  - **Reconnect asks again** only when no record for that connection agrees to today's version
    (`neededFor()`, which the card reads through `ConnectionsPanel`'s `consent`). A connection made
    before consent was asked for has none, so its first Reconnect asks.
  - **A working connection is asked in place.** One with no agreement to today's version that does
    not need a Reconnect shows **Review and agree** on the card (`ConnectionsPanel`'s `review`). It
    opens the modal's agreement step alone, and its **Agree** posts to
    `POST /bank-connections/{id}/consent` (`BankConnectionController::consent()`), which records it
    and claims nothing. **Why:** a healthy connection may never need a Reconnect, so asking only
    there left it unasked for as long as it worked. **Not:** a sign-in prompt. "No agreement on
    record" is a condition that holds until it is met, not an occasion (`docs/prompt-rules.md`'s
    test), and the card is where the bank lives. Once agreed, the card shows the date (`agreedAt`).
    One query serves every connection's `needed`, `review` and `agreedAt`.
  - **The record** (`bank_consents`): user, connection, provider, version, the SHA-256 of the text,
    where it was agreed (`source`: `web` or `console`), IP address, browser and time, and
    `withdrawn_at`, set by `BankConsent::withdraw()` from every way a connection ends: Disconnect
    (`BankConnector::disconnect()`), the ledger purge and closing the account. The agreement says
    Disconnect is how to stop, so the record shows when that happened. Written before the provider is asked, so it stays even when the
    claim then fails (its connection id stays null). Both keys null on delete: it outlives a
    disconnect, a purge and a closed account with no link back to the person. It is in the user's
    data export.
  - **Closing the account erases the address and browser** (`BankConsent::anonymizeFor()`), and what is
    left, the provider, the wording's version and hash, `source` and the two dates, is kept for good.
    Plaid's addendum (Schedule 1 §1(a), read in the November 2023 text) asks for records of the consent,
    naming its versions, and for them on request; it sets no period and does not ask who held the device.
    **Not:** aging the rows out, which would need a period nobody has stated and could throw away the one
    thing a provider may ask for; nor keeping the address, which identifies a person who asked to be
    forgotten. A disconnect or a ledger purge erases nothing, since the account is still there. Read the
    addendum in force before Plaid is switched on, in case its terms have moved.
  - **The console asks too** (`finuoso:bank-connect`). Before a connect, and before a repair the card
    would ask about (`neededFor()`), it prints the card's wording (`text()`) and asks whether the
    owner has read it and agreed. No is the default, so `--no-interaction` refuses, and a refusal
    comes before the token is asked for. A yes is recorded as the card records it, before the
    provider is asked, through `recordFromConsole()`: same version and hash, `source` `console`, and
    no address or browser, since there is no request of the user's. **Not:** writing nothing, which
    left a connection with no agreement on record, nor a record that looks like the card's. The
    operator vouches for the owner's agreement here, and `source` is what keeps that distinction
    on record. Re-linking (`--connection`) claims nothing and asks nothing.
- **Widget rule.** A widget's answer travels through the browser, so on its own it proves nothing.
  Three pieces close that.
  - **The page widens only its own CSP.** `ConnectionsPanel` collects the `cspSources` of every widget
    it draws (the offered provider's, and each Reconnect's) and `AccountController` hands them to
    `App\Support\CspAllowances`, a scoped holder `SecurityHeaders` reads after `$next()` and **spends**
    (`pull()`), so the next response in a long-lived process does not inherit the widening. It admits
    only `https` origins on a fixed set of directives (never a keyword), and a directive the policy
    does not state (`frame-src`) starts from `'self'`.
  - **The answer is bound to a nonce we issued.** `App\BankSync\WidgetNonces` puts one per page load
    into the setup option the flow names (`ConnectFlow::$nonceOption`), keeps the last five in the
    session (two tabs must not refuse each other) and spends it on the post before the provider is
    asked anything.
  - **The provider proves the rest.** `BankDataProvider::verifyConnect()` checks the provider's own
    signature over the nonce and the answer, or, for a provider whose answer is a short-lived public
    token, the server-side exchange of that token is the proof. `BankConnector::connect()` and
    `reconnect()` call it whenever handed a nonce. The page always hands one; the console never does,
    since its operator pastes a credential by hand.
  - The answer posts as JSON through a plain hidden form (`#bankWidgetForm`,
    `resources/js/bank-widget.js`), not a modal, so its redirect and flash are every other card
    action's; its shape stays the adapter's, decoded with a depth limit. `bank-widget.js` holds the one
    provider-specific line: how each vendor's setup call is spelled.
  - **A widget that needs a session gets it at the click.** A flow with `ConnectFlow::$session` (Plaid's
    link token) is opened by `POST /bank-connections/widget-session`, which asks the adapter's
    `widgetSession()` while the vendor's script loads. **Not:** creating it as the card is drawn, which
    spent a provider call on every Accounts page view, for a token that expires. The endpoint checks
    what Connect checks, before the provider is asked: the offered provider and the row quota for a
    new connection; for a repair, a reconnectable connection of the reader's own on that provider,
    whose stored secret is handed over as `$repairing`. It shares the `bank-connect` limiter.
- **Reconnect-and-link rule.** Every lifecycle change goes through `BankConnector`, so the console and
  the Accounts page cannot disagree.
  - A dead credential is **repaired in place** (`reconnect()`: new credentials on the same row, Active
    again, links and identities intact). **Not:** a second connection, which strands the ledger links on
    the dead one, since a ledger has exactly one feed.
  - A **live** feed keeps its ledger, and linking another to it is refused (`BankConnector::keeps()`,
    which the console's picker asks too). A feed from a connection no longer Active gives its ledger up
    to whoever links it next, in one transaction, and so does a live feed on a provider no longer
    offered to its owner when the new feed is on the one that is (the drain, one ledger at a time). A draining connection
    with nothing linked is skipped rather than synced, since it would only spend its owner's quota.
  - `disconnect()` releases the links, wipes the credential, has it removed at the provider where the provider allows (the removal rule), and
    **keeps the written rows** as the record of what the connection brought in. Every row it never wrote
    (staged, pending, held, dismissed, vanished) is deleted: a connection that can never be reconnected
    can never promote, review or restore one, and keeping them kept a copy of the bank's history for no
    purpose.
  - Those kept rows do **not** keep a deleted synced row deleted when the same accounts come back on a
    *new* connection: staging identity is per connection (`bank_connection_id` + `external_id`), so the
    new one stages afresh, bounded by the handover start (`BankConnector::handoverFrom()`), not the old
    identities. Reconnect, which repairs the same row, is the path that keeps them.
  - Reconnect does not revoke the old credential: it is usually dead already, and where it is not (a
    widget repairing an enrollment) revoking could end the enrollment just repaired. A **Disconnected**
    connection is refused by `reconnect()` itself: disconnecting is final, and reviving the row would
    make a connection past the cap.
- **Secrets rule.** `bank_connections.credentials` is an `encrypted:array` cast (APP_KEY), `$hidden`,
  never logged, and omitted from the data export with a reason: an export is a file that gets emailed
  and left in Downloads, and a restored account reconnects. **Rotating `APP_KEY` without
  `APP_PREVIOUS_KEYS` makes every connection unreadable.** With it, `finuoso:rotate-key` moves them
  onto the new key and the status page's key check samples them; a new encrypted column anywhere in
  bank sync goes into `App\Support\EncryptedColumns` or it is lost at retirement.
- **Removal rule.** A credential leaving Finuoso is removed at the provider by a queued job,
  `App\Jobs\RemoveBankCredential`, never by a call made once inline. **Why:** a provider that bills
  per connection (Plaid) bills a credential nobody told it to forget for as long as it exists, and an
  inline call lost to a provider that was down for a minute was billed for good, with a log line as
  the only trace.
  - Four ways in, all through `RemoveBankCredential::request()`: `disconnect()`, *Delete stored data*
    (`LedgerDataPurger`), closing an account (`UserAccountDeleter`), each after its commit, and a
    `connect()` whose `claim()` succeeded but whose row never saved, since nobody else holds that
    credential. A provider whose `revocable` capability is false (SimpleFIN, revoked by the user at the
    Bridge) queues nothing.
  - **The job carries the credential**, because by the time it runs the row's copy is wiped or the row
    is gone. It is `ShouldBeEncrypted`, so the whole payload, in `jobs` and in `failed_jobs`, is
    encrypted under APP_KEY. A key retired while a removal still waits makes that job unreadable, so
    let the queue drain before `APP_PREVIOUS_KEYS` drops a key.
  - **Every failure retries**, not only an outage: a refused application key leaves the credential
    billed too, and the operator can fix that. Six tries over about seven hours. A credential the
    provider no longer has (`ProviderCredentialGone`, a kind of `ProviderAuthFailed`) is **done**.
  - Out of tries, the job fails with a sentence naming the connection and the cost, which
    `AlertOnFailedJob` mails to the operator; `queue:retry` sends it again once the cause is fixed.
  - It **releases rather than throws**, so a caller on the sync driver (the tests, a stack with no
    worker) is never stopped by a provider that is down. Every caller is deleting something its owner
    asked to delete.
- **SSRF rule (SimpleFIN).** A setup token is a base64 URL the server **POSTs to**, chosen by whoever
  pastes it. The claim URL and the Access URL it returns must be https on a host in
  `finuoso.bank_sync.providers.simplefin.hosts`, redirects are not followed, and the Access URL's
  embedded credentials are split into the secret so no URL an exception could echo carries them.
  - On an allowed host `assertAllowed()` also refuses credentials of the URL's own, any port but 443,
    and whitespace, control bytes or a backslash, which a second URL parser might read differently.
    Guzzle re-serializes the URI so no differential was found, but nothing pinned that. The path stays
    open: the protocol lets a server choose its own, and the hosts list is the operator's to widen.
  - Not following redirects is load-bearing: as of 2026-10-21 the protocol's published demo token 302s
    from `bridge.` to the home page of `beta-bridge.`, and a client that followed would POST somewhere
    nobody chose. (For a dev run, the demo Access URL
    `https://demo:demo@beta-bridge.simplefin.org/simplefin` still answers.)
  - **`beta-bridge.` is the live host, not a demo one.** A real setup token decodes to a
    `beta-bridge.simplefin.org` claim URL; `bridge.simplefin.org` is the website. Narrowing the list
    to `bridge.` refused the first real token in production. Narrow the default only on a real token's
    evidence, never on a host's name.
  - **Connecting is rate-limited per user** (`bank-connect`, `finuoso.bank_sync.connect_per_hour`, ten
    an hour, shared by Connect and Reconnect): every attempt is a request this server makes to the
    Bridge, and on a shared instance a loop of bad tokens could get the server's address blocked,
    stopping sync for every user.
- **Plaid adapter rule.** `App\BankSync\Providers\Plaid\PlaidProvider`, switched on by `BANK_SYNC_PLAID`
  with the operator's `BANK_SYNC_PLAID_CLIENT_ID` and `BANK_SYNC_PLAID_SECRET`, for the environment
  `BANK_SYNC_PLAID_ENV` names (`production` by default; `sandbox` in dev, with its own secret). Proven
  against the sandbox on 2026-12-23, from the console and through Link in a browser.
  - **The proof is the exchange.** Link's answer is a short-lived public token, and
    `/item/public_token/exchange` turning it into an access token is what proves it, so
    `verifyConnect()` checks only its shape. The secret kept is `access_token` and `item_id`.
    `client_user_id` is the user's id, never an address: Plaid forbids personal data there.
  - **Reconnect is update mode.** The session is made with the stored access token, and Plaid keeps
    that token, so a repair's public token is never exchanged: `claim($input, $repairing)` checks the
    stored secret with `/accounts/get` and hands it back.
  - **The first pull is waited for.** Straight after the exchange Plaid answers `PRODUCT_NOT_READY`
    until its first pull lands (about four seconds in the sandbox), and the connector discovers
    accounts in the same request. `claim()` polls for up to twelve seconds; past that, `NotReady` is a
    `ProviderUnavailable` and the next sync is the retry.
  - **Every new connection asks for two years.** The link token carries `transactions.days_requested`
    730, Plaid's ceiling, whatever `initial_history_days` says, and `maxHistoryDays` is 730 to match.
    **Why:** Plaid fixes the depth when the bank is connected and it cannot be raised after, so asking
    for only what the first sync imports capped every later reach back at that. What is imported
    stays `initial_history_days` (90 by default); raising it later fills older days in on the next
    sync of every Plaid connection (the fill-in below). Repairs carry no `days_requested`, since update
    mode keeps the item.
  - **The rest of the history comes later, and the engine waits for it** (the history rule). Plaid
    sends the latest days first and the older ones a minute or more after. `historyComplete()` reads
    `transactions_update_status` from `/transactions/sync`, one row and no cursor kept: `NOT_READY` and
    `INITIAL_UPDATE_COMPLETE` mean more is coming, and anything else, an unknown status included,
    reads as complete. The sandbox cannot show the gap, since its history is complete within seconds.
  - **Reads are date windows.** `/transactions/get`, 500 a page and at most 20 pages a window, fits the
    engine's chunked windows as SimpleFIN's do. **Not:** `/transactions/sync`, whose cursor the engine
    has nowhere to keep. Pages are read by offset, so a row Plaid adds or drops mid-read moves every
    later row across a page edge: an added one is read twice, a dropped one is skipped. Plaid's
    `total_transactions` moves with it, so a read whose total changes starts again from offset 0, at
    most twice (`MAX_RESTARTS`); the last pass reads on, keeps what it found once per
    `transaction_id`, and warns that a row may be missing. A drop and an add between the same two
    pages leave the total alone and are not seen. Balances come from the same response, as of Plaid's last refresh
    (`last_updated_datetime`, else the sync's time). **Not:** `/accounts/balance/get`, which is billed
    per call.
  - **Signs.** Plaid's amounts are positive for money out, so every one is negated, and a credit or
    loan balance is an amount owed, so it is negated too. Only a deposit account's available balance
    is kept. A card payment and a refund are documented as negative, so both land as inflows. **The
    sandbox is wrong about this**: it sends its card payment as +2078.50 (read 2026-12-27), and flipping
    a card's signs to suit it would turn every real payment into a charge. Not yet seen on a real card.
  - **The payee is `merchant_name`, unless it is a fragment.** Plaid read "SparkFun" as the merchant "FUN", at
    `LOW` confidence. A name that appears in the description only inside a longer word, and that no
    `counterparties` entry holds at `HIGH` or better, is dropped for the bank's own description
    (`PlaidProvider::merchant()`). **Not:** dropping every low-confidence name, since Plaid also sends good
    ones at `LOW`.
  - **Errors are our words.** Each `error_code` maps onto the three exceptions with a sentence of our
    own, and Plaid's `error_message` is never shown or logged. A login the bank wants again is
    `ProviderAuthFailed`, and so is an item Plaid no longer has (`ITEM_NOT_FOUND`), whose fix is a new
    connection.
  - **Every way out removes the item** (`/item/remove`, through the removal rule), which is also the
    cost control, since each connected item is billed monthly. `ITEM_NOT_FOUND` and
    `INVALID_ACCESS_TOKEN` are `ProviderCredentialGone`, so a removal that meets either is done.
  - **CSP:** script and frame `https://cdn.plaid.com` (checked to resolve, 2026-12-23), connect the
    environment's API host. An OAuth bank opens Plaid's own popup and finishes under
    `Cross-Origin-Opener-Policy: same-origin` with no redirect URI (sandbox, Chromium, 2026-12-23).
    Safari and phones are untested.
  - **Driving the sandbox:** First Platypus Bank, `user_good` / `pass_good`; its OAuth twin asks for
    the code `1234`.
- **The Teller note.** A widget adapter, Teller, was built for the hosted instance and removed in
  2026-12 when the service shut down; it was never offered. The adapter, tests, fixtures, config and
  env keys left together. The widget seam stayed (ConnectFlow's Widget kind, `CspAllowances`,
  `WidgetNonces`, `verifyConnect()`, `bank-widget.js`), covered by `FakeBankProvider` and
  `BankConnectionPageTest`. `2026_12_07_000001_disconnect_teller_connections` disconnects any
  connection still naming it, since only a disconnected row is never asked for its adapter: the one
  exception to "never remove a key from `ProviderRegistry::TYPES`". What it taught a next widget
  provider:
  - **Check the script host before it goes into a CSP allowance**, and again before switching the
    provider on. Teller's CDN host ended as a CNAME to nothing, and an allowance for such a host admits
    whoever claims it next, on the page where bank credentials are entered.
  - **Read the frame origin off the script**, never guess a wildcard; a blocked frame reaches
    `/csp-report`.
  - In the first sandbox run, settle: which sign means money out; what the signature is computed over;
    whether an OAuth bank opens a popup (`Cross-Origin-Opener-Policy: same-origin` would sever it);
    whether a repair's answer carries the same proof a new connection's does.
  - Map the provider's own "this enrollment is gone" status to `ProviderAuthFailed` (a bare 404 was
    retried forever and the card never offered Reconnect), and an account closed since it was listed to
    a skipped account with a warning, so one closed card does not fail every sync.
  - Never read an account-number field; the contract has nowhere to put it.

## Linking a feed to a ledger

- **First-link rule.** Between a pasted token and a ledger with transactions in it there used to be a
  page load per account and a **Sync now** only a flash mentioned. Two things replace it.
  - A connection that has **never synced fetches on its first link**
    (`BankConnectionController::firstSync()`, from both link endpoints), inline, because the reader is
    on the page that shows the result.
  - A fresh connection with **several accounts and none linked** shows one form for all of them
    (`ConnectionsPanel::setup()` → `PUT /bank-connections/{c}/links`, `linkAll()`). A ledger of the same
    name is pre-picked, each offered once; with no ledgers at all the default is a new one; otherwise
    the picker is left at "Not now", so someone with their own ledger names does not get a second set by
    pressing Save. Each row carries the same Import from as the per-account rows (`starts[id]`; blank
    is the page's default), and a ledger another feed holds is not offered, since taking one is the
    feed-change dialog's question. So the form touches nothing already linked and confirms nothing. The
    per-account rows wait behind a disclosure, and are all there is once anything is linked. A
    single-account connection keeps its one row.
- **Handover rule.** A ledger moving to a new feed starts where the old one stopped, not on the day of
  the link. `BankConnector::handoverFrom()` takes the newest row any feed wrote into that ledger
  (`source = Sync`), the day after it, less the near-match window (`DuplicateDetector::NEAR_MATCH_DAYS`,
  3), so a connection that sat in NeedsAttention for a month hands over that month. The overlap is safe:
  another provider's ids never match, but the same amount within the window does, so those rows are
  **Held**, never doubled.
  - A ledger no feed has written into falls back to the feed's own `sync_from`, then to the own-history
    rule. A feed re-saved onto the ledger it already feeds keeps its own start (recomputing from its own
    rows moved it back three days, before the date its owner chose). A ledger **not made yet** takes
    everything received, since nothing in it can repeat. An explicit date still wins, and the console
    and the Accounts page both default to `suggestedSyncFrom()`.
  - **The engine's half**: a linked feed that has **written nothing yet** is fetched back to its
    `sync_from` (capped at the provider's history depth) on every sync until it writes, because the
    first window (`initial_history_days`) and the overlap window can both start after a handover date.
- **Own-history rule.** A first feed into a ledger that already exists, which no feed has written into,
  starts from what that ledger **holds** (`BankConnector::ownHistoryStart()`), not today, which threw
  away up to 90 days the bank had already sent. The ledger's own rows (`source` Manual or Import) dated
  from the bank's oldest day decide it: **none**, and everything received repeats nothing (`clear`);
  **some**, and the feed picks up the day after the newest less the near-match window (`ledger`), the
  handover arithmetic (`pickUpAfter()`, never later than today). The overlap meets the duplicate tiers
  and is held, so the suggestion bounds the held review rather than avoiding it, and *everything* stays
  a legitimate answer. Only the newest row is read, not gaps: a ledger with holes is something its
  owner knows and the page cannot, which is why this is the one case the page **asks**.
- **Import-from rule.** The page **states** the default ("Import from Sep 28, 2026, where this
  ledger's last bank feed left off") and offers **Change** only where there is a real choice. A blank
  date box read as a field that had to be filled.
  - No options for a ledger an earlier feed wrote into (any other date repeats or loses days); for the
    ledger a feed already feeds, everything available or the current start; elsewhere everything
    available, today, or another date.
  - **The exception is a first feed into an existing ledger** (the own-history rule): its default reads
    the owner's own history, which only they can confirm, so the options are drawn **open** with the
    suggestion picked and marked (`ask` on the choice), each saying how many of the ledger's rows it is
    dated over: the rows a near match would hold for review.
  - All of it is `ConnectionsPanel::starts()`, per ledger choice, from `suggestedStart()`, which also
    says which case answered. It is drawn **only while a feed's ledger is being picked or changed** (CSS
    hides `[data-bank-start]` outside `.is-editing`); at rest it would only restate a date chosen months
    ago. The default **posts nothing**, so the server's rule decides.
  - **Nothing before `bank_connections.fetched_from` is offered or accepted**
    (`BankConnection::availableFrom()`, enforced by the link validation). That column is the oldest day
    any successful request covered, the minimum of every sync's windows: what the provider has actually
    answered for, not the oldest row's date. A default older than it reads as "everything the bank has
    sent", and a handover that far back says the days between are missing.
  - **History rule.** `fetched_from` and `last_synced_at` are recorded only once the provider holds the
    connection's whole history. While either is still unset, the engine asks
    `BankDataProvider::historyComplete()` **before** the fetch (history that completes in between is
    then fetched next time, never recorded unseen). Until it says yes, a sync stages and writes what it
    got and records neither column, so the next window is a first sync's again. **Why:** a provider
    that gathers history after the claim (Plaid) answered the first sync with the latest days only;
    recording `fetched_from` 90 days back then stopped every later window at the overlap, and the
    older rows never arrived. The retry is `BankSyncer::HISTORY_RETRY_SECONDS` (two minutes): inline
    callers queue a delayed `SyncBankConnection`, and inside that job, whose uniqueness drops the
    engine's own dispatch, the job releases itself, up to twelve runs (`$maxExceptions` keeps failures
    at three). Past those the connection is still due, so the schedule asks again. It is not an error,
    so `last_error` is untouched and the attention mail never hears of it; the Sync now and first-link
    flashes say the older rows are still on their way, and the card reads *Fetching older
    transactions…* rather than *Not synced yet* while a connection with no error has staged rows but
    recorded no sync (`ConnectionsPanel`'s `fetching`). SimpleFIN answers true without a request.
  - So `initial_history_days` defaults to SimpleFIN's cap (90): for SimpleFIN the first sync is the one
    chance to receive the oldest days. Plaid holds 730 (the Plaid adapter rule), so for it the setting
    is how much of that is imported. **Not:** a "fetch back" on the confirm, which could never return anything
    older. A connection whose first sync asked less (a shorter setting, or before the column existed) is
    **filled in once**: while `fetched_from` is later than the first-sync depth, the next sync reaches
    back to it.
  - Every window is clamped to the provider's oldest **whole** day (`BankSyncer::oldestDay()`): 90 days
    back from now crosses into a partial day, which SimpleFIN caps with a warning that lands as the
    connection's last error. SimpleFIN's `maxWindowDays` is 44, because the Bridge warns that any request
    over 45 days "may be capped" (its developer page still says 90) and `fetch()` asks one second past
    the window's end. A first sync is three requests for the same 90 days.
- **Accounts-page rule.** The card prints and decides nothing: which ledgers a feed may take
  (`keeps()`), whether a connection is draining, whether it may be reconnected and when it may sync are
  all `ConnectionsPanel`'s, asked of the same connector and registry the endpoints use.
  - **Both flows are drawn**: Paste through the connect modal, Widget as a button opening the provider's
    script. **The endpoints accept only what the card draws**: `store` reads exactly the offered flow's
    input (a pasted field, or a widget answer with a nonce this session issued), and `update` 404s
    anything `ConnectionsPanel::reconnectable()` withholds (anything not NeedsAttention on a served
    provider).
  - **Sync now runs inline** (as `--now` does), because the reader is looking at the result. It waits
    out the provider's `minIntervalMinutes` (the Bridge refreshes from banks about daily, so sooner
    spends quota on nothing) and sits behind the `bank-sync-now` limiter
    (`bank_sync.sync_now_per_hour`) for presses the interval cannot see, since a failed sync records no
    `last_synced_at`. `App\BankSync\ManualSync` is one press, for the page and the client API alike.
  - **Inline has a budget**: both paths pass `ManualSync::INLINE_BUDGET_SECONDS` (20) to `BankSyncer::sync()`, and
    `fetch()` checks the clock before each chunk after the first. Past it, it throws
    `SyncOutlastedRequest` before anything is mirrored and the controller dispatches
    `SyncBankConnection`, saying the sync carries on in the background. A first sync at up to 30 seconds
    a request outlasted nginx's 60-second `fastcgi_read_timeout`. A routine sync is one chunk and never
    reaches the check. It is not a `ProviderException` and never `last_error`.
  - **No step-up** (`RequiresRecentAuthentication`): that guard is for actions that grant a way in or
    hand data out. Connecting pairs *the attacker's* token with the victim's ledger at worst, and no
    endpoint shows a credential.
  - The setup-token field carries `data-allow-digits` (a base64 string is digits and letters by design).
  - A resting feed row's **Status** column (`App\BankSync\FeedFreshness`): Active / Not linked /
    Paused, and *Bank data as of* `remote_accounts.balance_as_of`, tinted once `STALE_AFTER_DAYS` old on
    an Active feed, the one per-account signal for a bank that stopped reporting while every sync
    succeeds. `/api/v1/accounts` publishes the same reading. The bank's balance is not on the card; it is the ledger's business.
  - The card ships **collapsed** and opens on its own only when something waits for its owner
    (`ConnectionsPanel`'s `expanded`): a connection in NeedsAttention or with `last_error`, or a bank
    account no ledger takes yet, which is where a fresh connection lands. A `#bankConnections` link (the
    attention nudge's) opens it through `bank-link.js`.
  - The ledger header says which feed writes into it; the `bank-connection-attention` nudge and the
    attention mail are how an owner hears a sync has stopped.
- **Link-time promotion rule.** Linking a bank account is the moment its staged rows become eligible,
  so `BankSyncer::promoteStaged()` writes them at once, with **no provider request**. Sync now is locked
  for the provider's minimum interval (six hours for SimpleFIN) because *asks* cost quota, not because
  writing does, and a link that wrote nothing until the next sync looked broken. It honors
  `skipReason()`, so a draining, suspended or accounts-off feed still writes nothing.
  - **Create a new ledger** (`account_id=new`, `BankConnector::createLedgerFor()`) serves a bank the
    user has no ledger for. It is named for the bank account (made unique), typed from its name, and
    opened at the bank's balance on the day the bank read it (`balance_as_of`, never later than today).
    The history written next lands inside that balance and the opening-balance rule takes it back out.
    Created and linked in one transaction; a refused link leaves no orphan.
- **Account-type rule.** A new ledger takes the type the provider reports (`ProviderAccount::$type`, kept
  on `remote_accounts.account_type`), and is typed from its name only when the provider does not say
  (`AccountType::guessFromName()`, SimpleFIN always). Plaid's type and subtype decide: a loan of any kind,
  a home equity line included, is `Loan`; a card is `CreditCard`; a 401(k) or IRA is `Investment`; a CD or
  money market account is `Savings`; an HSA is `Other`, because it is not cash on hand.
  - **Why:** the name guess knew only "saving" and "credit", so a household's 401(k), HSA, mortgage and
    car loan all arrived as Checking and its home equity *line of credit* as a card. Every loan then
    netted against cash on hand, which read $0.
  - **An existing ledger is never retyped**: its type may be its owner's correction. They change it in Edit
    Account.
- **Opening-balance rule.** A ledger's starting balance was stated for the **end** of
  `accounts.balance_as_of`, so a feed row dated on or before that day is already inside it. Writing one
  lowers the opening by the row's amount instead of moving the balance, and `started_on`, where the
  history begins, moves back to the day before the feed's first day (`sync_from`, or its oldest row if
  older). `App\BankSync\OpeningBalance::absorb()`, called in the same transaction as the write from both
  places a feed writes rows: the sync's promotion and *Add* in the held review. A ledger's CSV import
  calls it too (`docs/csv-import-rules.md`).
  - **Two dates, and only one of them moves.** `started_on` dates the opening line and only ever moves
    back; `balance_as_of` never moves as rows land. **Why:** with one date, the first batch moved the day
    the next was judged by, so 2024's file and then 2025's counted 2025 twice. A new ledger sets both to
    the same day, and so does Edit Account when the balance or its date changes. Any other edit there
    posts the moved `started_on` back untouched, so it must leave `balance_as_of` alone.
  - **Ledgers from before the column keep the date they had.** The migration copied `started_on`, so one
    whose start had already moved keeps the moved date: the original was never recorded. A null reads as
    `started_on` (`Account::balanceStatedOn()`), the same answer, so an older export restores with no
    `FORMAT_VERSION` bump.
  - **A row taken in is marked** (`transactions.in_opening`), and undoing the row undoes its part in the
    opening, so today's balance stays put. Deleting it gives its amount back. Changing its amount moves the
    opening by the difference. Dating it after `balance_as_of`, or moving it to another ledger, gives the
    amount back and unmarks it, and it counts like any other row from then on.
    - `Transaction`'s `updating` and `deleting` hooks ask `OpeningBalance::settle()` and `release()`, so
      the web, the API and transfers share one rule. **A query-builder delete skips the hooks and must
      call `release()` itself**, as the bulk delete does. The ledger's lock comes first and clears the
      mark, so a second press gives nothing back twice.
    - **Not:** the row's date alone, which cannot tell a row that was in the balance from one the bank
      posted late, and would swallow that one's delete.
    - **Stating the balance again clears the ledger's marks**: the figure is now the one typed, and every
      row counts on top of it.
    - **Limits.** Rows from before the column are unmarked, so deleting one still moves the balance. *Move*
      drops the mark without giving anything back, because its confirm says the old ledger's balance
      changes. A row dated past `balance_as_of` and then dated back is not taken in again.
  - **Why:** `Account::currentBalance()` is the opening plus every row, and `started_on` bounded
    nothing. A ledger opened at today's balance (the first-run setup, the Accounts page) took the
    own-history rule's 90 days on top of a balance that already held them. So did *Create a new ledger*
    on a fresh connection, which subtracted the staged rows when there were none yet: a connection
    fetches its history only on its first link, after the ledger is made.
  - **The ledger shows it.** The last page of an unfiltered ledger ends on an *Opening balance* line
    (`LedgerController::openingLine()`), for every ledger, synced or not: without it a feed's running
    balances started from a figure nothing on the page named. It is drawn and never written. **Not:** an
    opening-balance *transaction*, which the worksheet, the reports, the category review and the duplicate
    tiers would each have to be taught to leave out. Its date is left off when older rows exist.
  - **Not at link time.** Rebasing the opening when the feed is linked misses the same rows, for the
    same reason. Applying it as rows are written works however they arrive: inline, from a first sync
    that outlasted the request and finished as a job, or added from the held review.
  - **Not a suggested start at the opening date.** It fixed only a ledger whose owner kept the default,
    did nothing for a new ledger, and left out the history that is most of the reason to connect a bank.
  - **A feed's first sync is history; what it writes later is news.** Once the first sync is over, a feed's
    row is inside the balance only if it is dated on or before `started_on`. So a row the bank posts late
    and dates before the link (pending at the link, say) counts, as it should: it was never in the
    balance. The first sync lasts until the connection has finished one (`last_synced_at`), since a
    provider still gathering history sends it in several batches (the history rule), and for a feed linked
    later, until it has written into this ledger. **Not:** `balance_as_of` alone, which never moves and
    would swallow every late row.
  - **Limits.** A held row from the first sync that its owner adds after that sync wrote others counts on
    top, since by then it looks like a late one; this needs a ledger with rows of
    its own overlapping the feed. The rows moving in with a feed (*Move*) are not passed through it:
    *Create new* subtracts them, and an existing ledger takes them as it always did. Ledgers already off
    before this rule are not repaired; their owner sets the balance from the bank (below).
- **Set-from-bank rule.** *Doesn't match your bank?* under the ledger's Cleared balance is the repair for
  a balance that is off: the owner types the bank's figure and the starting balance moves by the
  difference (`LedgerBalanceController`, `OpeningBalance::stateFromBank()`). No transaction changes,
  `started_on` stays, and `balance_as_of` becomes the day the figure is true at.
  - **Not:** a field in Edit Account, where it was first built. A wrong balance is noticed on the ledger,
    and beside the starting balance it explained that figure's change instead of the one being asked about.
    The dialog names the Cleared balance before and after, and never the starting balance.
  - **It is compared with Cleared, not Balance**: a bank has not seen an uncleared row. The dialog counts
    those, since one the bank already shows should be marked cleared first. It fetches its figures as it
    opens, because that tick moves them without a reload.
  - **Every cleared row inside the figure is marked `in_opening`, and every other row is unmarked.** So
    deleting a doubled row afterwards, or importing a missing one, leaves the figure right.
  - **On a ledger a feed writes into, the day is the feed's last reading, not today**
    (`App\BankSync\BankBalance`), and the dialog offers the balance it reported. **Why:** a purchase the
    bank shows today arrives with the next sync, which counts it as news, so today's figure would hold it
    twice. A feed that is paused, or has not read a balance in `STALE_AFTER_DAYS`, is asked to sync first.
  - **The server holds the dialog to what it said.** The cleared balance its sentence was worked out from
    is posted with the figure, and a ledger that has changed since is refused.
  - **Limits.** It corrects the balance, not a missing or doubled transaction, so reports may stay off. A
    held row added afterwards counts on top although the bank's figure had it, so the dialog links to the
    review page first.
- **Drift-notice rule.** On a ledger a feed writes into, the header says when the bank's last reported
  balance is not the ledger's cleared balance on that day (`BankBalance::driftNote()`), above *Doesn't match
  your bank?*, with a link to any held rows. It changes nothing.
  - **It speaks only when nothing ordinary explains the difference.** It is silent when the bank's figure
    is the cleared balance with the pending rows added, with the cleared rows dated after the reading added,
    or with both. **Why:** some banks count pending charges in the balance they report, and some report a
    balance older than their newest rows.
  - **Silent while the rows may be incomplete**: a first sync not finished, a last sync that failed or
    warned (`last_error`), rows staged and not yet written, a paused feed, or no balance read in
    `STALE_AFTER_DAYS`.
  - **It follows a tick.** Marking a row cleared repaints it with the Cleared figure, from the same answer
    (`TransactionController::status()`), so both come from the server's one sentence.
  - **Limits.** A bank that counts only some pending rows, or that reports a new balance before the rows
    behind it, is named as off until the next sync. If real feeds do that often, wait for a second reading
    that disagrees before saying it.
- **Feed-change rule.** Pointing a linked bank account elsewhere, moving its start date, unlinking it,
  or taking a ledger another live feed keeps must be **confirmed**, and the confirm says what it does.
  The form asks `GET /remote-accounts/{id}/link/preview` (`BankConnector::previewLink()` → `LinkImpact`)
  on submit, `bank-link.js` holds the post when `needs_confirm` is set, and the server **refuses an
  unconfirmed change on its own account**; a failed preview just submits. Only a first link to a free
  ledger asks nothing. The dialog exists because a Written row is bound to its ledger transaction, so
  re-pointing a feed alone leaves its history behind.
  - **Move** carries the rows the feed has already written (`planMove()` → `MovePlan`, one plan both
    shown and obeyed), from the linked ledger or, for a feed unlinked earlier, from the ledger holding its
    newest written row (`lastWrittenLedger()`, derived from the staging rows' transaction links), which
    is why a pending move is itself a reason to confirm. A linked row goes too, unless its other side is
    already in the target; that one, and anything the target already holds (same bank id, same
    fingerprint, or a same-amount row inside the near-match window), stays behind and is counted. The move is one `UPDATE` in the link's transaction, since nothing
    a fingerprint reads changes. A feed that moves rows keeps its own start date.
  - **Create new** opens the ledger at the bank's balance less the rows moving in; the staged rows
    then go through the opening-balance rule.
    An **earlier start date** writes what is already staged from that date and asks the provider nothing.
  - **Taking a ledger** from a live feed is `link(takeOver: true)`, reachable only through a confirmed
    change. The picker lists such a ledger under *Already fed* and names its feed in a note once picked,
    not in the option, because a native select is as wide as its longest option.

## Staging and promotion

- **Staging rule.** A provider's answer is mirrored into staging first, deciding nothing:
  `remote_accounts` (what the provider reports, plus the ledger it feeds) and `remote_transactions`
  (every row it has ever sent). The ledger is written only by promotion. Staging is the
  provider-agnostic seam and the memory the ledger cannot be: a remote row outlives the ledger row it
  produced.
- **Unlinked-retention rule.** A provider reports every account behind a credential, including a
  spouse's or a business account never meant to be linked. A bank account that has **never fed a
  ledger** (not linked, nothing Written) keeps only its last `bank_sync.unlinked_retention_days` (90) of
  pending, staged and vanished rows; `BankSyncer::pruneUnlinked()` runs on every sync. 90 is the
  provider's history depth, so linking later loses nothing a fresh connection could have had.
  `RemoteAccount::availableFrom()` is the connection's floor raised to that window, and every
  per-account caller asks it. An account that has fed a ledger and been unlinked keeps its rows, since
  a relink writes them from the handover start.
- **External-id identity rule.** A provider's id is a transaction's identity, and it is **only unique
  within one account**: keyed on the id alone, SimpleFIN's demo data (timestamps shared by two
  accounts) replaced one account's rows with another's. Staging is unique on
  `(remote_account_id, external_id)`, the ledger on `(account_id, external_id)`, and every merge keys on
  the pair. The id beats the fingerprint: a remote row already carrying a ledger row's `external_id` is
  reconnected to it, never re-checked against the dedupe tiers.
- **Promotion rule.** A linked account's posted rows dated on or after its `sync_from` go through the
  **same** category tiers and dedupe tiers a CSV row does (`app/Import/`). A row neither dedupe tier
  flags is written as `source = Sync`, `status = Cleared`, with its `external_id`. A row either tier
  flags is **Held** and not written, because the dedupe rule promises neither tier decides, and the
  realistic case is a first sync overlapping months of CSV history (the held-review rule). The Bridge's
  `payee` is a cleaned name while a bank CSV's is the raw statement string (which the Bridge sends as
  `memo`), so overlap mostly lands in the near-match tier. The one difference in the category tiers is
  that a provider's hint is suggested by meaning and never by spelling (the concept rule in
  `docs/csv-import-rules.md`). Resolved categories apply; a suggestion is
  stored on `suggested_category_id` and never applied, the import preview's line. `sync_from` defaults
  as the own-history and handover rules say, so linking re-fights only the near-match window.
- **Pending stays out.** A pending row is staged and **never** enters the ledger: it updates in place
  when it posts (same id), and is marked **Vanished** when a fetch whose window covers it stops
  reporting it (released, or re-posted under a new id, which arrives as a new row). Whether pending rows
  should feed the worksheet is ROADMAP's open question; nothing writes `TransactionStatus::Pending`. The
  overlap window (`overlap_days`) is what lets a sync see the transition.
- **A decided row stays decided**, and so **a deleted synced row stays deleted.** Held, Written and
  Dismissed rows are not reopened by a provider repeating itself on every overlapping window; only
  `last_seen_at` moves. Deleting a synced transaction nulls the remote row's `transaction_id` and leaves
  it Written, so the next sync does not bring it back.
  - **The ledger-deletion rule**: deleting a whole ledger is the exception. `Account::deleting` returns
    its synced rows to Staged first, so linking the bank account elsewhere writes them again from its
    `sync_from`, through the duplicate tiers. It must run before the cascade, which would leave them
    indistinguishable from rows deleted one by one, and it is silent. Purging ledger data needs no such
    care: it deletes the connections and their staging rows.
  - **The reset rule**: the owner can overrule it with "Not linked / Reset" on the Accounts page,
    confirmed through its own **Reset** button in the feed-change dialog (never a checkbox beside
    Unlink, so it cannot ride along unnoticed). `BankConnector::reset()` returns to Staged exactly the
    Written rows whose ledger transaction is gone, the bulk-delete case. Rows still in a ledger are left
    alone; moving rows is the dialog's Move. The dialog warns that a row re-entered by hand or imported
    from a file may come back twice, since a different date or payee slips past the duplicate tiers.
  - Accepted until reconciliation exists: an amount the bank later corrects on a Written row is not
    carried into the ledger.

## Reviewing what a sync brought

- **Held-review rule.** A held row is a question only its owner can answer. `/bank-review`
  (`BankReviewController` over `App\BankSync\HeldReview`) lists each held row **beside the ledger row
  it resembles** and takes three answers.
  - **The same one** gives that ledger row the bank's `external_id` and nothing else: it keeps its own
    source, payee and category, and from then on the id beats the fingerprint, so no later sync or other
    feed holds it again. It is a query update, since nothing the fingerprint reads moves. Refused for a
    row in another ledger, a different amount, or a row already carrying another bank id.
  - **A different one** writes the row exactly as promotion would (`LedgerWriter`, `source = Sync`, the
    same category tiers). **Dismiss** is `RemoteTransactionState::Dismissed`. Each refuses a row that is
    not Held, so a double post is inert.
  - The resembled row is **recorded when held** (`remote_transactions.matched_transaction_id`, from
    `DuplicateDetector::existingId()` for the exact tier and the near tier's `matched_id`). A row held
    before the column existed, or whose match was deleted, has its near match worked out again by the
    same window, and offers two answers when there is none, which is also what a repeat *within one
    batch* looks like.
  - **With nothing to pair, the page still points at what it resembles** (`HeldReview::lookalikes()`):
    the same-amount row in the window, the fingerprint's twin first, linked to its ledger row with
    the highlight. Usually that is the repeat's twin, written in the same sync with its own bank id,
    which The same one refuses. Hiding it left the reader choosing between A different one and
    Dismiss blind. It is a pointer, never an answer, so nothing is claimed and no third button appears.
  - Only rows on a feed into an **active ledger** are listed; otherwise the page says how many wait on a
    link. A per-ledger **Add all** / **Dismiss all** exists because a first sync over imported history
    holds dozens. The card's count, the ledger header's "N to review" and the `bank-held-review` nudge
    are the ways in.
  - **A Dismiss can be taken back.** A collapsed **Dismissed** list per ledger, with Restore / Restore
    all, returns rows to Held (`HeldReview::restore()`). Without it a stray click left the ledger's
    balance off the bank's with nothing saying why, since no sync re-offers a decided row. Restore goes
    to Held, not the ledger: the row resembles something, and one path writes every row. It is the one
    way a decided row reopens besides the reset rule, and only by its owner's hand.
  - **A wrong The same one can be taken back.** A collapsed **Paired** list per ledger, and **Unpair**
    (`HeldReview::unpair()`) clears the ledger row's `external_id` and returns the bank row to Held beside
    its `matched_transaction_id`. Nothing else moved when it was paired, so that is the whole undo. A
    pairing is identified, not recorded: a Written bank row whose ledger row's `source` is not `Sync`,
    which only `same()` produces. **A different one** has no undo here; deleting a ledger row is the
    ledger's business.
- **Uncategorized-queue rule.** Rows a sync wrote with no category, most of them on SimpleFIN, which
  sends none. One definition, `Transaction::scopeNeedsCategory()` (synced, no category, not a transfer
  leg, not split), behind one filter, `LedgerFilter`'s `review` field, shared by the phone's
  `?review=1` and the ledger page. The ledger header counts the queue and links into it, and bulk edit's
  "everything matching this filter" categorizes it in one go.
- **Suggestion-review rule.** A suggestion is offered and never applied (the promotion rule), as **one
  banner above the ledger and a review behind it**, not on the row. **Not:** a "Use *Groceries*" button
  under each row's picker, which made exactly the rows needing attention taller and spoke only for the
  fifty rows on screen.
  - `App\BankSync\SuggestionReview` reads the **whole ledger's** open suggestions and gathers them **by
    merchant** (`MerchantNormalizer::key()` plus the suggested category, so two stores of one chain are
    one line and one merchant offered two categories is two). `#suggestionsModal` draws a line per
    `SuggestionGroup` and posts one answer each to `POST /accounts/{account}/suggestions`. The form is a
    `data-modal-form` keyed by a hash token per group, so no payee travels as a field name, and a token
    naming no current group (answered in another tab) is ignored.
  - **Three answers.** **Use** files the group's rows in one UPDATE, re-scoped through `needsCategory()`
    so a row filed by hand since the draw keeps its category. **Not now** writes nothing. **Never** nulls
    the stored suggestion on those rows and records a `dismissed_suggestions` row for the **pair**
    (merchant key, category), never the merchant alone, because what was refused is one guess.
  - **A dismissal is honoured in three places and written in one.** `ImportCategoryResolver` withholds a
    dismissed pair for a sync *and* a CSV preview, inside its nothing-resolved branch, so it never
    overrules a name match or a user's rule. `SuggestionReview::groups()` filters again at read time,
    for suggestions stored before the dismissal or in another ledger. Settings → Import Memory lists
    them with Forget, the only undo. A descriptor the normalizer makes nothing of has no key, so its
    Never drops the offer without remembering it, and the modal says which will happen.
  - **Accepting never writes a rule by itself.** The line carries a tick, "From now on, file any payee
    containing X under Y", and only that writes a `category_rules` row (appended last, skipped when a
    rule already says the same pattern). The rule tier is what *resolves*, so a future row is filed as
    it syncs, and once a rule holds the merchant its rows never reach the review again. The tick **starts
    on only when the user's own history made the suggestion** (`SuggestionGroup::alwaysByDefault()`);
    a bundled-table match is a guess confirmed for the first time.
  - **The ticked rule files the rows already waiting too**, and the line says how many
    (`SuggestionGroup::$waitingIds`): uncategorized rows of this ledger its pattern matches, less any row
    another line or an existing rule speaks for. **Why:** a bank gives one merchant's charges different
    categories from month to month, so a line held one of three SparkFun charges, and saving it with the
    rule ticked left the other two uncategorized. A row already filed is never touched.
  - **The pattern must be in every row of the group.** Every row's `RulePattern::candidates()` are
    pooled and checked against all rows, and the longest survivor wins (`SHELL OIL` for `SHELL OIL 5721`
    and `SHELL OIL 1180`); with no survivor the tick is not offered. The same string names the line.
  - **Why it was suggested is stored, not re-derived**: `remote_transactions.suggested_via` is the tier
    that answered at sync time.
  - **A line can file its group somewhere else.** **Change category…** beside Use posts a
    `category_id`, validated as one of the owner's own; a group spans pages, and the row picker reaches
    only the fifty on screen. The picker is **cloned from `#txnCategory`** in the browser
    (`resources/js/ledger-review.js`), not rendered. A change **records no dismissal** of the guess it
    replaced: the history tier proposes the new category next time on its own. The tick follows the
    choice and is **unticked the first time** the choice leaves the suggestion (one correction is not
    evidence), then left as the reader sets it.
  - **The manual run.** The ledger header's **N uncategorized · Review categories** reloads with
    `?categorize=1` (`LedgerSuggestionController::RUN`), and `SuggestionReview::groups($account, scan:
    true)` adds every other row `Transaction::scopeAwaitingCategory()` holds (`needsCategory()` without
    the source, so imported and hand-entered rows too), classified then by `ImportCategoryResolver`,
    newest 2,000 first.
    - **It runs only on that request**, never on a page load: building the classifier reads the whole
      categorized history (`TransactionClassifier::historyFor()`).
    - **Its answers are not stored**: `apply()` re-runs the scan (the form posts `scan`) and matches the
      same hash tokens, so nothing from a stale draw is written.
    - **A rule now matching an old row is offered, not applied** (`SuggestionReview::VIA_RULE`, "One of
      your payee rules matches it", no tick): a rule files *new* rows silently, but changing rows already
      filed is still a decision.
    - **It needs no bank sync**: it reads the ledger, so the controller's bank-sync gate covers only the
      stored half.
    - The dialog opens by itself (`data-auto-open`), drops the flag from the address bar so a refresh is
      a look rather than a re-run, says *Nothing to suggest* rather than not opening, and the save's
      redirect strips the flag. It is kept off the toolbar row, which is measured to the pixel (the
      toolbar collapse rule in `docs/frontend-rules.md`).
  - **The review checkpoint.** A confident tier (the bank's own category name, one of the user's rules)
    files a row silently, and nothing showed anyone what it decided. The tier is stored
    (`remote_transactions.resolved_via`, written by `BankSyncer` and `HeldReview`'s *a different one*),
    and the review has a **Filed automatically** section: synced rows a tier filed after
    `accounts.categories_reviewed_at` (`SuggestionReview::autoFiled()`, a query cheap enough for the
    banner to count on every load), grouped by merchant and category, left as they are unless **Change
    category…** moves them.
    - **The checkpoint is per ledger and moves on any save** of the review, to the moment the dialog was
      **drawn** (`reviewed_through`, a hidden field), never past now and never backwards, so a row filed
      while the dialog is open waits for the next review. **Not:** a per-row approve flag, a state every
      writer would have to maintain.
    - **A change moves only rows still under the line's category**, so a row moved by hand since the draw
      stays where it was put.
    - **CSV rows are not in it**: the import preview already showed each one. Rows synced before
      `resolved_via` existed are null and in no review: nobody knows which tier filed them.
    - **Away from the ledger the queue is aged, not counted**: the `ledger-review-overdue` nudge
      (`LedgerReviewOverdueRule`, Monthly) speaks only for synced rows uncategorized or unseen for more
      than `bank_sync.review_after_days` (30), measured from when the row **entered the ledger**. A nudge
      on any waiting row would be a daily alert about a queue the reader may be working through, and a
      posted date would make a 90-day first sync overdue on arrival.
  - **The remember-proposals half** ("Remember these?"). A category set on the ledger writes the row and
    nothing else, so a payee filed by hand every month was asked about every month. The manual run adds
    `SuggestionReview::proposals()`: a merchant this ledger has filed under **one** category at least
    three times across at least two calendar months, that no rule already matches, and whose descriptors
    share one pattern (the shared-pattern guarantee, waiting rows included, since **Remember** files
    those too).
    - It is **found only on the run**, since it walks the ledger's history through the normalizer.
    - Each line **starts on Not now**: accepting never writes a rule by itself.
    - A merchant with a **suggestion line** in the same review is left to that line, whose tick asks the
      same question.
    - **Never refuses the rule, not the category**: `dismissed_suggestions.kind` is `rule` rather than
      `suggestion`, and `pairsFor()` reads one kind at a time, so the resolver still suggests the
      category. Import Memory lists both kinds with a *Refused* column. The unique key gained the kind,
      created before the old one was dropped, since on MySQL the old one may back the `user_id` foreign
      key.

## Running a sync

- **Owner-in-the-worker rule.** Sync runs in a queue worker with nobody signed in. Every write
  `forceFill`s the connection's `user_id`, and nothing in the path calls `CurrentUser`. **Never**
  `Auth::setUser()` in a job: auth state outlives the job in a long-running `queue:work`, and the next
  job would run as that user. `LedgerWriter` takes its owner from the account for this reason.
- **Failure is the connection's state, not the job's.** A dead credential, a rate limit and the
  row-quota ceiling are recorded on the connection (`status`, `last_error`) and the job ends cleanly;
  only `ProviderUnavailable` is rethrown for the job's backoff, so `AlertOnFailedJob` hears only about a
  provider down through every retry.
  - The quota is caught at **both** steps that can refuse it, staging and promotion; caught at
    promotion alone, a full staging table failed the job on every scheduled run.
  - **One sync per connection at a time.** `ShouldBeUnique` spaces only the queue, and Sync now and
    `--now` run inline beside it, so `BankSyncer::sync()` and `promoteStaged()` take `BankSyncer::lock()`
    (a cache lock, freed in `finally`) and a second caller is skipped with "a sync is already running".
  - **The job states its own timeout** (75 s), and the SimpleFIN client's is 20 s with 10 s to connect:
    a first sync is three requests in a row and the worker default is 60 s. 75 stays under the database
    queue's 90 s `retry_after`, past which a second worker would start the same job. Sync jobs share the
    `queue` worker with mail; a worker of their own is on ROADMAP.
  - An exception that is none of the provider's own (a malformed field, a database error) is recorded by
    `SyncBankConnection::failed()` as a fixed sentence (`BankSyncer::UNEXPECTED_FAILURE`, never the
    exception's message), unless it is a `ProviderUnavailable` that wrote its own. Otherwise the card
    reads Active over a stopped feed.
  - A **200 whose body is not JSON** is `ProviderUnavailable`. Cast to an empty array it would be a
    successful sync of nothing, clearing the last error and marking pending rows vanished.
  - **"Due" has thirty minutes of grace** (`finuoso:bank-sync`'s `GRACE_MINUTES`): the schedule ticks
    at exactly the provider's interval and `last_synced_at` is stamped seconds after the tick, so an
    exact comparison skipped every connection on alternate ticks. Sync now's wait still reads the full
    interval.
- **Skip guards.** Nothing syncs while `finuoso.bank_sync.enabled` is off, the connection's **provider
  is no longer served** (its switch off, or its application credentials gone; `served()`, not
  `offered()`, so a pivot drains rather than halts), the connection is not Active, a draining connection
  has nothing left linked, the user is suspended, or **Accounts are off**, since the accounts-off rule
  promises hiding the ledger touches no row and a feed writing into a hidden ledger would break that.
  The provider guard changes nothing on the connection, so switching the provider back resumes it. A
  feed into a closed (inactive) account stays in staging.
- **Per-account warning rule.** SimpleFIN's v2 `errlist` names the bank login (`conn_id`) or the
  account each error is about, so the adapter puts the message on those accounts
  (`ProviderAccount::$warning`), the engine stores it on `remote_accounts.last_warning` (replaced by
  every report, so a clean one clears it) and the feed's Status cell prints it. **Not:** one joined line
  on the connection, which said "Second Bank needs you to sign in again" over six feeds without saying
  which had stopped. The connection's `last_error` still carries every message, which is what opens the
  card. A `con.auth` error is worded with where to fix it: **at the Bridge**, not Reconnect, since the
  Bridge's own access to us is still good.
  - The same cell says when a feed reports **another currency** than `Number::defaultCurrency()`
    (`ConnectionsPanel::currencyNote()`), and the link flash repeats it. Nothing converts: a EUR account
    reads as dollars everywhere. It is said rather than refused, because a ledger kept in one foreign
    currency is still a faithful record of itself.
- **Attention-mail rule.** The nudge reaches only someone who signs in, and a ledger gone quiet is
  exactly why somebody stops. So a stopped feed is also an **email** (`App\BankSync\AttentionNotifier` →
  `BankConnectionAttentionMail`, queued), **once per run of trouble**: at once when the connection moves
  to NeedsAttention (a refused credential, the row ceiling), and after
  `bank_sync.attention_mail_after_days` (3) of continuous failure while still Active (a lapsed
  subscription, a provider down, one bank wanting a sign-in), since most of those clear on their own.
  - `bank_connections.failing_since` is when the run began (`last_error_at` moves on every failure) and
    `attention_mailed_at` makes it once; a clean sync clears both.
  - It hangs off **`BankConnection`'s saved hook**, not each writer, so a writer added later cannot
    leave an owner unwarned. Its own two columns are written by query update and **read from the row,
    not the instance**, because a model loaded earlier still carries their old values.
  - The opt-out is `user_settings.bank_emails`, a column beside `release_emails`, and the mail's
    unsubscribe link turns it off (the unsubscribe rule in `docs/architecture.md`); a suspended user or
    one with Accounts off is not mailed. The mail names the connection and the reason and nothing else,
    and **defuses Markdown in the reason**, which is provider-written text in a markdown mailable.
- **Billing rule.** A lapsed Bridge subscription (SimpleFIN's 402) is `ProviderPaymentRequired`, a
  *kind of* `ProviderAuthFailed` so a handler that does not know it still stops, but it is **not** a dead
  credential: the connection stays Active with `last_error` set, and **Sync now** (or the schedule) is
  the retry once the bill is paid. Reconnect would ask for a new setup token the owner cannot make.
  Second half: **a step after the claim never reports the connect as refused.** A setup token works once
  and `connect()` has already saved the connection, so `discover()` failing in
  `BankConnectionController` or `finuoso:bank-connect` is recorded on the connection
  (`BankConnector::noteFailure()`: NeedsAttention for a refused credential or the row quota, `last_error`
  alone otherwise) and the modal closes with a message. A validation error there made the modal look
  blocked while the connection existed.
