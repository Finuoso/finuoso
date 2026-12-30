# MCP server rules

How an assistant the user connects (Claude, ChatGPT, a coding agent, a local model) reads Finuoso
over the Model Context Protocol. Off until `FINUOSO_MCP_ENABLED=true`, independently of the client
API's switch, and new in 0.4.0. The position (why engines rather than rows, why beside the
assistants' own bank links) is ROADMAP's; this file is what the code does and why.

Code: `routes/ai.php` (loaded by laravel/mcp's provider), `app/Mcp/` (the server, its tools and
prompts, and `Figures/`, the planning tools' restaters), `app/Http/Controllers/Mcp/`,
`EnsureMcpEnabled`, `EnsureTokenAudience`, `App\Enums\ClientAudience` and its
`oauth_clients.audience` column, `App\Support\GlanceSnapshot`, `TransactionLookup`, `NextSteps`, the
`mcp` middleware group in `bootstrap/app.php`, the `mcp` block of `config/finuoso.php` and
`config/mcp.php`. Tests: `McpTest` (the door), `McpToolsTest`, `McpPromptsTest`, the MCP case in
`ApiGateTest`, the loopback case in `CspAllowancesTest`, `OAuthTokenLimitTest`. It is a second client
of the API's Passport, so read `docs/api-rules.md` first; every rule there not contradicted here
applies.

## The door

- **laravel/mcp for the transport, not for OAuth.** `Mcp::web('/mcp', FinuosoServer::class)` serves
  JSON-RPC over HTTP, and the package's tool, schema and testing layers are used as they come.
  **Not:** `Mcp::oauthRoutes()`, which advertises one scope, `mcp:use`, in both discovery documents
  and would make every assistant's token one undivided grant. So `OAuthMetadataController` serves the
  protected-resource (RFC 9728) and authorization-server (RFC 8414) documents itself, offering
  `finuoso.mcp.scopes` in the `api.scopes` vocabulary, and `AppServiceProvider` points the package's
  `WWW-Authenticate` header at the former. The package still adds `mcp:use` to Passport's scopes at
  boot; nothing asks for it or checks it. It needs no Passport version of its own, so the `^13.7` pin
  stands.

- **Audience rule.** The MCP spec requires a server to accept only tokens issued *for it* (RFC 8707).
  Passport puts the client id in a token's `aud`, and both kinds of client are public
  authorization-code clients with PKCE, so nothing on a token said which door it was for: a
  self-registered client could ask for the phone's scopes and walk into `/api/v1`, making dynamic
  registration an open API. `oauth_clients.audience` (`App\Enums\ClientAudience`) records it on the
  client: `finuoso:api-client` rows default to `api`, `ClientRegistrationController` stamps `mcp`, and
  `EnsureTokenAudience` sits right after `auth:api` in **both** groups. The wrong door answers 401
  `invalid_token`, not 403, since no scope would fix it. The `resource` parameter clients send is
  accepted and ignored: the client row already answers it.

- **Registration is anonymous, so it is narrowed three ways.** `POST /oauth/register` (RFC 7591) is
  laravel/mcp's controller subclassed, its validation kept whole and its `grantMcpScope()` hook (a
  no-op on this schema) turned into the audience stamp.
  1. **Redirects must match `config/mcp.php`'s list**: the hosted assistants' origins plus loopback,
     extended with `FINUOSO_MCP_REDIRECT_DOMAINS`. **Not:** the package's default `*`, where an
     anonymous client named "Claude" with a redirect anywhere is the phishing case.
  2. **Registration is bounded** (next rule).
  3. **The client gets no secret and no tokens.** Consent, shown on every sign-in, names the client
     and its scopes, and is the step between a registration and an account.

  A registration is made per *sign-in attempt*, not per assistant (Claude Code registers again each
  time), so an abandoned attempt leaves a client nothing can reach. `finuoso:prune-assistant-clients`
  runs hourly and deletes `mcp` clients over an hour old holding no live token and no pending code,
  judged by the *Connected apps* card's own test (`ConnectedApps::pruneAbandonedAssistants()`), so
  nothing the card lists is touched.

