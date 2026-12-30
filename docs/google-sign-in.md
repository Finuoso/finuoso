# Google sign-in: setup and troubleshooting

Google sign-in is optional. With `GOOGLE_CLIENT_ID` blank the buttons do not render and the app
is password- and passkey-only, which is a supported setup, not a broken one. This doc owns
everything Google-specific; `docs/user-accounts.md` owns the sign-in and invitation flows.

**Before you start, you need:**

- the app served over **HTTPS**, with `APP_URL` set to exactly that address (Google refuses
  `http` everywhere but `localhost`);
- `TRUSTED_PROXIES` set if anything sits in front of the app, the tls profile's Caddy included
  (`.env.selfhost.example` explains the value);
- a Google account to own the Cloud project.

## What the app does with it

Three entry points, all in `App\Http\Controllers\Auth\SocialAuthController`:

1. **Sign in** (`/login`), only for an account that has already linked a Google identity.
2. **Accept an invitation with Google** (`/invite/{token}` → **Continue with Google**), which
   creates the account with no password and marks the email verified.
3. **Link** (Settings → Security → Linked accounts), which attaches a Google identity to the
   account you are signed in as.

`FINUOSO_API_HIDE_SOCIAL_SIGN_IN=true` leaves the button off when the phone app opened the login page
(the app sign-in rule in `docs/api-rules.md`).

Four rules follow, and are worth knowing before you debug anything:

- **A matching email is never enough to sign in.** An existing account is never auto-linked
  because the addresses match: that would hand it, second factor and all, to whoever controls a
  matching mailbox. An unknown Google account is turned away and told to link from Settings.
- **An invitation is the one exception**, because the invite token proves inbox control.
  `/invite/{token}/google` puts the token in the session and the callback consumes it.
- **The Google address must equal the invited address exactly** (ignoring case). A mismatch
  returns to the invite page naming both addresses.
- **An enrolled second factor still challenges**, exactly as after a password.

The scopes are Socialite's Google defaults, `openid`, `profile` and `email`. All three are
**non-sensitive**, so publishing the app needs no Google verification, security assessment or
annual review.

## One-time Google Cloud setup

The area is called **Google Auth Platform** (formerly "APIs & Services → OAuth consent screen").
Google rearranges the console now and then, so match on the function rather than the menu path.

1. **A project.** One is enough for every environment you run; the *clients* are what must be
   separate.
2. **Audience: External** (Google Auth Platform → Audience → User type). **Internal** admits only
   accounts in the project's own Workspace organization; everyone else gets `Error 403:
   org_internal`, and it is unavailable to a project under a personal Gmail account. External
   only governs who Google will authenticate. Finuoso is still invite-only.
3. **Publishing status: Production** (same page). A new External app starts in **Testing**, where
   only listed test users (at most 100) can sign in and everyone else gets `Error 403:
   access_denied`, worded as a failed verification. Press **Publish app**. With these scopes it
   needs no verification and shows no "unverified app" warning.
4. **Branding.** The app name and support email are what an invitee reads on the consent screen,
   so make the name one they will recognize.
5. **An OAuth client per environment** (Clients → Create client → **Web application**). Under
   *Authorized redirect URIs* add your `APP_URL` followed by `/auth/google/callback`, for example
   `https://finance.example.com/auth/google/callback`. Google matches scheme, host, port and path
   **exactly**. For local development it is `http://localhost:8000/auth/google/callback`.
   **Never share a client between environments:** a test client that can authenticate against
   production erases the boundary between the two.

## Wiring the credentials in

```dotenv
GOOGLE_CLIENT_ID=…apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=…
```

They go in the install's `.env`, which should be `chmod 600` and kept with your `APP_KEY`. The
secret never enters the repository or an image. The values are read through the config cache,
which each container warms when it starts, so a change needs the containers recreated: rerun
`docker/deploy.sh` with the tag you are already on.

- **The redirect URI follows the request, not `APP_URL`.** `config/services.php` sets a relative
  `'redirect' => '/auth/google/callback'`, which Socialite resolves against the incoming request's
  scheme and host. That is what makes one image right everywhere, and it is why
  **`TRUSTED_PROXIES` keeps the scheme right**: without it the app sees the proxy's plain-http
  hop, sends `http://…/auth/google/callback`, and Google refuses it as `redirect_uri_mismatch`.
- **`session.same_site` stays `lax`** (the default). The callback is a cross-site top-level GET,
  and `strict` would withhold the session cookie and the invitation token with it.

## Checking it works

