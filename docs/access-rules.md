# Account access rules

The seam an operator's own package uses to hold an account to reading: `App\Contracts\AccountAccess`,
its default `App\Support\OpenAccess`, `App\Support\AccessLevel`, `App\Http\Middleware\EnsureAccountAccess`,
the `App\Events\AccountClosing` event and the two view slots under `finuoso.extensions`. An install
that adds no package runs all of it with the default and sees no difference.

## The access rule

`AccountAccess::levelFor(User)` answers **full** or **read-only**, and nothing else. The app binds
`OpenAccess`, which always answers full, with `singletonIf` in `AppServiceProvider::register()`, so
a package's own binding wins whichever provider registers first. `EnsureAccountAccess` asks it
before a write, `/api/v1/me` reports it as `access`, and `finuoso:bank-sync` asks it on its schedule.

**Why only two answers:** a third, "blocked", would let a package lock an owner out of their own
figures, which the exit rule below forbids. Read-only covers what an operator needs (a lapsed paid
plan, a guest account, an archive) and leaves every page, report and export working.

**Not:** a per-feature `allows()` check. Nothing needs one yet; add it to the interface, with
`OpenAccess` answering true, when something does.

## Where it is enforced

`EnsureAccountAccess` is appended to the **`web` group** right after `EnsureNotSuspended`, and sits in
the **`api` group** right after it too, for the same reasons the suspension rule in
`docs/architecture.md` records: the `auth` route group is not the whole signed-in surface, and the
api group reads its bearer token only once `auth:api` has run.

- **A read never asks.** GET, HEAD and OPTIONS pass first, so a read-only account loses nothing it
  can see, and the default costs one call per write. `/api/v1/me` is the exception: it asks in order
  to report the answer, so an app can say so before a transaction is typed.
- **A refused write** that wants JSON (apiFetch, a modal form, the client API) gets a 403 with the
  package's sentence as `message` and the code `read_only` (on `/api/v1` only, as every code is).
  `resources/js/api.js` already shows a 4xx `message`, the way demo mode's refused writes appear, so
  no front-end code knows about this. A plain form post goes back with the sentence as the toast.
- **Not on the `mcp` group.** Every MCP tool is read-only already (`docs/mcp-rules.md`), and its
  JSON-RPC posts are reads.
- **`finuoso:bank-sync`** skips a read-only account's connections on its scheduled run, because a
  sync it cannot act on spends a provider call for nobody. A connection named with `--connection` is
  the operator's own choice and still runs.

## The exit rule

A read-only account can always sign out, secure itself, export its data and close itself. Those
routes are in `finuoso.access.always_open` (route names, `routeIs` patterns allowed), which the
middleware checks only after a read-only answer: signing out (of the app too), Fortify's password
confirmation and password change, two-factor and passkeys, everything under Security (other sessions,
connected apps, the email change, Google), appearance and per-view toggles, answers to nudges (from the app too) and
sign-in prompts, unsubscribing from an email, disconnecting a bank, and deleting the account. The
export is a GET and needs no entry.

**A bank can be disconnected but not connected.** Disconnecting withdraws the owner's agreement to
the use of their bank data, which nothing may make them pay to do.

Two entries are calls a page makes for itself. `session.keep-alive` is *Stay signed in*: refused, it
read as a dead session and signed the reader out. `settings.timezone.detect` fills in the timezone
once, and without it a read-only account's days turned over on UTC.

**Why in core:** leaving, and taking your data with you, must never depend on a payment or on a
package getting its list right. A package **appends** its own routes (its billing pages, say) and
never removes these. `AccountAccessTest` binds a fake that makes everyone read-only and posts to
each listed exit.

## Closing an account

`UserAccountDeleter::delete()` fires `AccountClosing` once its own refusals have passed and before
its transaction, while the user row exists. It is for work outside the database, such as cancelling
a subscription at a provider, for the same reason the deleter revokes bank links after the commit: a
call to another service cannot be rolled back. **A listener cannot stop the delete:** its exception
is reported and the delete goes on, because the exit rule says nothing added may stand in the way.

## The view slots

- `finuoso.extensions.banners`: view names drawn under the demo banner on every signed-in page, for
  a banner such as "this account is read-only".
- `finuoso.extensions.settings_tabs`: extra Settings tabs, each `['route' => name, 'label' => text]`,
  placed before About.

Both are empty lists by default. A package's service provider fills them with `config()->push()`.

## Why this is not the module contract

`docs/module-rules.md` keeps the module contract internal, and that still holds: a module is an
optional tool inside the app. This seam is the opposite edge, a small fixed surface an operator's
package answers from outside, which the roadmap allows "only as operator-installed packages". It
names nothing about payments, so the app carries no billing code, and its whole contract is this
file.
