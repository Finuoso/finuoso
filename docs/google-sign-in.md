# Google sign-in: setup and troubleshooting

Everything Google-specific lives here — the Cloud console steps, the environment
variables, and what each failure mode looks like. `docs/user-accounts.md` owns the
sign-in and invitation *flows*; the hosting operator's runbook owns the deploy that carries the
credentials. Both point here rather than repeating any of it.

Google sign-in is entirely optional. With `GOOGLE_CLIENT_ID` unset the buttons do not
render and the app is password/passkey-only — that is a supported configuration, not a
broken one.

## What the app does with it

Three entry points, all through `App\Http\Controllers\Auth\SocialAuthController`:

1. **Sign in** (`/login`) — only for an account that has *already* linked a Google
   identity (`social_identities`).
2. **Accept an invitation with Google** (`/invite/{token}` → **Continue with Google**)
   — creates the account outright, with no password, and marks the email verified.
3. **Link** (Settings → Security → Linked accounts) — attaches a Google identity to
   the account you are signed in as.

Four rules follow from the controller and are worth knowing before you debug anything:

- **A matching email is never enough to sign in.** Finuoso deliberately does *not*
  auto-link a Google identity to an existing account just because the addresses match —
  that would hand the account to anyone controlling a matching mailbox, second factor
  and all. An unknown Google account is turned away with a message telling the user to
  sign in and link from Settings. Linking is opt-in, always.
- **An invitation is the one exception**, and only because the invite token proves
  inbox control. The token is stashed in the session by `/invite/{token}/google` and
  consumed in the callback.
- **The Google address must equal the invited address exactly** (case-insensitive).
  A mismatch bounces back to the invite page naming both addresses.
- **An enrolled second factor still challenges.** A Google assertion hands off to
  Fortify's 2FA challenge exactly the way a password does.

The scopes requested are Socialite's Google defaults — `openid`, `profile`, `email`,
and nothing else. All three are **non-sensitive**, which is what makes the publishing
step below cheap: no Google app verification, no security assessment, no annual review.

## One-time Google Cloud setup