Do this once per environment, before inviting anyone real:

1. Open `/login`. A **Continue with Google** button means the credentials are set.
2. Invite an address you control (`docker compose exec app php artisan finuoso:invite
   you@example.com`), open the link and take **Continue with Google**. You should land on the
   dashboard without ever setting a password.
3. Settings → Security lists Google under Linked accounts.
4. Sign out, then sign in from `/login` with Google.
5. `docker compose exec app tail storage/logs/auth.log` shows a `Login` line for it.

## Workspace (company) accounts

A Workspace account takes the same flow as a Gmail one, but has two gates of its own:

- **Your** audience must be External, or every Workspace user outside your organization is refused.
- **Their** Workspace administrator may block unconfigured third-party apps (Admin console →
  Security → Access and data control → API controls). Nothing in Finuoso can change that: send
  their admin your OAuth **client ID** and app name to allowlist.
- **Aliases** trip the exact-match rule. An invitation sent to `alice@corp-mail.com` fails when
  Google returns `alice@corp.com`. Re-issue it to the address the error message names.

## Troubleshooting

**First, notice whose page you are on.** A Google page at `accounts.google.com` means the request
never reached Finuoso, so the fix is in the console. A Finuoso page means the app decided, and the
message says what. `auth.log` cannot tell them apart: it records a `Login` on success and nothing
for a refused callback.

### Google's errors (console setup)

| What you see | Cause | Fix |
|---|---|---|
| `Error 403: org_internal` | Audience is **Internal** and the user is outside the project's Workspace organization | Switch the audience to External |
| `Error 403: access_denied`, "has not completed the Google verification process" | Publishing status is **Testing** and the address is not a test user | Publish the app (no verification needed for these scopes), or add the address as a test user |
| "Access blocked: your admin has not approved this app" | The *invitee's* Workspace admin blocks unconfigured apps | Their admin allowlists your OAuth client ID |
| `Error 400: redirect_uri_mismatch` | The URI the app sent is not registered verbatim | Compare the `redirect_uri` in the address bar with the client's list. Behind a proxy, suspect `TRUSTED_PROXIES` first: it shows as `http://` where you registered `https://` |
| `Error 401: invalid_client` | Wrong `GOOGLE_CLIENT_SECRET`, or another environment's client | Re-copy the pair from this environment's client |

### Finuoso's errors (the app's decisions)

| What you see | Cause | Fix |
|---|---|---|
| No Google button | `GOOGLE_CLIENT_ID` is blank in this install, or the containers were not recreated | Set both values and rerun `docker/deploy.sh` with your current tag |
| "That Google account is not connected to Finuoso… otherwise ask for an invitation" | Unknown identity and no invitation in the session: they used `/login` instead of the invite page's button, or the session was lost (another browser or device, or blocked cookies) | Re-open the invite link and use **Continue with Google** on that page, in the same browser. To link an existing account, sign in and use Settings → Security → Linked accounts |
| "Google returned X, but the invitation is for Y" | The exact-match rule; usually a Workspace alias | Re-issue the invitation to the address Google returned |
| "That invitation is no longer valid." | The invitation was used or revoked, or has expired (an invitation lasts seven days) | Issue a new invitation |
| "That Google account is already linked to a different Finuoso user" | The identity belongs to another account | Unlink it there first |
| "Please sign in again before linking a new account." | Linking needs a recent sign-in, and it lapsed during the round trip to Google | Sign out and in, then link straight away |
| "An account for … already exists — sign in instead" | The invited address already has an account | Sign in, then link Google from Settings |
| "This account has been suspended…" | An administrator suspended the account | The People page (`/settings/users`) lifts it |
| "Google sign-in failed — please try again" | The token exchange threw: network, clock skew or a revoked secret | `docker compose exec app tail storage/logs/laravel.log` has the exception |

### Removing Google sign-in

Blank both values and rerun `docker/deploy.sh` with your current tag. The buttons disappear but
the linked identities survive, so restoring the credentials restores those sign-ins. **First give
every Google-only account a password** (`docker compose exec app php artisan finuoso:set-password
<email>`) or a passkey. The guard that stops anyone removing an account's last way in does not see
the credentials being pulled, so those accounts would be locked out.

## Developing locally

In the dev stack Google sign-in works only from a browser on the Docker host, at
`http://localhost:8000`. From another machine on the LAN the address is neither `localhost` nor
`https`, so no redirect URI you can register will satisfy Google. Passkeys have the same limit.
The mkcert LAN-HTTPS item in `ROADMAP.md` would lift both.
