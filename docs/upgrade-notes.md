# Upgrade notes

How to upgrade a self-hosted install, and what each release needs from you beyond that. Most
releases need nothing more. A version with no section below needed nothing. The notes your users
see are in the app, under Settings → About.

## How to upgrade

1. **See what you run now**: Settings → About, or the `IMAGE_TAG` line in `.env`. If you are
   skipping versions, read every section below between that one and the one you are moving to,
   oldest first.
2. **Take a backup** (`docker compose exec backup bash /backup.sh --once`). The nightly one may be
   a day old, and a rollback does not undo a migration (below).
3. **Check out the release and deploy it**, from the checkout beside your `.env`:

   ```bash
   git fetch --tags
   git checkout vX.Y.Z
   docker/deploy.sh vX.Y.Z
   ```

Check out the release's tag, never `git pull`: `master` holds the next version while it is being
written. git warns that the checkout is a "detached HEAD", which is expected. The checkout comes
first because the compose files and `deploy.sh` itself live in it, and a release can change them.

`deploy.sh` checks that the release's images exist, pulls them, runs the migrations, waits until
the app is healthy and records the new tag in `.env`. If an image cannot be pulled it says why
(the tag is not built yet, or a stale `ghcr.io` login on this host is in the way) and changes
nothing. `docker/deploy.sh --check vX.Y.Z` runs only that check. If the deploy fails after it,
the script prints the commands that put the previous release back.

## Rolling back

Run the upgrade above with the older tag. That rolls back the code but not the database: a
migration that already ran stays. That is normally safe, and a release where it is not says so
in its section. To undo a migration, restore the backup from step 2 (README.md, "Backups").

## Keeping your own compose changes

Before it changes anything, `deploy.sh` compares your checkout's host files (the compose files in
`COMPOSE_FILE`, `docker/deploy.sh` and `deploy/caddy/Caddyfile`) with the release's. If they
differ, because the checkout is on another release, on `master`, or holds an edit of your own,
it stops, names the files and prints the checkout that fixes it. So a release always runs with
its own files.

To change a compose setting, put only the change in a file of your own, such as
`compose.local.yaml`, and name it last in `COMPOSE_FILE` in `.env`
(`COMPOSE_FILE=compose.yaml:compose.local.yaml`). Leave that file untracked, and undo the edit in
the original with `git checkout -- compose.yaml`. `docker compose config` shows the result. To
deploy a changed host file anyway, add `--allow-local-changes`.

## 0.3.7

**Before you deploy:** nothing is required. `docker/deploy.sh` changed, and checking out the tag
brings the new copy.

**Good to know:**

- The release images are public, so a refused pull is no longer about a missing login. `deploy.sh`
  now says it is a wrong `GHCR_OWNER` or a stale ghcr.io login (`docker logout ghcr.io` clears it).
- In a clone, `deploy.sh --check` and its advice for an older script now name `docker/deploy.sh`
  and the tag checkout, instead of a `./deploy.sh` beside `.env`.

## 0.3.6

**Before you deploy:** nothing is required, unless `TRUSTED_PROXIES=*` sits behind a proxy on
another machine with a public address.

- Under `*`, the app now takes the client's address from the bundled nginx, which accepts a
  forwarded address only from a proxy on a private network (or this host). The tls profile's Caddy
  and a proxy on your own LAN are covered, and so is a client reaching `HTTP_PORT` directly: it can
  no longer claim another address to get round the sign-in limits.
- A proxy with a public address is not covered: with `*`, every visitor would look like that one
  address and share one sign-in limit. List its address in `TRUSTED_PROXIES` instead
  (comma-separated). `.env.selfhost.example` explains both. To check after the deploy, sign in and
  look for your own address as the `ip` on the `Login` line of
  `docker compose exec app tail storage/logs/auth.log`.

**Good to know:**

- Changing or resetting a password, and Settings → Security → *Sign out everywhere else*, now end
  every other session and remember-me cookie and disconnect every connected app. The mobile app
  and any assistant have to sign in again.
- Three optional `.env` keys, each with a default: `FINUOSO_LOGIN_ACCOUNT_LIMIT` (sign-in attempts
  an hour on one account from every address together, 30), `AUTH_ALERT_MAX_PER_HOUR` (alert mails
  an hour in total, 6) and `BANK_SYNC_UNLINKED_RETENTION_DAYS` (how long a bank account never
  linked to a ledger keeps its transactions, 90).
- Teller has shut down and is gone. Its `TELLER_*` keys can be deleted, and a migration disconnects
  any connection still using it.
- Stored account email addresses are lowercased. If two accounts differ only in capitals, which only
  SQLite allows, neither is changed and a warning naming both ids is logged.
- The privacy policy was revised again. If other people use your install, read it.

## 0.3.5

**Before you deploy:** nothing is required.

- Optional: set `FINUOSO_OPERATOR_NAME` in `.env` to your name, so the privacy policy and terms say
  who runs your install. Without it they say no operator has been named. Two more optional keys,
  `FINUOSO_GOVERNING_LAW` and `FINUOSO_TERMS_FEES`, add those sections to the terms.
  `.env.selfhost.example` explains all three.

**Good to know:**

- The privacy policy and terms were revised. If other people use your install, read them.
- `deploy.sh` now checks your host files against the release (see "Keeping your own compose
  changes" above).
- If the client API is on, an app left unused for more than about eight days signs in again once.
  Two optional keys, `FINUOSO_API_TOKEN_LIMIT` and `FINUOSO_API_TOKEN_IP_LIMIT`, tune its sign-in
  limits.

<!--
Template for a release's section. Add one in the release commit only when the release needs
something from whoever runs the install (a host file changed, an .env key to set) or changes
something they would notice. Leave out what happens on its own, such as migrations. Newest
first, below the general sections.

Keep the heading exactly "## X.Y.Z": tests/Unit/ReleaseObligationsTest.php finds a version's
section by it.

## X.Y.Z

**Before you deploy:** nothing is required.   (or numbered steps, each with a way to check it)

**Good to know:**

- One line per change an operator would notice.
-->