Google renamed this area to **Google Auth Platform** (it was "APIs & Services → OAuth
consent screen"); the console gets rearranged periodically, so match on the function
rather than the exact menu path.

### 1. A project

One Cloud project is enough for all environments. The *clients* are what must be
separate, not the projects.

### 2. Audience: External

Google Auth Platform → **Audience** → User type.

- **Internal** admits only accounts inside the Cloud project's own Google Workspace
  organization. Anyone else — including a user with a Workspace account at a *different*
  company — is refused by Google with `Error 403: org_internal` before the request ever
  reaches Finuoso. It is also simply unavailable if the project sits under a personal
  Gmail account.
- **External** is the right answer for Finuoso, whose users are invited individuals at
  whatever mail provider they happen to use.

"External" is not a claim that anyone may sign up. Finuoso is invite-only in its own
right; External only governs *who Google is willing to authenticate*.

### 3. Publishing status: Production

Same page, below the user type. A new External app starts in **Testing**, where only
addresses on the *Test users* list can authenticate — everyone else gets
`Error 403: access_denied`, worded as though the app failed verification. The list caps
at 100 users.

Press **Publish app** to move it to Production. Because the app requests only
non-sensitive scopes, this needs no verification submission and shows no "unverified
app" interstitial. Leaving it in Testing and adding each invitee to the test-user list
also works, but it is a second invite list to maintain and it silently caps at 100.

### 4. Branding

Google Auth Platform → **Branding**. The app name and support email are what the
invitee reads on the consent screen, so make the name recognisable — this is the one
place a user is asked to trust the name.

### 5. An OAuth client per environment

Google Auth Platform → **Clients** → Create client → **Web application**.

Register the environment's own callback under *Authorized redirect URIs*, matched by
Google **exactly** — scheme, host, port and path:

| Environment | Authorized redirect URI |
|---|---|
| Local dev | `http://localhost:8000/auth/google/callback` |
| Test | `https://test.example.org/auth/google/callback` |
| Production | `https://your-domain/auth/google/callback` |

`http` is permitted for `localhost` only; everywhere else Google requires `https`.

**One client per environment, never a shared one** — a test client that can
authenticate against production erases the boundary the two environments exist to
maintain. This is the same rule the hosting operator's production env template states beside the variables.

## Wiring the credentials in

```dotenv
GOOGLE_CLIENT_ID=…apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=…
```

In dev that is `.env`; in the deployed stacks it is the environment's own `.env` on the
host, which is `chmod 600` and escrowed (see the hosting operator's runbook). The secret is one of
the values that never enters the repo or an image.

Two things about the redirect URI the app sends:

- `config/services.php` sets `'redirect' => '/auth/google/callback'` — a **relative**
  path. Socialite resolves it with `url()->to()`, i.e. against **the incoming request's**
  scheme and host, not `APP_URL`. That is what makes one image correct in every
  environment.
- Which also means that behind the Caddy edge, **`TRUSTED_PROXIES` is what keeps the
  scheme right**. Without it Laravel sees the proxy's plain-http hop, builds
  `http://your-domain/auth/google/callback`, and Google refuses it as
  `redirect_uri_mismatch`. `TRUSTED_PROXIES` is already mandatory for session cookies
  and HSTS; this is a third thing it silently breaks.

`session.same_site` must stay `lax` (the framework default). The callback arrives as a
cross-site top-level GET, and `strict` would withhold the session cookie — taking the
invitation token with it.

Changes to `GOOGLE_CLIENT_ID`/`SECRET` are read through `config()`, so a deployed stack
needs its containers recreated (`./deploy.sh <same-tag>`) for a new value to take
effect — `config:cache` is warmed per container at boot.

## The dev constraint

Google sign-in works in dev **only from a browser on the Docker host, via
`http://localhost:8000`**. From another LAN machine the app is reached by IP or
hostname, which is not `localhost` and not `https`, so no redirect URI you can register
will satisfy Google. Passkeys have the same constraint for the same reason (secure
context). The fix is the mkcert LAN-HTTPS item tracked in the hosting operator's hardening checklist and
`ROADMAP.md`; until then, test Google sign-in on the host.

## Workspace (Google Workspace / company) accounts

Nothing in Finuoso treats a Workspace account differently from a consumer Gmail account
— it is the same OAuth flow and the same `social_identities` row. But Workspace adds two
external gates that a personal account does not have:

- **Your** consent screen must be External (above), or every Workspace user outside your
  own organization is refused.
- **Their** Workspace administrator may block unconfigured third-party apps (Admin
  console → Security → Access and data control → **API controls**). Then Google refuses
  with an admin-approval message and nothing in Finuoso can change it: their admin has
  to allowlist your OAuth **client ID**. Send them the client ID and the app name.

One more thing that bites specifically with Workspace: **aliases**. If the invitation
went to an alias (`alice@corp-mail.com`) and Google returns the primary address
(`alice@corp.com`), the exact-match rule rejects it. Re-issue the invitation to whatever
address Google actually returns — the error message names it.

## Verifying it end-to-end

Do this once per environment, ideally before inviting anyone real:

1. `php artisan tinker --execute="var_dump((bool) config('services.google.client_id'));"`
   — the buttons render only when this is `true`.
2. Sign in with an already-linked account from `/login`.
3. Issue an invitation to an address you control (`finuoso:invite you@example.com`),
   open the link, and take **Continue with Google**. You should land on the dashboard
   with no password ever set.
4. Confirm the new user has a `social_identities` row and a null `password`.
5. `storage/logs/auth.log` should carry a `Login` line for it.

## Troubleshooting

**First, notice whose error page you are looking at.** A Google-branded page at
`accounts.google.com` means the request never reached Finuoso — it is console
configuration. A Finuoso page means the app made a decision, and the message says which.
`auth.log` does not disambiguate them: it records a `Login` on success, and a rejected
callback dispatches no auth event at all, so it logs nothing either way.

### Google's errors (console configuration)

| What you see | Cause | Fix |
|---|---|---|
| `Error 403: org_internal` | Audience is **Internal**; the user is outside the project's Workspace org | Switch the audience to External |
| `Error 403: access_denied`, "has not completed the Google verification process" | Publishing status is **Testing** and the address is not a listed test user | Publish the app to Production (no verification needed for these scopes), or add the address as a test user |
| "Access blocked: your admin has not approved this app" | The *invitee's* Workspace admin blocks unconfigured third-party apps | Their admin allowlists your OAuth client ID — you cannot fix this end |
| `Error 400: redirect_uri_mismatch` | The URI the app sent is not registered verbatim | Compare the `redirect_uri` in the address bar against the client's list. Behind the edge, suspect `TRUSTED_PROXIES` first (it yields `http://` instead of `https://`) |
| `Error 401: invalid_client` | Wrong `GOOGLE_CLIENT_SECRET`, or credentials from a different environment's client | Re-copy the pair; confirm you are looking at this environment's client |

### Finuoso's errors (application decisions)

| What you see | Cause | Fix |
|---|---|---|
| No Google button at all | `GOOGLE_CLIENT_ID` is unset in *this* environment | Set both variables and recreate the containers |
| "That Google account is not connected to Finuoso… otherwise ask for an invitation" | The identity is unknown and no invitation token was in the session — either they used `/login` instead of the invite page's button, or the session was lost (different browser or device between clicking the invite link and finishing at Google, or blocked cookies) | Re-open the invite link and use **Continue with Google** *on that page*, in the same browser. To link an existing account instead: sign in, then Settings → Security → Linked accounts |
| "Google returned X, but the invitation is for Y" | Exact-match rule; usually a Workspace alias vs. primary address | Re-issue the invitation to the address Google returned |
| "That Google account is already linked to a different Finuoso user" | The identity belongs to another account | Unlink it there first |
| "An account for … already exists — sign in instead" | The invited address already has an account | Sign in; link Google from Settings |
| "Google sign-in failed — please try again" | The token exchange threw — network, clock skew, or a revoked secret | Check `storage/logs/laravel.log` for the underlying exception |

### Removing Google sign-in

Clear `GOOGLE_CLIENT_ID`/`SECRET` and recreate the containers. The buttons disappear,
but existing `social_identities` rows survive — so restoring the credentials restores
those sign-ins untouched. The catch is that the unlink lockout guard does not apply
here: it refuses to remove an account's *last* way in, but pulling the credentials
takes the whole provider away without consulting it, and any account whose only way in
was Google is then locked out. Give those accounts a password
(`finuoso:set-password <email>`) or a passkey **before** clearing the variables.