- **Registration is bounded by the rows it leaves, not by one address's rate.** A hosted assistant
  registers server-side for every one of its users from its vendor's published egress range
  (Anthropic's is `160.79.104.0/21`), so a few addresses carry every user's sign-in; at 10 an hour per
  address the eleventh person through one vendor address was refused. Nothing in the request but the
  address is the caller's to vouch for, so a per-address limit tight enough to stop a script refuses
  a vendor. Three things together:
  - **`mcp-register` stays per address, sized for a vendor**: `FINUOSO_MCP_REGISTRATIONS`, default
    120 an hour.
  - **A ceiling on unclaimed clients** (`FINUOSO_MCP_UNCLAIMED_CLIENTS`, default 500, 0 for none),
    counted by `ConnectedApps::unclaimedAssistantCount()`, the prune's own query, so the two cannot
    disagree about which rows are a stranger's. That bounds the real harm, a script filling
    `oauth_clients`, where it is (the row-quota rule's reasoning: a rate bounds nothing over a day),
    and a finished sign-in frees its place by holding a token. The refusal is **503** with
    `Retry-After` and `temporarily_unavailable`, not 429: it says nothing about this caller's rate, and
    an edge jail counting 429s per address would hold it against a vendor. It writes one `auth.log`
    warning an hour at most, with no address.
  - **The hourly prune at an hour's grace** keeps one address from filling the ceiling alone: it
    holds at most two hours' worth (a code lives ten minutes, so an unclaimed client an hour old is
    dead). At a day's grace, 120 an hour would reach 500 in about four hours.

  **Not:** keying by redirect origin, which says nothing about risk (every listed origin already
  receives codes only where it should) and would put all of claude.ai on one counter a script could
  spend. **Not yet:** Client ID Metadata Documents, which would remove per-user registration for a
  vendor using them; Claude and ChatGPT both fall back to registration, so they are a later addition
  (ROADMAP), and bring URL fetching (the SSRF discipline of `docs/bank-sync-rules.md`), a client
  repository in front of Passport's, and a new key for the token limiter, since one `client_id` would
  then be a whole vendor's users.

- **`/oauth/token` is limited per client per address**, for the same egress reason: the
  token-endpoint rule in `docs/api-rules.md`. A self-registered client is one connection, so the
  per-client bucket is in effect per connection here.

- **Loopback redirects are admitted to the consent page's `form-action`.** A coding agent on the
  user's machine receives its code at `http://localhost:PORT/callback` (RFC 8252 §7.3), which
  `CspAllowances::allowFormRedirects()` refused with every `http:` URI. `loopbackOriginOf()` admits
  `localhost`, `127.0.0.1` and `[::1]` with their port and nothing else; a look-alike host
  (`localhost.evil.example`) or a URI carrying credentials is still refused.

- **The gate.** `EnsureMcpEnabled` is first in the `mcp` group and wraps the metadata and
  registration routes, so with the switch off every route here 404s before a token is read.
  Passport's own `/oauth` is decided at boot (the API's gate rule) and registered when **either**
  switch is on, so an install can run an assistant without the phone app; `ApiGateTest` proves it by
  rebuilding the app.

- **The `mcp` group restates the `api` group's protections**, for the reason the API restates the
  web group's: the gate, `auth:api`, the audience check, suspension, the strike recorder and the per-token
  limiter, with no bindings because tools take arguments. Suspension revokes every token, the
  assistant's included, and an assistant appears on and leaves *Connected apps and devices* exactly
  as a phone does.

- **`/mcp` always answers in JSON.** `shouldRenderJsonWhen` names the path beside `api/*`, or a client
  sending `Accept: */*` is redirected to `/login` where the spec wants a 401 whose
  `WWW-Authenticate` names the metadata document.

- **Automated-client policy.** An assistant rate-limited persistently is **disconnected, and its
  owner is never suspended for it**. `RecordThrottleStrikes` asks the bearer's client audience
  (`ClientAudience::ofBearer()`), and an MCP connection's 429s go to
  `ThrottleStrikes::recordAssistant()`: the same arithmetic (10 struck minutes of 15,
  `finuoso.limits.abuse`), counted against the **connection** (that client and that owner), so the
  account's count never sees them. A trip revokes that client's tokens and unspent codes
  (`ConnectedApps::revokeClient()`), and reconnecting needs a person to approve consent, which no retry
  loop can do. It deliberately does not:
  - **Suspend the owner.** A tool caller retrying is the expected failure of software, not evidence
    that the person is a script.
  - **Record or log an address.** The requests come from the vendor's shared egress, and an
    `Account auto-suspended` line per address would have the `finuoso-abuse` jail ban every user of
    that assistant at once. Its line, `Assistant disconnected after persistent rate limiting`, names
    the user and client and no IP.
  - **Mail the operator.** A runaway agent is the owner's problem and costs nobody else anything once
    cut off.

  It is keyed by client rather than token because a refresh issues a new token and would restart the
  count hourly. Administrators get the same treatment, since a disconnect closes no door of theirs.
  The phone keeps the person's rule. `FINUOSO_ABUSE_SUSPEND=false` turns off both.
  `ThrottleStrikesTest` drives each case through the real per-token limiter.

