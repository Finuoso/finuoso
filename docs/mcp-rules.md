# MCP server rules

How an assistant the user connects — Claude, ChatGPT, a coding agent, a local model — reads
Finuoso over the Model Context Protocol. Built 2026-11-28 as the spike ROADMAP's "LLM access"
section orders first, the authorization path end to end and one tool, and given its planning
tools on 2026-12-01. Everything is off until
`FINUOSO_MCP_ENABLED=true`, independently of the client API's switch. The position (why
engines rather than rows, why beside the assistants' own bank links) is ROADMAP's; this file is
what the code does and why.

Code: `routes/ai.php` (loaded by laravel/mcp's provider), `app/Mcp/` (the server and its tools),
`app/Http/Controllers/Mcp/`, `App\Http\Middleware\EnsureMcpEnabled`,
`App\Http\Middleware\EnsureTokenAudience`, `App\Enums\ClientAudience` and its
`oauth_clients.audience` column, `App\Support\GlanceSnapshot`, `App\Support\TransactionLookup`, `App\Support\NextSteps`,
`app/Mcp/Figures/` (the planning tools' restaters), the `mcp` middleware group in
`bootstrap/app.php`, the `mcp` block of `config/finuoso.php` and `config/mcp.php`. Tests:
`McpTest` (the door), `McpToolsTest` (the planning tools), the MCP case in `ApiGateTest`, the
loopback case in `CspAllowancesTest`, `OAuthTokenLimitTest` (the token endpoint's limiter). It is a second
client of the API's Passport, so read `docs/api-rules.md` first; every rule there that is not
contradicted here applies.

- **laravel/mcp for the transport, not for OAuth.** `Mcp::web('/mcp', FinuosoServer::class)`
  serves JSON-RPC over HTTP, and the package's tool, schema and testing layers are used as they
  come. Its `Mcp::oauthRoutes()` is **not** called: it advertises one scope, `mcp:use`, in both
  discovery documents, which would make every assistant's token one undivided grant, where the
  scope rule needs each tool to name a read scope the user saw on the consent screen. So
  `OAuthMetadataController` serves the protected-resource (RFC 9728) and authorization-server
  (RFC 8414) documents itself, offering `finuoso.mcp.scopes` in the `api.scopes` vocabulary, and
  `AppServiceProvider` points the package's `WWW-Authenticate` header at the former. The package
  still adds `mcp:use` to Passport's scopes at boot. Nothing asks for it or checks it. The
  package needs no Passport version of its own, so the `^13.7` pin stands.

- **Audience rule.** The MCP spec requires a server to accept only tokens issued *for it*
  (RFC 8707). Passport puts the client id in a token's `aud`, not the resource, and both kinds of
  client are public authorization-code clients with PKCE, so nothing on a token said which door
  it was for. A self-registered client could ask for the phone's scopes and walk into `/api/v1`,
  which would make dynamic registration an open API. `oauth_clients.audience`
  (`App\Enums\ClientAudience`) records it on the client. `finuoso:api-client` rows default to
  `api`, `ClientRegistrationController` stamps `mcp`, and `EnsureTokenAudience` sits right after
  `auth:api` in **both** groups. The wrong door answers 401 `invalid_token`, not 403: no scope
  would fix it. The `resource` parameter clients send is accepted and ignored, since the client
  row already answers the question it asks.

- **Registration is anonymous, so it is narrowed three ways.** `POST /oauth/register` (RFC 7591)
  is laravel/mcp's controller subclassed. Its validation is kept whole, and its `grantMcpScope()`
  hook, a no-op on this schema, which has no client `scopes` column, becomes the audience stamp.
  First, redirects must match `config/mcp.php`'s list. The package's default is `*`, and an
  anonymous client named "Claude" with a redirect anywhere is the phishing case. The list
  defaults to the hosted assistants' origins plus loopback, and a self-hoster extends it with
  `FINUOSO_MCP_REDIRECT_DOMAINS`. Second, registration is bounded (next rule). Third, the
  client gets no secret and no tokens. Consent, shown on every sign-in, names the client and its
  scopes, and is the step between a registration and an account. A registration is made per
  *sign-in attempt*, not per assistant (Claude Code registers again each time it starts one), so
  an abandoned attempt leaves a client nothing can reach. `finuoso:prune-assistant-clients` runs
  hourly and deletes `mcp` clients over an hour old that hold no live token and no pending code,
  judging "live" by the same test as the *Connected apps* card
  (`ConnectedApps::pruneAbandonedAssistants()`), so nothing the card lists is touched.

- **Registration is bounded by the rows it leaves, not by one address's rate** (2026-12-05). A
  hosted assistant registers server-side, for every one of its users, from its vendor's published
  egress range (Anthropic's is `160.79.104.0/21`): a handful of addresses carry every user's
  sign-in at once. At the original 10 an hour per address, the eleventh person to connect through
  one vendor address in an hour was refused, and on any instance with more than a few users that
  is an assistant nobody can connect. Nothing in the request but the address is the caller's to
  vouch for, so a per-address limit tight enough to stop a script is tight enough to refuse a
  vendor. Three things together:
  - **`mcp-register` stays per address, sized for a vendor**: `FINUOSO_MCP_REGISTRATIONS`,
    default 120 an hour.
  - **A ceiling on unclaimed clients** (`FINUOSO_MCP_UNCLAIMED_CLIENTS`, default 500, 0 for none).
    `ClientRegistrationController` refuses while that many `mcp` clients hold no live token and
    no pending code, counted by `ConnectedApps::unclaimedAssistantCount()`, the prune's own
    query, so the two cannot disagree about which rows are a stranger's. That is the harm the
    limit was standing in for — a script filling `oauth_clients` — bounded where it is, and a
    sign-in that finishes frees its place by holding a token. It is the row-quota rule's
    reasoning (`docs/architecture.md`): a rate bounds nothing over a day. The refusal is **503**
    with `Retry-After` and `temporarily_unavailable`, not 429, since it says nothing about this
    caller's rate and an edge jail counting 429s per address would collect it against a vendor's.
    It writes one `auth.log` warning an hour at most, with no address.
  - **The hourly prune at an hour's grace** is what keeps one address from filling the ceiling on
    its own: at a day's grace and a daily run, 120 an hour would reach 500 in about four hours and
    shut everyone out until the next morning; at an hour it holds at most two hours' worth. A
    code lives ten minutes, so an unclaimed client an hour old is dead.
  Keying by the redirect origin was considered and refused: every listed origin already receives
  its codes only where it should, so the origin says nothing about risk, and a bucket per origin
  would put all of claude.ai on one counter a script could spend. Client ID Metadata Documents,
  which the spec and ChatGPT prefer, would remove the per-user registration for a vendor using
  them, and are not served. Both Claude and ChatGPT fall back to registration, so they are a
  later addition rather than a gap (ROADMAP), and three things come with them: fetching a URL the
  client names (the SSRF discipline of `docs/bank-sync-rules.md`), a client repository in front
  of Passport's, whose ids are UUID rows, and a new key for the token limiter below, since one
  `client_id` would then be a whole vendor's users.

- **`/oauth/token` is limited per client per address** (2026-12-05), for the same egress reason.
  Every sign-in's code exchange and every hourly refresh reach it with nobody signed in, and
  Passport's bare `throttle` keyed it by address alone, so one runaway connection refused every
  other user of that vendor. A self-registered client is one connection, so the `oauth-token`
  limiter's per-client bucket is in effect per connection here. The rule, and why it is keyed
  by client *and* address rather than client alone, is the token-endpoint rule in
  `docs/api-rules.md`.

- **Loopback redirects are admitted to the consent page's `form-action`.** A coding agent on the
  user's machine receives its code at `http://localhost:PORT/callback` (RFC 8252 §7.3), and
  `CspAllowances::allowFormRedirects()` refused every `http:` URI, so its Allow button would have
  thrown. `loopbackOriginOf()` admits `localhost`, `127.0.0.1` and `[::1]` with their port and
  nothing else. A look-alike host (`localhost.evil.example`) or a URI carrying credentials is still
  refused.

- **The gate.** `EnsureMcpEnabled` is first in the `mcp` group and wraps the metadata and
  registration routes, so with the switch off every route here 404s before a token is read.
  Passport's own `/oauth` is decided at boot (`AppServiceProvider::register()`, the API rules'
  reason) and is registered when **either** switch is on, so an install can run an assistant
  without the phone app. `ApiGateTest` proves that case by rebuilding the app.

- **The `mcp` group restates the `api` group's protections**, for the reason the API rules give
  for restating the web group's. It runs the gate, `auth:api`, the audience check, suspension,
  the strike recorder and the API's per-token limiter, and there are no bindings because tools
  take arguments. Suspension revokes every token, the assistant's included, and a revoked
  assistant appears on and disappears from *Connected apps and devices* exactly as a phone does.

- **`/mcp` always answers in JSON.** `bootstrap/app.php`'s `shouldRenderJsonWhen` names the path
  beside `api/*`. Without it a client sending `Accept: */*` was redirected to `/login`, where the
  spec wants a 401 whose `WWW-Authenticate` header names the metadata document.

- **Read-only by policy.** Payees and memos are stranger-authored text, so every write tool is a
  prompt-injection amplifier. If writes ever land, the first are a transaction's category and a
  nudge's snooze under a `write:*` scope; anything that applies a plan answers with a link to
  Finuoso's own `preview()` so the person confirms in Finuoso, not in the chat. **No tool will ever
  move money**: both vendors' directories refuse it, and the app has no transfer rail.

- **A tool is listed and callable only under its scope.** Each tool declares a `SCOPE` and a
  `shouldRegister()` that asks the token for it. laravel/mcp resolves a call against the list,
  so a hidden tool answers "not found" rather than its figures, and `handle()` checks again so
  the rule does not rest on the package. Each tool carries a title and explicit `readOnlyHint`,
  `destructiveHint`, `idempotentHint` and `openWorldHint: false`, as both vendors' directories
  ask. Its description says literally what it returns and never addresses the model.

- **Tools hand over restated value objects, shared with the phone where one exists.**
  `financial_snapshot` is `/api/v1/glance`'s field list, moved into `App\Support\GlanceSnapshot`
  so the two cannot disagree. `McpTest` asserts they are identical, and the same class's docblock
  says why it restates the widgets rather than passing them through. It answers as
  `structuredContent` under an `outputSchema`, with the JSON text block the spec asks for
  beside it.

- **The transaction lookup is the one tool that hands over rows, and it is bounded.**
  `find_transactions` (`read:ledger`) answers "what was that $84 charge", which no aggregate
  can, and `App\Support\TransactionLookup` bounds it three ways. It returns at most 50 rows
  (20 by default), newest first, with `matching` beside `returned` so the model can see it was
  handed a slice. It has no offset, because a question that needs every row belongs to an
  aggregate. The date range and the payee-or-memo text go through `LedgerFilter`, the seed the
  ledger page, the export, bulk edit and the phone's listing share. It reads only
  `Account::visible()`, and the tool is hidden as well while the user has Accounts off. Accounts
  and categories are asked for **by name** and rows carry names, since the model holds no ids. A
  name that matches nothing is an error listing the names that would match, rather than an empty
  page that reads as "no such spending". The amount range is compared on the column, never
  `abs(amount)`: PDO binds a float as text, and SQLite compares an expression with no column
  affinity against text as text, so `abs()` matched nothing. Payee and memo are text strangers
  wrote, so the output schema says where they come from, and no aggregate tool repeats them.

- **Automated-client policy.** An assistant rate-limited persistently is **disconnected, and
  its owner is never suspended for it**. `RecordThrottleStrikes` asks the bearer's client
  audience (`ClientAudience::ofBearer()`), and an MCP connection's 429s go to
  `ThrottleStrikes::recordAssistant()`. That method uses the same arithmetic (10 struck minutes
  of 15, `finuoso.limits.abuse`) but counts against the **connection**, meaning that client and
  that owner, so the account's count never sees them. A trip revokes that client's tokens and
  unspent codes (`ConnectedApps::revokeClient()`), and reconnecting needs a person to approve the
  consent screen, which no retry loop can do. Three things it deliberately does not do:
  - **Suspend the owner.** A tool caller retrying is the expected failure of software, not
    evidence that the person is a script.
  - **Record or log an address.** The requests come from the assistant vendor's shared egress
    range, and an `Account auto-suspended` line per address would have the `finuoso-abuse` jail
    ban every user of that assistant at once. Its line, `Assistant disconnected after persistent
    rate limiting`, names the user and client and no IP.
  - **Mail the operator.** A runaway agent is the owner's problem and costs nobody else
    anything once it is cut off.
  It is keyed by client rather than token because a refresh issues a new token, which would
  restart the count hourly. Administrators get the same treatment, since a disconnect closes no
  door of theirs. The phone keeps the person's rule. `FINUOSO_ABUSE_SUSPEND=false` turns off
  both. `ThrottleStrikesTest` drives each case through the real per-token limiter.

- **The planning tools, one area per scope** (2026-12-01). Tier A of ROADMAP's list and two
  what-ifs, all on `App\Mcp\Tools\ReadTool`, which writes the gate once: a tool is listed only
  while the token holds its `SCOPE` and, for an optional tool, while the user has its `MODULE`
  on (a tool that is off does not exist, the `module:` 404's reasoning), and `handle()` asks
  again. The four annotations are fixed there rather than as attributes, which the package reads
  off the concrete class only. Services are resolved inside `answer()`, never a constructor,
  because the package builds every tool on each `tools/list`.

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

  No tool takes a `report` or `method` argument (both vendors refuse a catch-all), and every
  record is asked for **by name**, an unknown one answering with the names that would match
  (`App\Support\UnknownName`). A year is **validated, never clamped**: `YearParam::clamp()`
  would answer a typo about this year, and `resolve()` would move the year the user's own pages
  open on. `McpToolsTest`'s first test walks every `ReadTool` on the server and holds each to its
  scope, its consent words, the four annotations, an output schema and a description that never
  addresses the model. `FinuosoServer::$defaultPaginationLength` is 50 so every tool arrives on
  one `tools/list` page: the package pages at 15, and a client that does not follow `nextCursor`
  never sees the rest.

- **A budget report is its own CSV export.** The eight budget tools read
  `BudgetReportCsvService`, the Export modal's half of each report, back as `{title, sections}`
  (`App\Mcp\Figures\ReportSections`). The export already restates every report from the same
  service calls the page makes, with `Money::plain()` on each figure and blank for untracked, so a
  second field list per report would only be eight more chances to disagree with the file the
  user downloads. `McpToolsTest` compares each tool to its export cell for cell. The one
  exception it takes is Category Detail's **Top payees**, dropped by heading, because a payee is
  stranger-written text and only `find_transactions` hands one over. The summary report is read
  in full-year amounts whatever the user's `report.amount_display`, and its title row says so.

- **A what-if is computed on unsaved copies and is one engine call.** `debt_payoff_at` clones the
  settings row and moves `monthly_pool` (the course's monthly amount; `extra_payment` is retired),
  and the engine raises a figure under the minimums to them exactly as on the Overview.
  `retirement_outlook_at` clones the plan and its accounts and spreads a contribution with
  `RetirementStrategyApplier::spreadContribution()`, the Overview commit's own split. Neither
  saves; `McpToolsTest` compares the tables before and after. `PaymentAxis` and `RetirementAxis`
  stay off: they are the chart, a sweep of up to 64 simulations whose every point a what-if at one
  amount already answers. Both Monte Carlo runners stay off this server altogether.

- **What pays for an amount is `PaymentCapacityService`'s answer, never a new sum.**
  `payment_capacity` restates its tiers for the whole portfolio (the payment-capacity rule in
  `docs/debt-rules.md`), each missing one with its reason, and places one amount in a tier with
  `tierAt()` over the months that course takes to clear. `debt_payoff_at` carries the same
  `funding` block for its new amount. A blind capacity answers `funding: null`, never a tier,
  for the reason `PaymentAffordability::blind()` exists. Only the two income tiers are
  `paid_from_income`; a savings tier is described, never called affordable.

- **`analyze_offer` runs the analyzer page's whole sweep and returns none of it.** The best
  funded move is read off the sampled curve, so a cheaper sweep would be a second engine whose
  answer could differ from the page's; the call costs one page load, and the curve, series and
  bands are dropped from the answer. It is therefore held to the page's ceiling,
  `expensive_page_per_minute` per user, in the tool itself (`OfferFigures::throttle()`): the
  token's own limiter allows `api.requests_per_minute`, and a refusal is a tool error rather than
  a 429, which the strike recorder would count against the connection. Debts are named, not
  ticked; the rules are `TransferAnalyzerController::validated()`'s less the page's `payment`
  slider, and a lump sum that clears the balances is refused as the page refuses it.
  `McpToolsTest` compares its verdict and cells with `OfferAnalyzer::analyze()` run as the
  controller runs it.

- **The cross-feature question has no tool of its own, on purpose.** "Pay $300/mo more on debt:
  what happens to retirement?" is `debt_payoff_at` (with its `funding`) beside
  `retirement_outlook_at`, each an engine's own answer. A tool combining them would have to
  decide where the $300 comes from, and that choice is new arithmetic no page has made and none
  could check. The assistant composes the two calls and says which source it assumed.

- **`explain_figure` names its records**, and is the one tool listed under more than one scope
  (`ReadTool::scopes()`): its retirement keys need `read:retirement`, `debt.payoff-order` needs
  `read:debts` and the two insurance keys `read:insurance`, checked again per key, a refusal naming
  the keys this connection may ask for (`ToolRefusal`). Three explainers take a record by id; the
  tool looks the named account, scenario, comparison or plan up among the user's own and hands the
  explainer that id, so its `rules()` and its default (the page's) are untouched. A key whose
  module is off is refused rather than answered null. `retirement.simulation` runs the Monte Carlo
  and is never offered.

- **Prompts are guided sessions the user starts, and add no figure** (tier C, 2026-12-02).
  `monthly_review`, `plan_next_year` and `debt_check_in` (`app/Mcp/Prompts/`, on
  `GuidedPrompt`) each walk tools this server already has, in the order Finuoso's own pages
  answer that question: Month in Review then Where to Focus, as the review walk-through reads a
  month; the Planner's reports read from the year before the one planned; the debt Overview's
  course, then what the budget leaves, then an amount. A prompt is the **one text here that
  addresses the model**, which the tool-description rule forbids everywhere else, and it may
  because the user chose it from their assistant: it is their request in Finuoso's words, and
  carries nothing a stranger wrote. Every one closes with the same paragraph: figures only from
  the tools, a missing one said rather than estimated, and no products recommended.
  **A prompt names only tools its connection can call.** It is listed only while the token
  holds every scope in its `SCOPES`, and a step over a further area (the monthly review's
  `next_steps` and `savings_goals`) is written in only while that scope is held too.
  `McpPromptsTest` reads every tool name out of each prompt under several grants and checks it
  against the same token's `tools/list`. The package's `prompts/get` resolves through the same
  `shouldRegister()` filter, so an unlisted prompt answers "not found" rather than its text.
  Arguments arrive as strings and are validated as the tools validate them, never clamped.
  `plan_next_year` writes nothing and says so: it ends at the planning wizard's address,
  because a budget is made in Finuoso, not in a chat.

- **Connecting is one card on the Security tab**, shown while the switch is on: the address,
  the Claude Code command proven against the dev stack, and the help topic
  `connect-an-assistant`. It names no screen of any assistant's, the third-party rule in
  `docs/help-rules.md`. *Connected apps and devices* now shows while either switch is on, so an
  install running an assistant without the phone app still has its revoke list. A connection
  made before a scope existed never holds it, so a new area reaches an existing assistant only
  after a reconnect; the help topic says so.

- **Open before this ships to anyone** (ROADMAP has the full list):
  - The edge jails must tolerate the hosted assistants' egress ranges, and the app's own
    rule now writes no ban line for them. The jails' configuration is each operator's.
    `/oauth/token` and `/oauth/register` no longer refuse an address for its neighbours' traffic
    (the two rules above), so a 429 there is one caller's and registration's ceiling answers 503;
    a jail still counting 429s on `/oauth/` per address is counting a vendor.
  - Nothing in tiers A and B: both are built (2026-12-01, 2026-12-02). Tier C's prompts are
    built too; its Apps UI waits until after 0.4.0 (ROADMAP).
  - A live connection from claude.ai through a tunnel. Claude Code's was made against the dev
    stack on 2026-11-29 (`claude mcp add --transport http finuoso-dev http://localhost:8000/mcp`),
    and the whole life of a connection held: a call after the access token expired refreshed on
    the same client without a new sign-in; disconnecting from *Connected apps* answered the next
    call 401 and the refresh attempt 400, and Claude Code asked for a new sign-in; and with the
    switch off, `/mcp`, both discovery documents, registration and `/oauth` all answered 404.
    From a headless box, forward port 8000 from the machine with the browser
    (`ssh -L 8000:localhost:8000 …`), open the authorization URL Claude Code prints there, and
    paste the failed `localhost:PORT/callback?code=…` address back into Claude Code. Copy the
    URL whole: a terminal-wrapped copy breaks `redirect_uri` and Passport answers
    `invalid_client`.
  - `.env.selfhost.example` carries the switch (2026-12-01); `docs/upgrade-notes.md` gains its
    `## 0.4.0` section in the release commit that turns it from a spike into a feature. `ReleaseObligationsTest` holds that commit to it:
    once `about.version` reaches 0.4.0 it fails until the template carries `FINUOSO_MCP_ENABLED`
    and a `## 0.4.0` section of the upgrade notes mentions it.
