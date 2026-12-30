# User accounts: signing in and inviting users

Finuoso is invite-only — there is no public registration page. The first
account is the administrator, created at `/setup`; every other account enters
through an invitation.

## The first account: `/setup`

While an install has no administrator who can sign in, `/setup` creates one
and `/login` points at it. It asks for the **setup code** that the `release`
container prints after migrating:

```bash
docker compose logs release        # or: docker compose exec app php artisan finuoso:setup-code
```

The code is derived from `APP_KEY` (nothing is stored), so only someone who
can read the install's logs or `.env` can claim it — an install reachable from
the Internet before its owner gets there is not up for grabs. Once an
administrator exists the page answers 404 and the command says setup is
complete. The account is an admin (`users.is_admin`), which is what unlocks the
Invitations page. The rule is `App\Support\FirstRunSetup`. Like an invitee, the new
administrator goes straight to the first-run setup of categories, accounts and a budget.

**Addresses are stored lowercase**, whoever writes them: `User`'s `email` mutator lowercases and
trims every write. Fortify lowercases what is typed at `/login` and on Forgot password
(`lowercase_usernames`), and SQLite compares case-sensitively, so an address stored as typed is
one no password sign-in or reset can find again (MySQL's collation hides this). The mutator also
makes the case-sensitive unique index mean what it should. For new code: **a lookup by address
lowercases its input first**, and a form lowercases before it validates, so `unique` compares the
stored form.

**In development** the entrypoint runs `migrate --seed`, which creates
`owner@finuoso.local` with a random, unusable password instead, so setup is
already closed. Give it a real password from the console:

```bash
docker compose exec app php artisan finuoso:set-password owner@finuoso.local
# prompts (hidden) for the new password, minimum 8 characters
```

After signing in, everything else is self-service under the user menu (top
right) → **Security settings**:

- **Email address** — move the account to a new address: a link goes to the new
  one and the change happens when it is opened while signed in (the email-change
  rule below)
- **Change password**
- **Two-factor authentication** — scan the QR code with an authenticator app,
  confirm a code, and store the recovery codes
- **Passkeys** — add a device passkey. Adding or removing one asks you to confirm
  your password first, the same as enabling 2FA; an account that signs in only
  with Google or a passkey has no password to confirm and is asked for nothing.
  Works from a browser on the Docker host via `localhost`; other LAN machines
  need the mkcert HTTPS setup in `ROADMAP.md`. In dev this also
  needs `WEBAUTHN_ID`/`WEBAUTHN_ORIGINS` in `.env` (they are in `.env.example` —
  an older `.env` predating them will fail every ceremony as "passkey not
  recognized", because `APP_URL` carries no `:8000`)
- **Linked accounts** — link a Google account once `GOOGLE_CLIENT_ID`/`SECRET`
  are set in `.env` (same `localhost` constraint as passkeys). Console setup,
  the environment variables and every failure mode: `docs/google-sign-in.md`
- **Sessions** — see active sessions and **sign out everywhere else**: every other
  session, every remember-me cookie on another device and every connected app, with
  no password asked and a confirm that names the apps. Changing or resetting the
  password does the same (`App\Services\SessionRevoker`)

If you forget the password later: the `/forgot-password` flow works, but in
dev the reset email lands in `storage/logs/laravel.log` (mail driver is
`log`) — or just run `finuoso:set-password` again.

## The email-change rule

Settings → Security's **Email address** card (`EmailChangeController` over
`App\Services\EmailChanger`, the one writer of `users.email` after sign-up; pending changes in
`email_changes`). Without it, an account whose address changed could never receive a password
reset again. Nothing else may change the column (the ownership notes in `docs/architecture.md`).
Six decisions:

- **The link goes to the new address, and only the account that asked can use it.** Opening it
  is what proves that inbox is the reader's, the proof an invitation link gives at sign-up, so
  the change sets `email_verified_at`. Its routes sit inside `auth`: a link opened on a
  signed-out device goes through `/login` and back, and one opened by any other account is
  refused. The token is stored as its sha256 (the `Invitation` shape), lives 24 hours, and one
  pending change per user, so asking again kills the earlier link. The link's page only asks and
  a PUT changes, because mail scanners fetch links before the reader does.
- **Asking needs a recent sign-in** (`RequiresRecentAuthentication:email`), since an idle session
  must not be able to move where password resets go. Cancelling takes nothing away and needs none.
- **The form answers the same whether or not a link went out.** An address that belongs to
  another user (compared case-insensitively), a pending invitation or a honey account sends and
  records nothing, and the reader sees the sent message all the same. Otherwise the form would
  tell any signed-in user which addresses have accounts, the oracle `/login` is built not to be.
  The address is checked again at confirm, and refused there if someone took it meanwhile.
- **The old address is told** (`EmailChangedNotice`, the new one masked as `ne***@example.com`).
  If the change was not the owner's, the session that made it and the new inbox are both in
  other hands, and the old inbox is the one place still theirs. The notice points at a passkey or
  Google, which do not depend on the address, and at `about.support_contact` when it is set.
- **The old address's reset tokens are deleted**, or a reset link already in that inbox would keep
  working for an address the account no longer has. That is the only thing keyed on the address.
  Google matches its own subject id, a passkey handle is an HMAC of the user id and Passport keys
  on `user_id`, so the change locks no sign-in method out. Two cosmetic leftovers: a passkey
  keeps showing the old address in the password manager that holds it (the username is handed
  over at registration), and the Linked accounts card shows the address Google reported.
- **No session is revoked.** The address is not a credential. The recent sign-in and the
  notice are the takeover defence, and *Sign out everywhere else* is one button away. Both acts
  are logged to `auth.log` at INFO, `Email change requested` and `Email changed`, worded unlike
  the WARNING lines the ban jails match.

## Inviting new users

Invitations are single-use, expire after **14 days** (`Invitation::LIFETIME_DAYS`), and are revocable until
accepted. The invite link is the secret (the database stores only a hash), so
share it like a password.

### From the app (admin only)

1. Sign in as an admin → user menu → **Invitations** (`/settings/invitations`).
2. Enter the invitee's email and click **Send invitation**.
   - An email is queued to the invitee (in dev it goes to the log, and the
     queue is `database` — run `php artisan queue:work --once` to flush it).
   - The page also flashes the **accept URL** for copy/paste, which is the
     practical path while dev mail is log-only.
3. The table shows every invitation's status (Pending / Accepted / Expired)
   with a **Revoke** button for pending ones.

### From the console

```bash
docker compose exec app php artisan finuoso:invite person@example.com
# → prints the accept URL; no email is sent
```

### What the invitee sees

Opening the accept link shows a create-account page locked to the invited
email. They either:

- choose a name + password, or
- **Continue with Google** (if configured) — the Google account's email must
  exactly match the invited address, and they must finish in the **same browser**
  that opened the invite link, since the token rides in the session. This works
  with a Google Workspace account exactly as it does with a consumer one,
  provided the consent screen is set up for it — see `docs/google-sign-in.md`.

Either way they are signed in and go **straight to the first-run setup**
(`/budget/setup`), as the invitation email says they will; that happens once, and
later sign-ins land on their usual page (the landing page rule in
`docs/architecture.md`). **Nothing is seeded** — the account has no categories, so
if they leave the setup, the Next Steps card, the budget planner and the tracking
worksheet still offer it, beside a ready-made set (`config/finuoso.php` →
`sample_categories`) in one click, or a from-scratch editor. Their email is marked verified — the invite link having
reached their inbox is the proof.

If the invited address already has an account, the link redirects to the
sign-in page instead.

### Making another user an admin

There's deliberately no UI for this yet; flip the flag from the console:

```bash
docker compose exec app php artisan tinker --execute="
App\Models\User::where('email','person@example.com')->first()
    ->forceFill(['is_admin' => true])->save();"
```

### Administrators must have two-factor authentication

An `is_admin` account cannot reach `/settings/status`,
`/settings/invitations` or `/settings/users` until TOTP is enrolled and
*confirmed*. A half-finished enrollment does not count.

Nobody is locked out by this: the refusal is a redirect to the two-factor card,
never a 403 (the admin 2FA rule in `docs/architecture.md`), and the account works
normally everywhere else. If the admin pages are unreachable anyway, the console
has `finuoso:invite`, `finuoso:status` and `finuoso:suspend`.

A passkey does not substitute. In this app `/passkeys/login` is a complete
sign-in, so a passkey is an additional single-factor door rather than a second
factor — the opposite of what the policy buys.

`ADMIN_REQUIRE_2FA=false` turns it off. It defaults **on**, against the usual
off-by-default convention for operator settings, because an unset flag must never
quietly be the insecure branch.

## Suspending an account

The operator's lever over an existing account, at **Settings → People**
(`/settings/users`, admin only). Suspending closes an account's doors and signs
it out everywhere; reinstating opens them again.

**Nothing is deleted.** A suspended account keeps every record it had, and
reinstating restores it whole — that is the reason this is suspension rather than
deletion. The first move against an abusive account and against a compromised one
is the same (end access now, decide later) and it must not foreclose the
decision. The user's own export and delete under Settings → Your data are
untouched by it; if somebody needs their data back, reinstate them and point them
there, because this page deliberately cannot read it.

Suspending stamps `users.suspended_at`, revokes all three halves of every
sign-in (the `sessions` rows, `remember_token` and every connected app's tokens:
the suspension rule in `docs/architecture.md`), and writes one line to `auth.log`.
There is no reason column: a reason shown to the user is a support conversation
this app has no channel for, and the operator's reason belongs in the audit trail.

**Reinstating is reversible, not transparent.** The column is cleared and nothing
else: sessions stay gone and the token stays cycled, so the user signs in fresh.
Restoring a session that was revoked because the account might be compromised
would undo the half that mattered.

**Sign out** on its own revokes sessions without suspending — the case where the
account is fine but a device is not.

**The audit line.** A password change, a password reset, the owner's *Sign out everywhere else* and
the operator's *Sign out* each write one INFO `Signed out elsewhere` line to `auth.log`, with
`reason` (owner, password_change, password_reset or operator) and the sessions and apps counts,
through `App\Events\SignedOutElsewhere` and `LogAuthEvent`. A suspension writes none, since
`Account suspended` already records the act. **Not:** the framework's `OtherDeviceLogout`, which
only `logoutOtherDevices()` fires. It is never worded like the three WARNING messages the ban
jails match, because its address is usually the owner's own (`RevocationLogTest`).

Two refusals: you cannot suspend yourself, and you cannot suspend the last
administrator. A *suspended* administrator does not count toward that roster, so
the two guards cannot be walked in sequence to leave a deployment nobody can
administer.

### From the console

The escape hatch, for when the admin UI is the broken thing — or when the account
in question is the only administrator, which the page refuses and this does not:

```bash
docker compose exec app php artisan finuoso:suspend person@example.com
docker compose exec app php artisan finuoso:suspend person@example.com --reinstate
docker compose exec app php artisan finuoso:suspend owner@example.com --force
```

### Automatic suspension

The throttle-strike rule (`App\Services\ThrottleStrikes`, `finuoso.limits.abuse`)
suspends an account that draws a 429 in **10 of the last 15 minutes**, which no
person does by using the app. It is suspended exactly as above, `ALERT_EMAIL` is
mailed the account and the addresses, and each address is logged as
`Account auto-suspended`, which the `finuoso-abuse` jail bans for 12h. It shows on
`/settings/users` as an ordinary suspension, with `"automatic":true` on its
`auth.log` line; **Reinstate** it if it was a real person with a runaway tab.

An **assistant connected over MCP** is disconnected instead: its owner is not
suspended, no address is logged and no mail is sent (the automated-client policy
in `docs/mcp-rules.md`). The owner reconnects it by approving it again.

**Administrators are never suspended automatically** and no ban line is written
for them, though the alert goes out: an automatic lever that could close the
operator's own door turns one noisy tab into a lockout.
`FINUOSO_ABUSE_SUSPEND=false` turns the rule off.

## Your data: export, restore and delete

`/settings/data` (`UserDataController`) takes a copy of everything, restores one, or closes the
account. Copy and close are on one screen because they are one decision in two steps.

- `App\Support\UserDataManifest` is the single statement of what a user's data *is*, read by
  **both** formats (`/export.zip`, `/export.json`) so they cannot drift.
- Every column is **declared**: kept, a ref, remapped, derived, or omitted with a reason
  (`App\Support\UserDataSection`). `UserDataExportTest` fails on an unclassified one, so a new
  column cannot slip out of the export unnoticed.
- Records point at each other by export-local **refs** (`category-3`, `App\Support\UserDataRefs`),
  never by database id. Ids are a global counter and no use to an import.
- `App\Services\UserAccountDeleter` handles only what a cascade cannot reach: `sessions` (no
  foreign key), `password_reset_tokens` (keyed by email) and the parked uploads under
  `imports/{id}`. It refuses for the **last administrator**.
- The actions (export, restore, delete) sit behind `RequiresRecentAuthentication:data`. The page
  itself deliberately does not, or the guard's fallback would redirect to the page that
  redirected it.

### The restore rule

The JSON export comes back in through the same page (`UserDataRestoreController` over
`App\Services\UserDataRestorer`), or `finuoso:restore-user <email> <file>` for an operator.

- **Into an empty account only.** Empty means no rows in any data section. What a new account
  gains before anyone enters anything (`REPLACED`: settings, tools, dashboard widgets, suggestion
  and prompt history) never blocks a restore and is replaced by the file's. Neither do two things a
  person cannot clear: the situation, which one press of *Don't ask* creates (`REPLACED_WHEN_IN_FILE`:
  the file's answers replace it, and a file with none leaves it), and what a disconnected bank leaves
  behind, its consents included. A live bank connection still blocks. **Not merge:** each
  section would need its own conflict rule (budgets unique per category and year, the one-row
  plans, debts with no natural key), and every real case, a new instance or starting again after
  closing an account, lands in an empty account anyway.
- **The manifest reads the file back.** `UserDataSection::attributes()` is the inverse of `row()`,
  with a `restore` closure beside `using` for each derived field. So a column cannot be exported
  one way and restored another. `UserDataRestoreTest`'s round trip holds it: the restored account
  exports the same file, ref for ref, across every section.
- **Never written** (`SKIPPED`): the profile (the account keeps its own email, name, password, 2FA
  and `is_admin`), linked sign-in methods (made only by signing in), and the four bank sync
  sections. The credentials are not in the file, a consent records an agreement with another
  operator, and `BankConnection`'s saved hook would send the attention mail. Synced transactions
  come back in the ledger with their `external_id` and frozen fingerprint, so dedupe holds once
  the user reconnects. A tool or dashboard widget this version does not have is left out, since
  `WidgetRegistry::get()` is an unguarded lookup.
- **Order.** Sections are written after the sections they point at (`order()`, from each
  section's `pointsAt()`). The one cycle, a transfer's two legs, is joined in a second pass. A
  ref the file does not hold refuses the restore, never becomes null.
- **All or nothing.** One transaction. The preview first walks every row through the restore's
  own code with stand-in ids onto unsaved models (`check()`), so a bad value or a broken join is
  refused before the confirm. Every refusal is a `UserDataRestoreRefused` worded for the reader.
- **Twice at once is once.** `restore()` writes to the account's own `users` row first and asks
  whether the account is empty again behind that lock, so a second press waits, then finds it full.
  The page answers that press as done rather than as an error. The button's `data-submit-once`
  (`resources/js/submit-once.js`) is a courtesy on top.
- **A file edited by hand.** `App\Support\UserDataLimits` holds years, ages and rates to the
  ranges the forms validate, since an insurance horizon of a million years would tie up every page
  that draws it. Change a form's limit and change it there. An id written into JSON where a ref
  belongs is refused. A damaged `exported_at` or `version` is dropped, not refused: neither is a
  record.
- **Ownership and quota.** `UserDataRestorer` is one of `user_id`'s sanctioned writers
  (`forceFill`), and asks the row quota for the whole file up front.
- **The two big tables are built before the transaction and written in bulk inside it.** One at a
  time, 20,000 transactions took 26s, past a request's execution limit. `buildInBulk()` makes each
  row through the model's casts, with stand-in foreign keys, and `writeInBulk()` puts the real ones
  in, 200 rows a statement. **Why outside:** SQLite has one writer, and building 26,000 rows inside
  the transaction held it for 16 seconds, in which every other page failed to save its session. Now
  it is under 2. **Not:** committing in batches, which would leave half an account behind a failure.
  The hooks' work is done explicitly, the fingerprint through `Transaction::settleFingerprint()` (the
  saving hook's own method) and the quota by `record()`. New ids are read back in insertion order,
  which is safe only because those sections were empty, and a count that does not match refuses. A
  model may join `IN_BULK` only if this reproduces its hooks and its fingerprint needs no foreign key.
- **Versions: older files restore into newer apps, never the reverse.** A `format_version` above
  `UserDataExportService::FORMAT_VERSION` is refused, and an older one goes through `upgrade()`'s
  shims. Within one version, change only by **adding**. A missing section reads as empty and a
  missing field as the column's default, which is what the migration that added the column gave
  every existing row, so an older file restores as the account was. A rename, a removal, a changed
  enum value, **or a migration that rewrites existing rows** rather than taking a column default
  bumps `FORMAT_VERSION` and adds a shim. Two such migrations reached version 1 before this rule
  existed, and `upgrade()` replays each on a file from before it: a file with no `tools` section
  (before 0.4.0) gets both insurance tools, as `create_user_modules_table` gave every account
  then, and a file from before 0.4.2 has a health comparison's 0 and 0 tax rates read as never
  answered, as `make_health_tax_rates_nullable` did. **Version 2** (0.6.0) moved a giving plan's
  budget line into its own section and folded one kind of cause into another.
  `tests/Fixtures/user-data-export-v1.json`,
  in v0.3.3's shape, is never regenerated: if it stops restoring, the change that broke it needs
  the bump.
- **Size.** PHP's stock 2M upload limit refused most real exports, so `docker/php/conf.d/uploads.ini`
  sets 10M in both images (about 27,000 transactions, about 45MB decoded, inside 128M). Its
  `post_max_size` sits above nginx's 20m, so a too-large file gets the page's own message. Past
  that, the command, which raises its own memory limit.
- **The parked file** is one per user, `imports/{id}/restore.json`, read and checked again on
  every step. A restore or Cancel deletes it, `finuoso:prune-uploads` clears it after a day, and
  `UserAccountDeleter` clears `imports/{id}` with the account.

## Sign-in limits

The login limiter (`FortifyServiceProvider`) returns three limits: email + address and address per
minute, both already visible as 429s at any edge, and `finuoso.limits.login_per_account_per_hour`
(default 30), the only defence against one account guessed from many addresses. That third limit
is also the only one that **tells anyone**, since `AlertOnAuthAnomaly` counts per address and
cannot see that attack.

**The typed address must be the account's own, in any case.** The limits key on the address as
typed, but MySQL's collation ignores a zero-width space and folds an accent, so a variant would
find the account while being counted in a bucket of its own. `authenticateUsing` therefore compares
the two in PHP and treats a mismatch as no account. An address with no password behind it still
costs one hash, so the time `/login` takes does not say which addresses have one. Both are the
app's own answers to advisories in Fortify (GHSA-j2hx-42rj-gx4f, GHSA-72pr-vgpx-x986), and stay
beside the ones 1.45 ships: its limiter fix does not reach a limiter the app defines, and its
fixed 200 ms wait hides nothing where one hash takes longer. `AuthThrottleTest` pins both, and the
first only bites on MySQL.

Its `->response()` callback defers `AlertOnAuthAnomaly::accountCapReached()` and then throws the
same `ThrottleRequestsException`, with the same headers, that `ThrottleRequests` builds when a limit
has no callback. So the reader, the 429 page's *Try again in*, `RecordThrottleStrikes` and the JSON
path all see the ordinary 429 (`LoginCapAlertTest` compares them byte for byte). Returning a
response instead would have lost the exception, and with it the page's wait.

The alert runs after the response is sent (`defer(..., always: true)`; deferred work skips a 4xx
without `always`). It writes at most once per account per hour (`Cache::add` on a hash of the
normalized address), and only when the address belongs to a user, so neither the existence lookup
nor the work reaches the answer or its timing. An unknown address writes nothing, or a spray of
invented ones becomes a log flood. It writes a WARNING `Account login cap reached` (email scrubbed,
the ip that crossed the cap, the limit), worded unlike the three messages the ban jails match
because the address may be the owner's. The mail takes the path every anomaly mail takes, so it
shares `AUTH_ALERT_MAX_PER_HOUR`, but skips the per-address cooldown, which is keyed on the wrong
thing. It is **not** `Lockout`: that event belongs to every limit, so reviving it would alert on
every throttled request.

## Troubleshooting

- **Invite link 404s** — it expired (14 days), was revoked, was already used,
  or the URL was truncated. Issue a new one; expired rows can be revoked and
  re-sent from the Invitations page.
- **"Too many requests"** — a rate limit (the throttle rule and login limiter in
  `docs/architecture.md`, sign-in limits above). Wait a minute; but an account
  that keeps hitting them for ten minutes out of fifteen is suspended
  automatically (see above).
- **"This account has been suspended"** — somebody with admin access suspended
  it; see above. Nothing has been deleted.
- **Google/passkey buttons missing** — Google buttons render only when
  `GOOGLE_CLIENT_ID` is set; the passkey button also requires a secure context
  (https, or a browser on the Docker host using `localhost`).
- **Google sign-in refused** — `docs/google-sign-in.md` has the full table. The
  quick triage: a Google-branded error page is console configuration (audience,
  publishing status, redirect URI), a Finuoso page is the app's own decision
  (unknown identity, or an invitation address that does not match).
- **Auth activity audit** — sign-ins, failures, resets, 2FA and passkey events,
  and suspensions are logged to `storage/logs/auth.log` (90-day rotation). The
  messages the fail2ban jails match (the three WARNING lines `LogAuthEvent` names,
  and `Account auto-suspended` for `finuoso-abuse`) must never change: changing
  one disables its jail silently. A new event gets a new message.