## The tools

- **Read-only by policy.** Payees and memos are stranger-authored text, so every write tool is a
  prompt-injection amplifier. If writes ever land, the first are a transaction's category and a
  nudge's snooze under a `write:*` scope, and anything that applies a plan answers with a link to
  Finuoso's own `preview()` so the person confirms in Finuoso, not in the chat. **No tool will ever
  move money**: both vendors' directories refuse it, and the app has no transfer rail.

- **Tools rule: a tool is listed and callable only under its scope, one area per scope.** Every tool
  is a `App\Mcp\Tools\ReadTool`, which writes the gate once: listed only while the token holds its
  `SCOPE` and, for an optional tool, while the user has its `MODULE` on (a tool that is off does not
  exist, the `module:` 404's reasoning). laravel/mcp resolves a call against the list, so a hidden
  tool answers "not found", and `handle()` checks again so the rule does not rest on the package.
  Services are resolved inside `answer()`, never a constructor, because the package builds every tool
  on each `tools/list`.

  | Scope | Tools |
  |---|---|
  | `read:dashboard` | `financial_snapshot` |
  | `read:ledger` | `find_transactions` |
  | `read:guidance` | `next_steps` (`App\Support\NextSteps`, shared with `/api/v1/guidance`), `follow_ups` |
  | `read:budget` | `budget_summary`, `where_to_focus`, `month_in_review`, `year_end_forecast`, `plan_accuracy`, `seasonality`, `next_year_plan`, `category_detail` |
  | `read:goals` | `savings_goals` |
  | `read:debts` | `debt_overview`, `debt_payoff_at`, `payment_capacity`, `analyze_offer` |
  | `read:retirement` | `retirement_outlook`, `retirement_outlook_at` |
  | `read:insurance` | `life_insurance_need` (module `life-insurance`), `health_plan_costs` (module `health-insurance`) |
  | `read:giving` | `giving_plan` (module `giving`) |
  | any of the three areas its keys cover | `explain_figure` |

  - Each tool carries a title and explicit `readOnlyHint`, `destructiveHint`, `idempotentHint` and
    `openWorldHint: false`, as both vendors' directories ask, fixed on `ReadTool` rather than as
    attributes, which the package reads off the concrete class only. Its description says literally
    what it returns and **never addresses the model**.
  - No tool takes a `report` or `method` argument (both vendors refuse a catch-all). Every record is
    asked for **by name**, an unknown one answering with the names that would match
    (`App\Support\UnknownName`).
  - A year is **validated, never clamped**: `YearParam::clamp()` would answer a typo about this year,
    and `resolve()` would move the year the user's own pages open on.
  - `McpToolsTest`'s first test walks every `ReadTool` and holds it to its scope, its consent words,
    the four annotations, an output schema and a description that never addresses the model.
  - `FinuosoServer::$defaultPaginationLength` is 50 so every tool arrives on one `tools/list` page:
    the package pages at 15, and a client that does not follow `nextCursor` never sees the rest.

- **Tools hand over restated value objects, shared with the phone where one exists.**
  `financial_snapshot` is `/api/v1/glance`'s field list, moved into `App\Support\GlanceSnapshot` so the
  two cannot disagree (`McpTest` asserts they are identical, and its docblock says why it restates the
  widgets rather than passing them through). It answers as `structuredContent` under an
  `outputSchema`, with the JSON text block the spec asks for beside it.

- **The transaction lookup is the one tool that hands over rows, and it is bounded.**
  `find_transactions` answers "what was that $84 charge", which no aggregate can, and
  `App\Support\TransactionLookup` bounds it:
  - at most 50 rows (20 by default), newest first, with `matching` beside `returned` so the model sees
    it was handed a slice, and **no offset**, because a question needing every row belongs to an
    aggregate;
  - the date range and payee-or-memo text go through `LedgerFilter`, the seed the ledger page, the
    export, bulk edit and the phone share, over `Account::visible()` only, and the tool is hidden
    while Accounts is off;
  - accounts and categories are asked for **by name** and rows carry names, since the model holds no
    ids; a name matching nothing is an error listing the names that would, not an empty page that
    reads as "no such spending";
  - the amount range is compared on the column, never `abs(amount)`: PDO binds a float as text, and
    SQLite compares an expression with no column affinity against text as text, so `abs()` matched
    nothing;
  - payee and memo are text strangers wrote, so the output schema says where they come from, and no
    aggregate tool repeats them.

- **A budget report is its own CSV export.** The eight budget tools read `BudgetReportCsvService`, the
  Export modal's half of each report, back as `{title, sections}` (`App\Mcp\Figures\ReportSections`).
  The export already restates every report from the page's own service calls with `Money::plain()`
  and blank for untracked, so a second field list per report would be eight more chances to disagree
  with the file the user downloads. `McpToolsTest` compares each tool to its export cell for cell. The
  one exception is Category Detail's **Top payees**, dropped by heading, since only
  `find_transactions` hands over a payee. The summary report reads in full-year amounts whatever the
  user's `report.amount_display`, and its title row says so.

- **A what-if is computed on unsaved copies and is one engine call.** `debt_payoff_at` clones the
  settings row and moves `monthly_pool` (`extra_payment` is retired), and the engine raises a figure
  under the minimums to them exactly as on the Overview. `retirement_outlook_at` clones the plan and
  its accounts and spreads a contribution with `RetirementStrategyApplier::spreadContribution()`, the
  Overview commit's own split. Neither saves; `McpToolsTest` compares the tables before and after.
  **Not:** `PaymentAxis` or `RetirementAxis`, which are the chart, a sweep of up to 64 simulations
  whose every point a what-if at one amount already answers. Both Monte Carlo runners stay off this
  server.

- **What pays for an amount is `PaymentCapacityService`'s answer, never a new sum.**
  `payment_capacity` restates its tiers (the payment-capacity rule in `docs/debt-rules.md`), each
  missing one with its reason, and places one amount in a tier with `tierAt()` over the months that
  course takes to clear. `debt_payoff_at` carries the same `funding` block. A blind capacity answers
  `funding: null`, never a tier (why `PaymentAffordability::blind()` exists). Only the two income
  tiers are `paid_from_income`; a savings tier is described, never called affordable.

- **`analyze_offer` names the least an offer takes** (`offer_minimum_payment`, `at_offer_minimum`)
  when today's payment is not enough, and `take_offer.at_current_payment` is then null, since there
  is no such course to cost.
- **`best_funded_move` carries two savings and says which is the offer's.** `saved_vs_same_payment`
  is; `saved_vs_today` also counts the effect of paying more, and its description says so, since an
  assistant handed only that figure quotes it as what the offer saves (the best-move rule in
  `docs/debt-rules.md`).
- **`analyze_offer` runs the analyzer page's whole sweep and returns none of it.** The best funded
  move is read off the sampled curve, so a cheaper sweep would be a second engine; the curve, series
  and bands are dropped from the answer. The call costs a page load, so it is held to the page's
  ceiling, `expensive_page_per_minute` per user, in the tool itself (`OfferFigures::throttle()`): the
  token's limiter allows `api.requests_per_minute`, and a refusal is a tool error rather than a 429
  the strike recorder would count. Debts are named, not ticked; validation is
  `TransferAnalyzerController::validated()`'s less the `payment` slider, `credit_limit` included, and a
  lump sum that clears the balances, or a limit the fee alone fills, is refused as the page refuses
  it. What the limit kept off the card is `left_behind`, the page's "stays behind" sentence as data.
  `McpToolsTest` compares its verdict and cells with
  `OfferAnalyzer::analyze()` run as the controller runs it.

- **The cross-feature question has no tool of its own, on purpose.** "Pay $300/mo more on debt: what
  happens to retirement?" is `debt_payoff_at` (with its `funding`) beside `retirement_outlook_at`. A
  tool combining them would have to decide where the $300 comes from, new arithmetic no page has made
  and none could check. The assistant composes the two calls and says which source it assumed.

- **`explain_figure` names its records**, and is the one tool listed under more than one scope
  (`ReadTool::scopes()`): retirement keys need `read:retirement`, `debt.payoff-order` needs
  `read:debts` and the two insurance keys `read:insurance`, checked again per key, a refusal naming the
  keys this connection may ask for (`ToolRefusal`). Three explainers take a record by id; the tool
  looks the named account, scenario, comparison or plan up among the user's own and hands the
  explainer that id, so its `rules()` and default are untouched. A key whose module is off is refused
  rather than answered null. `retirement.simulation` runs the Monte Carlo and is never offered.

## The prompts rule

Prompts are **guided sessions the user starts, and add no figure.** `monthly_review`,
`plan_next_year` and `debt_check_in` (`app/Mcp/Prompts/`, on `GuidedPrompt`) each walk tools this
server already has, in the order Finuoso's own pages answer that question: Month in Review then Where
to Focus, as the review walk-through reads a month; the Planner's reports from the year before the one
planned; the debt Overview's course, then what the budget leaves, then an amount.

- A prompt is the **one text here that addresses the model**, which the tools rule forbids everywhere
  else. It may because the user chose it: it is their request in Finuoso's words, carrying nothing a
  stranger wrote. Every one closes with the same paragraph: figures only from the tools, a missing one
  said rather than estimated, no products recommended.
- **A prompt names only tools its connection can call.** It is listed only while the token holds every
  scope in its `SCOPES`, and a step over a further area (the monthly review's `next_steps` and
  `savings_goals`) is written in only while that scope is held too. `McpPromptsTest` reads every tool
  name out of each prompt under several grants and checks it against the same token's `tools/list`.
  The package's `prompts/get` resolves through the same `shouldRegister()` filter, so an unlisted
  prompt answers "not found".
- Arguments arrive as strings and are validated as the tools validate them, never clamped.
- `plan_next_year` writes nothing and says so: it ends at the planning wizard's address, because a
  budget is made in Finuoso, not in a chat.

## Connecting, and what is still open

- **Connecting is one card on the Security tab**, shown while the switch is on: the address, the
  Claude Code command, and the help topic `connect-an-assistant`. It names no screen of any
  assistant's (the third-party rule in `docs/help-rules.md`). *Connected apps and devices* shows while
  either switch is on, so an install running only an assistant still has its revoke list. A connection
  made before a scope existed never holds it, so a new area reaches an existing assistant only after
  a reconnect; the help topic says so.

- **Before and around 0.4.0** (ROADMAP has what comes after):
  - The edge jails must tolerate the hosted assistants' egress ranges; the app's own rule writes no
    ban line for them, and the jails' configuration is each operator's. A 429 on `/oauth/token` or
    `/oauth/register` is now one caller's, and registration's ceiling answers 503, so a jail still
    counting 429s on `/oauth/` per address is counting a vendor.
  - **A live claude.ai connection passed end to end on 2026-12-13**, through a Cloudflare quick
    tunnel to the dev stack. claude.ai registered itself, the consent screen listed every area, and
    the code exchange worked; tool calls answered. With access tokens cut to 5 minutes it refreshed
    three times without a new sign-in. A giving tool called with giving off answered 400 "not found"
    (the tools rule). *Disconnect* turned its refresh into a 400 and `/mcp` into 401s; Deny made no
    connection; reconnecting asked for consent again and worked. Its one oddity: one approval whose
    code claude.ai never exchanged before it registered afresh, which nobody saw and which expires
    unused. Claude Code had already proven the same life, and every route 404ing with the switch off.
    Copy an authorization URL whole: a terminal-wrapped copy breaks `redirect_uri` and Passport
    answers `invalid_client`.
  - **Re-running it.** A quick tunnel (`cloudflared tunnel --url http://nginx:80` on the dev
    network) gives an HTTPS address, but the metadata names it as `https` only when `TRUSTED_PROXIES`
    reaches the container as a real variable: `bootstrap/app.php` reads it before `.env` loads, and
    the dev compose file, unlike `compose.yaml`, has no `env_file`. `FINUOSO_API_ACCESS_MINUTES=5`
    makes a refresh visible within the session. Dev mail is live, and the dev SQLite has no busy
    timeout, so parallel tool calls can answer 500 there (ROADMAP, "Developer stack").
  - Tier C's Apps UI waits until after 0.4.0 (ROADMAP).
  - `docs/upgrade-notes.md`'s `## 0.4.0` section was written ahead of the release, on 2026-12-12.
    `ReleaseObligationsTest` holds the release commit to it: once `about.version` reaches 0.4.0 it
    fails unless `.env.selfhost.example` carries `FINUOSO_MCP_ENABLED` and that section mentions it.
